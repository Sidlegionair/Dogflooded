<?php

declare(strict_types=1);

namespace Dog;

use PhpParser\Error;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;

/**
 * @phpstan-type Edge array{target:string,type:string,confidence:string,line:int,evidence:string}
 * @phpstan-type Symbol array{id:string,kind:string,start:int,end:int,line:int,endLine:int,signature:string,imports:string,skeleton:string,edges:list<Edge>}
 */
final class Analyzer
{
    private readonly Parser $parser;
    private readonly Lexer $lexer;
    private readonly PhpDocParser $docs;
    /** @var list<Symbol> */
    private array $symbols = [];
    /** @var list<string> */
    private array $imports = [];
    private string $path;
    private string $code;
    private string $namespace = '';

    public function __construct()
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
        $config = new ParserConfig([]);
        $constants = new ConstExprParser($config);
        $this->lexer = new Lexer($config);
        $this->docs = new PhpDocParser($config, new TypeParser($config, $constants), $constants);
    }

    /** @return array{symbols:list<Symbol>,errors:list<string>} */
    public function parse(string $path, string $code): array
    {
        $this->path = $path;
        $this->code = $code;
        $this->namespace = '';
        $this->imports = $this->symbols = [];
        $errors = new Collecting();
        try {
            $nodes = $this->parser->parse($code, $errors) ?? [];
            $resolver = new NameResolver($errors, ['replaceNodes' => false]);
            $nodes = (new NodeTraverser($resolver))->traverse($nodes);
            $this->scope($nodes);
            return [
                'symbols' => $this->symbols,
                'errors' => array_map(
                    static fn(Error $e): string => 'Syntax or name error on line ' . $e->getStartLine(),
                    array_values($errors->getErrors())
                ),
            ];
        } catch (Error $error) {
            return ['symbols' => [], 'errors' => ['Parse failure on line ' . $error->getStartLine()]];
        } finally {
            $this->code = '';
            $this->symbols = $this->imports = [];
        }
    }

    /** @param array<Node> $nodes */
    private function scope(array $nodes): void
    {
        $file = null;
        foreach ($nodes as $node) {
            if ($node instanceof Stmt\Namespace_) {
                $this->namespace = $node->name?->toString() ?? '';
                $this->imports = [];
                if ($node->name !== null) {
                    $this->imports[] = 'namespace ' . $this->namespace . ';';
                }
                $this->scope($node->stmts);
                continue;
            }
            if ($node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) {
                $this->imports[] = $this->source($node);
                continue;
            }
            if ($node instanceof Stmt\Nop || ($node instanceof Stmt\Declare_ && $node->stmts === null)) {
                continue;
            }
            if (!$node instanceof Stmt\ClassLike && !$node instanceof Stmt\Function_ && !$node instanceof Stmt\Const_) {
                $file ??= $this->add($node, 'file', '@' . $this->path . ':' . $node->getStartLine(), $this->path);
                $symbol = $this->symbols[$file];
                $symbol['end'] = $node->getEndFilePos();
                $symbol['endLine'] = $node->getEndLine();
                $this->symbols[$file] = $symbol;
            }
            $this->walk($node, $file, null, []);
        }
    }

    private function source(Node $node): string
    {
        return substr($this->code, $node->getStartFilePos(), $node->getEndFilePos() - $node->getStartFilePos() + 1);
    }

    /** @return array{int,int} */
    private function start(Node $node): array
    {
        $comment = $node->getComments()[0] ?? null;
        return [
            $comment?->getStartFilePos() ?? $node->getStartFilePos(),
            $comment?->getStartLine() ?? $node->getStartLine(),
        ];
    }

    private function signature(Node $node): string
    {
        [$start] = $this->start($node);
        $end = $node->getEndFilePos() + 1;
        if ($node instanceof Expr\ArrowFunction) {
            $end = $node->expr->getStartFilePos();
        } elseif ($node instanceof Stmt\ClassLike || $node instanceof Node\FunctionLike) {
            $body = $node instanceof Stmt\ClassLike ? $node->stmts : $node->getStmts();
            if ($body !== null) {
                $limit = isset($body[0]) ? $body[0]->getStartTokenPos() : $node->getEndTokenPos();
                $tokens = $this->parser->getTokens();
                for ($i = $limit - 1; $i >= $node->getStartTokenPos(); --$i) {
                    if ($tokens[$i]->text === '{') {
                        $end = $tokens[$i]->pos;
                        break;
                    }
                }
            }
        }
        return rtrim(substr($this->code, $start, max(0, $end - $start)));
    }

    private function add(Node $node, string $kind, string $id, ?string $signature = null): int
    {
        [$start, $line] = $this->start($node);
        $signature ??= $this->signature($node);
        $skeleton = $signature;
        if ($node instanceof Stmt\ClassLike) {
            $members = [];
            foreach ($node->stmts as $member) {
                $method = $member instanceof Stmt\ClassMethod && $member->stmts !== null;
                $members[] = $this->signature($member) . ($method ? ' { /* … */ }' : '');
            }
            $skeleton .= " {\n    " . implode("\n    ", $members) . "\n}";
        } elseif ($node instanceof Expr\ArrowFunction) {
            $skeleton .= ' /* … */';
        } elseif ($node instanceof Node\FunctionLike && $node->getStmts() !== null) {
            $skeleton .= ' { /* … */ }';
        }
        $i = count($this->symbols);
        $this->symbols[] = [
            'id' => $id, 'kind' => $kind, 'start' => $start, 'end' => $node->getEndFilePos(),
            'line' => $line, 'endLine' => $node->getEndLine(), 'signature' => $signature,
            'imports' => implode("\n", $this->imports), 'skeleton' => $skeleton, 'edges' => [],
        ];
        return $i;
    }

    private function qualified(string $name): string
    {
        return $this->namespace === '' ? $name : $this->namespace . '\\' . $name;
    }

    private function name(Node\Name $name, ?string $class): string
    {
        if ($class !== null && strtolower($name->toString()) === 'self') {
            return $class;
        }
        $resolved = $name->getAttribute('resolvedName');
        return $resolved instanceof Node\Name ? $resolved->toString() : $name->toString();
    }

    private function edge(
        int $owner,
        Node $node,
        string $target,
        string $type,
        string $confidence,
        string $evidence
    ): void {
        $this->symbols[$owner]['edges'][] = [
            'target' => $target, 'type' => $type, 'confidence' => $confidence,
            'line' => $node->getStartLine(), 'evidence' => $evidence,
        ];
    }

    /** @param array<string,string> $types */
    private function walk(Node $node, ?int $owner, ?string $class, array $types): void
    {
        $offset = $this->path . ':' . $node->getStartFilePos();
        if ($node instanceof Stmt\ClassLike) {
            $class = $node->name === null ? '@anonymous:' . $offset : $this->qualified($node->name->toString());
            $kind = match (true) {
                $node instanceof Stmt\Trait_ => 'trait',
                $node instanceof Stmt\Interface_ => 'interface',
                $node instanceof Stmt\Enum_ => 'enum',
                $node->name === null => 'anonymous',
                default => 'class',
            };
            $owner = $this->add($node, $kind, $class);
            $types = [];
            $parents = match (true) {
                $node instanceof Stmt\Class_ && $node->extends !== null => [$node->extends],
                $node instanceof Stmt\Interface_ => $node->extends,
                default => [],
            };
            foreach ($parents as $parent) {
                $this->edge($owner, $parent, $this->name($parent, $class), 'extends', 'exact', 'extends');
            }
            if ($node instanceof Stmt\Class_ || $node instanceof Stmt\Enum_) {
                foreach ($node->implements as $interface) {
                    $target = $this->name($interface, $class);
                    $this->edge($owner, $interface, $target, 'implements', 'exact', 'implements');
                }
            }
        } elseif ($node instanceof Node\FunctionLike) {
            [$kind, $id] = match (true) {
                $node instanceof Stmt\ClassMethod => ['method', $class . '::' . $node->name],
                $node instanceof Stmt\Function_ => ['function', $this->qualified((string) $node->name)],
                default => ['closure', '@closure:' . $offset],
            };
            $owner = $this->add($node, $kind, $id);
            $types = [];
            foreach ($node->getParams() as $param) {
                if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                    $variable = $param->var->name;
                    $type = $param->type instanceof Node\NullableType ? $param->type->type : $param->type;
                    if ($type instanceof Node\Name) {
                        $types[$variable] = $this->name($type, $class);
                    }
                    if ($param->flags !== 0 && $class !== null) {
                        $this->add($param, 'property', $class . '::$' . $variable);
                    }
                }
                $this->typeEdges($owner, $param->type, $class, 'parameter');
            }
            $this->typeEdges($owner, $node->getReturnType(), $class, 'returns');
        } elseif ($node instanceof Stmt\Property) {
            foreach ($node->props as $prop) {
                $owner = $this->add($node, 'property', $class . '::$' . $prop->name);
                $this->typeEdges($owner, $node->type, $class, 'property');
            }
        } elseif ($node instanceof Stmt\ClassConst || $node instanceof Stmt\Const_) {
            foreach ($node->consts as $constant) {
                $id = $node instanceof Stmt\ClassConst
                    ? $class . '::' . $constant->name
                    : $this->qualified((string) $constant->name);
                $owner = $this->add($node, 'constant', $id);
            }
        } elseif ($node instanceof Stmt\EnumCase) {
            $owner = $this->add($node, 'case', $class . '::' . $node->name);
        }
        if ($owner !== null) {
            $this->references($owner, $node, $class, $types);
        }
        foreach ($node->getSubNodeNames() as $key) {
            $value = $node->{$key};
            foreach (is_array($value) ? $value : [$value] as $child) {
                if ($child instanceof Node && !$child instanceof Expr\Error) {
                    $this->walk($child, $owner, $class, $types);
                }
            }
        }
    }

    private function typeEdges(int $owner, ?Node $type, ?string $class, string $relation): void
    {
        if ($type instanceof Node\NullableType) {
            $this->typeEdges($owner, $type->type, $class, $relation);
        } elseif ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            foreach ($type->types as $child) {
                $this->typeEdges($owner, $child, $class, $relation);
            }
        } elseif ($type instanceof Node\Name) {
            $name = $this->name($type, $class);
            $special = in_array(strtolower($name), ['static', 'parent'], true);
            $this->edge($owner, $type, $name, $relation, $special ? 'unresolved' : 'exact', 'declared type');
        }
    }

    /** @param array<string,string> $types */
    private function references(int $owner, Node $node, ?string $class, array $types): void
    {
        if ($node instanceof Stmt\TraitUse) {
            foreach ($node->traits as $trait) {
                $this->edge($owner, $trait, $this->name($trait, $class), 'trait', 'exact', 'use');
            }
        } elseif ($node instanceof Node\Attribute) {
            $this->edge($owner, $node, $this->name($node->name, $class), 'attribute', 'exact', 'attribute');
        } elseif ($node instanceof Expr\New_ && $node->class instanceof Node\Name) {
            $target = $this->name($node->class, $class);
            $confidence = $node->class->isSpecialClassName() ? 'inferred' : 'exact';
            $this->edge($owner, $node, $target, 'new', $confidence, 'new');
        } elseif ($node instanceof Expr\FuncCall) {
            $name = $node->name;
            $target = $name instanceof Node\Name ? $this->name($name, $class) : '?';
            $exact = $name instanceof Node\Name && ($name->hasAttribute('resolvedName') || $this->namespace === '');
            $this->edge($owner, $node, $target, 'calls', $exact ? 'exact' : 'unresolved', 'function call');
        } elseif (
            $node instanceof Expr\StaticCall
            || $node instanceof Expr\MethodCall
            || $node instanceof Expr\NullsafeMethodCall
        ) {
            $receiver = null;
            if ($node instanceof Expr\StaticCall) {
                if ($node->class instanceof Node\Name) {
                    $receiver = $this->name($node->class, $class);
                }
            } elseif ($node->var instanceof Expr\Variable && is_string($node->var->name)) {
                $receiver = $node->var->name === 'this' ? $class : ($types[$node->var->name] ?? null);
            }
            $method = $node->name instanceof Node\Identifier ? $node->name->toString() : '?';
            $dynamic = $receiver === null || $method === '?'
                || in_array(strtolower($receiver), ['static', 'parent'], true);
            $confidence = $dynamic ? 'unresolved' : 'inferred';
            $this->edge($owner, $node, ($receiver ?? '?') . '::' . $method, 'calls', $confidence, 'method dispatch');
        }
        if ($node instanceof Node\FunctionLike && ($comment = $node->getDocComment()) !== null) {
            $doc = $this->docs->parse(new TokenIterator($this->lexer->tokenize($comment->getText())));
            foreach ($doc->getThrowsTagValues() as $throws) {
                $this->edge($owner, $node, (string) $throws->type, 'throws', 'unresolved', '@throws');
            }
        }
    }
}

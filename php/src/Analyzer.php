<?php

declare(strict_types=1);

namespace Dog;

use Closure;
use PhpParser\Error;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPStan\PhpDocParser\Ast\Type;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;

/**
 * @phpstan-type Edge array{source?:string,target:string,type:string,confidence:string,line:int,evidence:string}
 * @phpstan-type Symbol array{id:string,kind:string,start:int,end:int,line:int,endLine:int,signature:string,imports:string,skeleton:string,rules?:array<string,int>,flows?:list<array{string,string,int}>,edges:list<Edge>}
 */
final class Analyzer
{
    use CollectionTypes;
    use ReceiverTypes;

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

    /** @var array<string,string> */
    private array $aliases = [];
    /** @var array<string,array<string,int>> */
    private array $templates = [];
    /** @var (Closure(Node,string,?string,string):list<Edge>)|null */
    private readonly ?Closure $resolver;

    /** @param (callable(Node,string,?string,string):list<Edge>)|null $resolver */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver === null ? null : $resolver(...);
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
        $config = new ParserConfig([]);
        $constants = new ConstExprParser($config);
        $this->lexer = new Lexer($config);
        $this->docs = new PhpDocParser($config, new TypeParser($config, $constants), $constants);
    }

    /** @return array{symbols:list<Symbol>,errors:list<string>} */
    public function parse(string $path, string $code): array
    {
        // Limit pathological token density before constructing an AST in the long-lived process.
        if (
            strlen($code) > 1024 * 1024 || substr_count($code, ';') > 20000
            || substr_count($code, '=>') > 20000 || substr_count($code, '(') > 30000
        ) {
            return ['symbols' => [], 'errors' => ['Parser resource limit']];
        }
        $this->path = $path;
        $this->code = $code;
        $this->namespace = '';
        $this->templates = $this->aliases = $this->imports = $this->symbols = [];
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
        $types = [];
        foreach ($nodes as $node) {
            if ($node instanceof Stmt\Namespace_) {
                $this->namespace = $node->name?->toString() ?? '';
                $this->aliases = $this->imports = [];
                if ($node->name !== null) {
                    $this->imports[] = 'namespace ' . $this->namespace . ';';
                }
                $this->scope($node->stmts);
                $types = [];
                continue;
            }
            if ($node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) {
                $this->imports[] = $this->source($node);
                $prefix = $node instanceof Stmt\GroupUse ? $node->prefix . '\\' : '';
                foreach ($node->uses as $use) {
                    if (($node->type | $use->type) === Stmt\Use_::TYPE_NORMAL) {
                        $this->aliases[$use->getAlias()->toLowerString()] = $prefix . $use->name;
                    }
                }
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
            $this->statement($node, $file, null, $types);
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
            $types = $this->properties($node, $class);
            $this->memberCollections($node, $types);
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
            if ($node instanceof Stmt\Function_) {
                $types = [];
            } elseif ($node instanceof Expr\Closure) {
                $isProperty = static fn(string $k): bool => str_starts_with($k, '->');
                $types = array_filter($types, $isProperty, ARRAY_FILTER_USE_KEY);
            }
            foreach ($node->getParams() as $param) {
                if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                    $variable = $param->var->name;
                    unset($types[$variable . '@'], $types[$variable . '|'], $types[$variable]);
                    unset($types[$variable . '[]'], $types[$variable . '#']);
                    $type = $param->type instanceof Node\NullableType ? $param->type->type : $param->type;
                    if ($type instanceof Node\Name) {
                        $types[$variable] = $this->name($type, $class);
                    }
                    if ($param->flags !== 0 && $class !== null) {
                        $prop = $this->add($param, 'property', $class . '::$' . $variable);
                        $this->typeEdges($prop, $param->type, $class, 'property');
                    }
                }
                $this->typeEdges($owner, $param->type, $class, 'parameter');
            }
            $this->parameters($node, $types, $this->templates[$class ?? ''] ?? []);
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
            if ($node instanceof Expr\BinaryOp) {
                $rule = RuleTerms::comparison($node);
                if ($rule !== null && count($this->symbols[$owner]['rules'] ?? []) < 12) {
                    $this->symbols[$owner]['rules'][$rule] = $rule === '@customer-rule' ? 18 : 28;
                }
            }
            $this->references($owner, $node, $class, $types);
            if ($this->resolver !== null) {
                $id = $this->symbols[$owner]['id'];
                foreach (($this->resolver)($node, $id, $class, $this->path) as $edge) {
                    $this->symbols[$owner]['edges'][] = $edge;
                }
            }
        }
        foreach ($node->getSubNodeNames() as $key) {
            $value = $node->{$key};
            $blockTypes = $types;
            foreach (is_array($value) ? $value : [$value] as $child) {
                if ($child instanceof Node && !$child instanceof Expr\Error) {
                    if ($key === 'stmts' && !$node instanceof Stmt\ClassLike) {
                        $this->statement($child, $owner, $class, $blockTypes);
                    } else {
                        $this->walk($child, $owner, $class, $types);
                    }
                }
            }
        }
    }

    /**
     * Propagate direct constructions only through a straight-line block. Do not join
     * branches or guess a receiver after aliases, nested writes or dynamic assignment.
     * @param array<string,string> $types
     */
    private function statement(Node $node, ?int $owner, ?string $class, array &$types): void
    {
        $expr = $node instanceof Stmt\Expression ? $node->expr : null;
        $assignment = $expr instanceof Expr\Assign && $expr->var instanceof Expr\Variable
            && is_string($expr->var->name) ? $expr : null;
        $element = $node instanceof Stmt\Foreach_ ? $this->element($node->expr, $types) : null;
        if ($types !== []) {
            $simple = $expr !== null || $node instanceof Stmt\Return_ || $node instanceof Stmt\Echo_
                || $node instanceof Stmt\Nop;
            $unsafe = static fn(Node $n): bool => ($n instanceof Expr\Assign && $n !== $assignment)
                || $n instanceof Expr\AssignRef || $n instanceof Expr\AssignOp || $n instanceof Expr\PreInc
                || $n instanceof Expr\PostInc || $n instanceof Expr\PreDec || $n instanceof Expr\PostDec
                || $n instanceof Expr\Include_ || $n instanceof Expr\Eval_
                || ($n instanceof Node\ClosureUse && $n->byRef);
            if (!$simple || (new NodeFinder())->findFirst($node, $unsafe) !== null) {
                $isProperty = static fn(string $k): bool => str_starts_with($k, '->');
                $types = array_filter($types, $isProperty, ARRAY_FILTER_USE_KEY);
            }
        }

        // Loop variables must never escape a possibly empty loop.
        if (
            $node instanceof Stmt\Foreach_ && $element !== null
            && $node->valueVar instanceof Expr\Variable && is_string($node->valueVar->name)
        ) {
            $loop = $types;
            $loop[$node->valueVar->name] = $element;
            $this->walk($node, $owner, $class, $loop);
            return;
        }

        // The right hand side still sees the previous receiver.
        $this->walk($node, $owner, $class, $types);
        if ($assignment !== null && $assignment->var instanceof Expr\Variable && is_string($assignment->var->name)) {
            $variable = $assignment->var->name;
            $producer = $this->producer($assignment->expr, $class, $types);
            $choices = $this->alternatives($assignment->expr, $class);
            $item = $this->elementReceiver($assignment->expr, $types);
            unset($types[$variable . '@'], $types[$variable . '|'], $types[$variable]);
            unset($types[$variable . '[]'], $types[$variable . '#']);
            if ($producer !== null) {
                $types[$variable . '@'] = $producer;
            }
            if ($choices !== null) {
                $types[$variable . '|'] = $choices;
            }
            if ($item !== null) {
                $types[$variable] = $item;
            }
            foreach ($this->documentation($node)?->getVarTagValues() ?? [] as $tag) {
                if ($tag->variableName === '' || $tag->variableName === '$' . $variable) {
                    $this->collectionType($types, $variable, $tag->type, $this->templates[$class ?? ''] ?? []);
                }
            }
            if ($assignment->expr instanceof Expr\New_ && $assignment->expr->class instanceof Node\Name) {
                $types[$variable] = $this->name($assignment->expr->class, $class);
            }
        }
    }

    /** @return array<string,string> */
    private function properties(Stmt\ClassLike $node, string $class): array
    {
        $properties = [];
        foreach ($node->getProperties() as $declaration) {
            $type = $declaration->type;
            $type = $type instanceof Node\NullableType ? $type->type : $type;
            if ($type instanceof Node\Name) {
                foreach ($declaration->props as $property) {
                    $properties['->' . $property->name] = $this->name($type, $class);
                }
            }
        }
        foreach ($node->getMethod('__construct')->params ?? [] as $param) {
            $type = $param->type instanceof Node\NullableType ? $param->type->type : $param->type;
            if (
                $param->flags !== 0 && $type instanceof Node\Name
                && $param->var instanceof Expr\Variable && is_string($param->var->name)
            ) {
                $properties['->' . $param->var->name] = $this->name($type, $class);
            }
        }
        return $properties;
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
            foreach ($node->adaptations as $adaptation) {
                $source = $adaptation->trait ?? (count($node->traits) === 1 ? $node->traits[0] : null);
                $traitName = $source === null ? '?' : $this->name($source, $class);
                $target = $traitName . '::' . $adaptation->method;
                $confidence = $source === null ? 'unresolved' : 'exact';
                $this->edge($owner, $adaptation, $target, 'adaptation', $confidence, 'trait adaptation');
                if ($adaptation instanceof Stmt\TraitUseAdaptation\Alias && $adaptation->newName !== null) {
                    $alias = $this->add($adaptation, 'alias', $class . '::' . $adaptation->newName);
                    $this->edge($alias, $adaptation, $target, 'alias', $confidence, 'trait alias');
                }
            }
        } elseif ($node instanceof Expr\Throw_) {
            $new = $node->expr;
            $type = $new instanceof Expr\New_ && $new->class instanceof Node\Name ? $new->class : null;
            $target = $type === null ? '?' : $this->name($type, $class);
            $confidence = $type === null || $type->isSpecialClassName() ? 'unresolved' : 'exact';
            $this->edge($owner, $node, $target, 'throws', $confidence, 'throw');
        } elseif ($node instanceof Expr\ClassConstFetch && $node->class instanceof Node\Name) {
            $target = $this->name($node->class, $class);
            $constant = $node->name instanceof Node\Identifier ? $node->name->toString() : '?';
            $literal = strtolower($constant) === 'class';
            $confidence = $node->class->isSpecialClassName() || $constant === '?' ? 'unresolved' : 'exact';
            $target = $literal ? $target : $target . '::' . $constant;
            $this->edge($owner, $node, $target, 'references', $confidence, 'class constant');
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
            } elseif (
                ($node->var instanceof Expr\PropertyFetch || $node->var instanceof Expr\NullsafePropertyFetch)
                && $node->var->var instanceof Expr\Variable && $node->var->var->name === 'this'
                && $node->var->name instanceof Node\Identifier
            ) {
                $receiver = $types['->' . $node->var->name] ?? null;
            } elseif ($node->var instanceof Expr\New_ && $node->var->class instanceof Node\Name) {
                $receiver = $this->name($node->var->class, $class);
            } else {
                $receiver = $this->elementReceiver($node->var, $types);
            }
            $method = $node->name instanceof Node\Identifier ? $node->name->toString() : '?';
            if ($receiver === null && $method !== '?' && !$node instanceof Expr\StaticCall) {
                $var = $node->var;
                $choices = $var instanceof Expr\Variable && is_string($var->name)
                    ? ($types[$var->name . '|'] ?? null) : $this->alternatives($var, $class);
                if ($choices !== null) {
                    foreach (explode('|', $choices) as $choice) {
                        $target = $choice . '::' . $method;
                        $this->edge($owner, $node, $target, 'calls', 'inferred', 'PHPStan conditional object type');
                    }
                    return;
                }
                $producer = $this->producer($var, $class, $types);
                if ($producer !== null) {
                    $this->symbols[$owner]['flows'][] = [$producer, $method, $node->getStartLine()];
                }
            }
            $dynamic = $receiver === null || $method === '?'
                || in_array(strtolower($receiver), ['static', 'parent'], true);
            $confidence = $dynamic ? 'unresolved' : 'inferred';
            $this->edge($owner, $node, ($receiver ?? '?') . '::' . $method, 'calls', $confidence, 'method dispatch');
        }
        if (
            ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike || $node instanceof Stmt\Property)
            && ($comment = $node->getDocComment()) !== null
        ) {
            $doc = $this->docs->parse(new TokenIterator($this->lexer->tokenize($comment->getText())));
            $local = [];
            foreach ($doc->getTags() as $tag) {
                if ($tag->value instanceof \PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode) {
                    $local[$tag->value->name] = count($local);
                    if ($tag->value->bound !== null) {
                        $this->docType($owner, $node, $tag->value->bound, $tag->name);
                    }
                }
            }
            if ($class !== null && $node instanceof Stmt\ClassLike) {
                $this->templates[$class] = $local;
            }
            foreach ($doc->getTags() as $tag) {
                $type = $tag->value->type ?? null;
                if (
                    $node instanceof Stmt\ClassMethod && $type instanceof Type\TypeNode
                    && in_array($tag->name, ['@return', '@phpstan-return'], true)
                ) {
                    $elements = [];
                    $templates = $local + ($this->templates[$class ?? ''] ?? []);
                    $this->collectionType($elements, 'result', $type, $templates);
                    if (isset($elements['result#'])) {
                        $this->edge($owner, $node, $elements['result#'], 'collection_item', 'inferred', $tag->name);
                    }
                }
                if ($type instanceof Type\IdentifierTypeNode) {
                    if (isset($local[$type->name])) {
                        continue;
                    }
                    $position = $this->templates[$class ?? ''][$type->name] ?? null;
                    if ($position !== null) {
                        if ($tag->name === '@return' && $node instanceof Stmt\ClassMethod) {
                            $slot = '@template:' . $class . ':' . $position;
                            $this->edge($owner, $node, $slot, 'template_return', 'unresolved', '@return');
                        }
                        continue;
                    }
                }
                if (
                    $type instanceof Type\GenericTypeNode && $node instanceof Stmt\ClassLike
                    && $type->type instanceof Type\IdentifierTypeNode
                    && in_array($tag->name, ['@extends','@implements'], true)
                ) {
                    $parent = $this->docName($type->type);
                    foreach ($type->genericTypes as $position => $arg) {
                        if ($parent === null || !$arg instanceof Type\IdentifierTypeNode || isset($local[$arg->name])) {
                            continue;
                        }
                        $concrete = $this->docName($arg);
                        if ($concrete !== null) {
                            $slot = '@template:' . $parent . ':' . $position;
                            $this->edge($owner, $node, $concrete, 'type_argument', 'inferred', $slot);
                        }
                    }
                }
                if ($type instanceof Type\TypeNode) {
                    $this->docType($owner, $node, $type, $tag->name);
                }
            }
        }
    }

    private function docType(int $owner, Node $node, Type\TypeNode $type, string $tag): void
    {
        if ($type instanceof Type\GenericTypeNode) {
            $this->docType($owner, $node, $type->type, $tag);
            foreach ($type->genericTypes as $parameter) {
                $this->docType($owner, $node, $parameter, $tag);
            }
        } elseif ($type instanceof Type\UnionTypeNode || $type instanceof Type\IntersectionTypeNode) {
            foreach ($type->types as $subtype) {
                $this->docType($owner, $node, $subtype, $tag);
            }
        } elseif ($type instanceof Type\NullableTypeNode || $type instanceof Type\ArrayTypeNode) {
            $this->docType($owner, $node, $type->type, $tag);
        } elseif ($type instanceof Type\IdentifierTypeNode) {
            $target = $this->docName($type);
            if ($target === null) {
                return;
            }
            $relation = $tag === '@throws' ? 'throws' : 'phpdoc';
            $this->edge($owner, $node, $target, $relation, 'inferred', $tag);
        }
    }

    private function docName(Type\IdentifierTypeNode $type): ?string
    {
            $parts = explode('\\', $type->name, 2);
            $alias = $this->aliases[strtolower($parts[0])] ?? null;
        if ($alias !== null) {
            $target = $alias . (isset($parts[1]) ? '\\' . $parts[1] : '');
        } elseif (str_starts_with($type->name, '\\')) {
            $target = substr($type->name, 1);
        } elseif (isset($parts[1]) || preg_match('/^[A-Z][A-Za-z0-9_]+$/D', $type->name)) {
            $target = $this->qualified($type->name);
        } else {
            return null;
        }
        return $target;
    }
}

<?php

declare(strict_types=1);

namespace Dog;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\Type;
use PHPStan\PhpDocParser\Parser\TokenIterator;

/**
 * An element type lives under a separate key ending in [] so that it cannot
 * be confused with the type of the collection itself. # marks collection APIs.
 */
trait CollectionTypes
{
    private function documentation(Node $node): ?PhpDocNode
    {
        $comment = $node->getDocComment();
        if ($comment === null) {
            return null;
        }
        return $this->docs->parse(new TokenIterator($this->lexer->tokenize($comment->getText())));
    }

    /**
     * @param array<string,string> $types
     * @param array<string,int> $templates
     */
    private function collectionType(
        array &$types,
        string $key,
        Type\TypeNode $type,
        array $templates
    ): void {
        $collection = false;
        if ($type instanceof Type\NullableTypeNode) {
            $type = $type->type;
        }
        if ($type instanceof Type\ArrayTypeNode) {
            $item = $type->type;
        } elseif ($type instanceof Type\GenericTypeNode && $type->type instanceof Type\IdentifierTypeNode) {
            $name = $this->docName($type->type);
            $collection = in_array($name, [
                'Illuminate\Support\Collection', 'Illuminate\Support\LazyCollection',
                'Illuminate\Database\Eloquent\Collection', 'Illuminate\Support\Enumerable',
                'Collection', 'LazyCollection',
            ], true);
            $builtin = strtolower(ltrim($type->type->name, '\\'));
            $collections = [
                'array', 'list', 'non-empty-array', 'non-empty-list', 'iterable',
                'traversable', 'iterator', 'iteratoraggregate', 'generator',
            ];
            if (!$collection && !in_array($builtin, $collections, true)) {
                return;
            }
            $item = $type->genericTypes[1] ?? $type->genericTypes[0] ?? null;
        } else {
            return;
        }
        if (!$item instanceof Type\IdentifierTypeNode || isset($templates[$item->name])) {
            return;
        }
        $target = $this->docName($item);
        if ($target !== null) {
            $types[$key . '[]'] = $target;
            if ($collection) {
                $types[$key . '#'] = $target;
            }
        }
    }

    /**
     * @param array<string,string> $types
     * @param array<string,int> $templates
     */
    private function parameters(Node\FunctionLike $node, array &$types, array $templates): void
    {
        $doc = $this->documentation($node);
        if ($doc === null) {
            return;
        }
        foreach ($doc->getTemplateTagValues() as $template) {
            $templates[$template->name] = 0;
        }
        $params = [];
        foreach ($node->getParams() as $param) {
            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                $params[$param->var->name] = true;
            }
        }
        foreach (['@param', '@phpstan-param'] as $tag) {
            foreach ($doc->getParamTagValues($tag) as $param) {
                $key = ltrim($param->parameterName, '$');
                if (isset($params[$key])) {
                    $this->collectionType($types, $key, $param->type, $templates);
                }
            }
        }
    }

    /** @param array<string,string> $types */
    private function memberCollections(Stmt\ClassLike $node, array &$types): void
    {
        $templates = [];
        foreach ($this->documentation($node)?->getTemplateTagValues() ?? [] as $template) {
            $templates[$template->name] = 0;
        }
        foreach ($node->getProperties() as $property) {
            foreach ($this->documentation($property)?->getVarTagValues() ?? [] as $tag) {
                foreach ($property->props as $prop) {
                    $this->collectionType($types, '->' . $prop->name, $tag->type, $templates);
                }
            }
        }
        foreach ($node->getMethods() as $method) {
            $doc = $this->documentation($method);
            if ($doc === null) {
                continue;
            }
            $local = $templates;
            foreach ($doc->getTemplateTagValues() as $template) {
                $local[$template->name] = 0;
            }
            foreach ($doc->getReturnTagValues() as $tag) {
                $key = '->' . $method->name->toLowerString() . '()';
                $this->collectionType($types, $key, $tag->type, $local);
            }
            if ($method->name->toLowerString() === '__construct') {
                $parameters = [];
                $this->parameters($method, $parameters, $local);
                foreach ($method->params as $param) {
                    if ($param->flags && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                        $name = $param->var->name;
                        foreach (['[]', '#'] as $suffix) {
                            if (isset($parameters[$name . $suffix])) {
                                $types['->' . $name . $suffix] = $parameters[$name . $suffix];
                            }
                        }
                    }
                }
            }
        }
    }

    /** @param array<string,string> $types */
    private function element(Expr $source, array $types, string $suffix = '[]', int $depth = 0): ?string
    {
        if ($source instanceof Expr\Variable && is_string($source->name)) {
            return $types[$source->name . $suffix] ?? null;
        }
        $method = $source instanceof Expr\MethodCall || $source instanceof Expr\NullsafeMethodCall;
        if ($method && $source->isFirstClassCallable()) {
            return null;
        }
        if (
            ($method || $source instanceof Expr\PropertyFetch || $source instanceof Expr\NullsafePropertyFetch)
            && $source->name instanceof Node\Identifier
        ) {
            if ($source->var instanceof Expr\Variable && $source->var->name === 'this') {
                $name = $method ? $source->name->toLowerString() . '()' : $source->name->toString();
                return $types['->' . $name . $suffix] ?? null;
            }
            $preserving = ['filter', 'reject', 'values', 'unique', 'sortby', 'where', 'take', 'skip', 'reverse'];
            if ($method && $depth < 8 && in_array($source->name->toLowerString(), $preserving, true)) {
                return $this->element($source->var, $types, '#', $depth + 1);
            }
        }
        return null;
    }

    /** @param array<string,string> $types */
    private function elementReceiver(Expr $expr, array $types): ?string
    {
        if ($expr instanceof Expr\ArrayDimFetch) {
            return $this->element($expr->var, $types);
        }
        if (
            ($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall)
            && $expr->name instanceof Node\Identifier && !$expr->isFirstClassCallable()
            && in_array($expr->name->toLowerString(), ['first', 'last', 'sole', 'get', 'firstorfail'], true)
        ) {
            return $this->element($expr->var, $types, '#');
        }
        return null;
    }
}

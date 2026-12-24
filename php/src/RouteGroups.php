<?php

declare(strict_types=1);

namespace Dog;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use WeakMap;

/**
 * Propagate route attributes only inside the group's callback. The analyzer visits
 * parents before children, so no mutable "current group" leaks into sibling routes.
 *
 * @phpstan-import-type Edge from Analyzer
 * @phpstan-type GroupAttributes array{controller:?string,namespace:?string,middleware:list<?string>}
 */
final class RouteGroups
{
    private const VERBS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'match', 'any'];

    /** @var WeakMap<Node,GroupAttributes> */
    private WeakMap $contexts;
    /** @var WeakMap<Node,bool> */
    private WeakMap $expanded;

    public function __construct()
    {
        $this->contexts = new WeakMap();
        $this->expanded = new WeakMap();
    }

    public function isGroupPart(Node $node): bool
    {
        return isset($this->expanded[$node]);
    }

    /** @return list<Edge> */
    public function __invoke(Node $node, string $owner, ?string $class, string $path): array
    {
        $context = $this->contexts[$node] ?? null;
        if ($context !== null) {
            foreach ($node->getSubNodeNames() as $key) {
                $value = $node->{$key};
                foreach (is_array($value) ? $value : [$value] as $child) {
                    if (
                        $child instanceof Node && !$child instanceof Node\FunctionLike
                        && !$child instanceof Node\Stmt\ClassLike
                    ) {
                        $this->contexts[$child] = $context;
                    }
                }
            }
        }
        if (
            isset($this->expanded[$node]) || !($node instanceof Expr\StaticCall || $node instanceof Expr\MethodCall)
            || !$node->name instanceof Node\Identifier
        ) {
            return [];
        }
        $op = $node->name->toLowerString();
        if (!in_array($op, self::VERBS, true) && $op !== 'group' && $op !== 'middleware') {
            return [];
        }

        $chain = [];
        $call = $node;
        while ($call instanceof Expr\MethodCall) {
            if (!$call->name instanceof Node\Identifier || $call->isFirstClassCallable() || count($chain) > 32) {
                return [];
            }
            $chain[] = $call;
            $call = $call->var;
        }
        if (
            !$call instanceof Expr\StaticCall || !$call->name instanceof Node\Identifier
            || !$call->class instanceof Node\Name || $call->isFirstClassCallable()
            || !in_array(self::resolve($call->class), ['Route', 'Illuminate\\Support\\Facades\\Route'], true)
        ) {
            return [];
        }
        $chain[] = $call;
        $attributes = $context ?? ['controller' => null, 'namespace' => '', 'middleware' => []];
        $registration = null;
        $action = null;
        foreach (array_reverse($chain) as $part) {
            if (!$part->name instanceof Node\Identifier) {
                return [];
            }
            $name = $part->name->toLowerString();
            if ($name === 'group') {
                $options = self::arg($part, 0, 'attributes');
                $callback = self::arg($part, 1, 'routes') ?? self::arg($part, 0, 'callback') ?? $options;
                if ($options instanceof Expr\Array_) {
                    foreach ($options->items as $item) {
                        if ($item->key instanceof String_) {
                            $attributes = self::attribute($attributes, $item->key->value, $item->value);
                        }
                    }
                }
                if (!$callback instanceof Expr\Closure && !$callback instanceof Expr\ArrowFunction) {
                    return [];
                }
                $this->contexts[$callback] = $attributes;
                foreach ($chain as $inner) {
                    $this->expanded[$inner] = true;
                }
                return [];
            }
            if (in_array($name, self::VERBS, true)) {
                $registration = $part;
                $action = self::arg($part, $name === 'match' ? 2 : 1, 'action');
            } elseif (in_array($name, ['controller', 'namespace', 'middleware'], true)) {
                $attributes = self::attribute($attributes, $name, self::arg($part, 0, $name));
            } elseif (!in_array($name, ['name', 'prefix', 'domain', 'where', 'as'], true)) {
                return [];
            }
        }
        if ($registration === null) {
            return [];
        }
        $legacy = $action instanceof String_ && str_contains($action->value, '@');
        if ($context === null && $registration === $call && !$legacy) {
            return [];
        }
        foreach ($chain as $inner) {
            $this->expanded[$inner] = true;
        }
        $target = self::action($attributes, $action);
        $line = $registration->getStartLine();
        $edges = [self::edge($owner, $target, 'route', $line, $legacy ? 'legacy action' : 'route group')];
        foreach (array_unique($attributes['middleware']) as $middleware) {
            $edges[] = self::edge($target ?? $owner, $middleware, 'middleware', $line, 'route middleware');
        }
        return $edges;
    }

    /**
     * @param GroupAttributes $context
     * @return GroupAttributes
     */
    private static function attribute(array $context, string $name, ?Expr $value): array
    {
        if ($name === 'controller') {
            $context['controller'] = self::reference($value);
        } elseif ($name === 'namespace') {
            $parent = $context['namespace'];
            $part = self::reference($value);
            $context['namespace'] = $parent === null || $part === null ? null : ltrim($parent . '\\' . $part, '\\');
        } elseif ($name === 'middleware') {
            $values = $value instanceof Expr\Array_ ? $value->items : [$value];
            foreach ($values as $item) {
                $expr = $item instanceof Node\ArrayItem ? $item->value : $item;
                $target = self::reference($expr);
                if ($expr instanceof String_) {
                    $alias = explode(':', $expr->value, 2)[0];
                    if (preg_match('/^[a-zA-Z0-9._-]{1,128}$/D', $alias)) {
                        $target = 'middleware:' . $alias;
                    }
                }
                if (count($context['middleware']) >= 32) {
                    break;
                }
                $context['middleware'][] = $target;
            }
        }
        return $context;
    }

    /** @param GroupAttributes $context */
    private static function action(array $context, ?Expr $action): ?string
    {
        $controller = $context['controller'];
        if ($action instanceof String_) {
            $method = $action->value;
            if (str_contains($method, '@')) {
                [$literal, $method] = explode('@', $method, 2);
                $controller = self::literalClass($literal);
                if ($controller !== null && !str_starts_with($literal, '\\')) {
                    $prefix = $context['namespace'];
                    $controller = $prefix === null ? null : ltrim($prefix . '\\' . $controller, '\\');
                }
            }
        } elseif ($action instanceof Expr\Array_) {
            $controller = self::reference($action->items[0]->value ?? null);
            $name = $action->items[1]->value ?? null;
            $method = $name instanceof String_ ? $name->value : '';
        } else {
            $controller = self::reference($action);
            $method = '__invoke';
        }
        return $controller !== null && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $method)
            ? $controller . '::' . $method : null;
    }

    private static function reference(?Expr $expr): ?string
    {
        if ($expr instanceof String_) {
            return self::literalClass($expr->value);
        }
        if (
            $expr instanceof Expr\ClassConstFetch && $expr->class instanceof Node\Name
            && $expr->name instanceof Node\Identifier && $expr->name->toLowerString() === 'class'
        ) {
            return self::resolve($expr->class);
        }
        return null;
    }

    private static function literalClass(string $literal): ?string
    {
        $literal = ltrim($literal, '\\');
        if (strlen($literal) > 512) {
            return null;
        }
        foreach (explode('\\', $literal) as $part) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $part)) {
                return null;
            }
        }
        return $literal;
    }

    private static function resolve(Node\Name $class): ?string
    {
        $name = $class->getAttribute('resolvedName');
        return $class->isSpecialClassName() ? null : ($name instanceof Node\Name ? $name : $class)->toString();
    }

    private static function arg(Expr\CallLike $call, int $index, string $name): ?Expr
    {
        foreach ($call->getRawArgs() as $i => $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack) {
                return null;
            }
            if ($arg->name !== null ? $arg->name->toString() === $name : $i === $index) {
                return $arg->value;
            }
        }
        return null;
    }

    /** @return Edge */
    private static function edge(string $source, ?string $target, string $type, int $line, string $evidence): array
    {
        return [
            'source' => $source,
            'target' => $target ?? '?',
            'type' => $type,
            'confidence' => $target === null ? 'unresolved' : 'inferred',
            'line' => $line,
            'evidence' => $evidence,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Dog;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Type\ObjectType;
use PHPStan\Type\UnionType;

trait ReceiverTypes
{
    /** @param array<string,string> $types */
    private function producer(Expr $expr, ?string $class, array $types, bool $terminal = true): ?string
    {
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $types[$expr->name . '@'] ?? null;
        }
        if (!$expr instanceof Expr\CallLike || $expr->isFirstClassCallable()) {
            return null;
        }
        $model = QueryChain::model($expr, $class);
        if ($model !== null) {
            return $model;
        }
        if (
            !($expr instanceof Expr\StaticCall || $expr instanceof Expr\MethodCall
            || $expr instanceof Expr\NullsafeMethodCall) || !$expr->name instanceof Node\Identifier
        ) {
            return null;
        }
        if (
            $terminal && !$expr instanceof Expr\StaticCall
            && in_array($expr->name->toLowerString(), ['first', 'last', 'sole', 'firstorfail'], true)
        ) {
            $origin = $this->producer($expr->var, $class, $types, false);
            if ($origin !== null && str_contains($origin, '::') && !str_ends_with($origin, '[]')) {
                return $origin . '[]';
            }
        }
        $base = null;
        if ($expr instanceof Expr\StaticCall && $expr->class instanceof Node\Name) {
            $base = $this->name($expr->class, $class);
        } elseif (!$expr instanceof Expr\StaticCall) {
            $var = $expr->var;
            if ($var instanceof Expr\Variable && is_string($var->name)) {
                $base = $var->name === 'this' ? $class : ($types[$var->name] ?? null);
            } elseif (
                $var instanceof Expr\PropertyFetch && $var->var instanceof Expr\Variable
                && $var->var->name === 'this' && $var->name instanceof Node\Identifier
            ) {
                $base = $types['->' . $var->name] ?? null;
            } elseif ($var instanceof Expr\New_ && $var->class instanceof Node\Name) {
                $base = $this->name($var->class, $class);
            }
        }
        return $base === null ? null : $base . '::' . $expr->name;
    }

    /** Infer a closed set of locally constructed alternatives without a reflection provider. */
    private function alternatives(Expr $expr, ?string $class): ?string
    {
        if ($expr instanceof Expr\Ternary) {
            $values = [$expr->if, $expr->else];
        } elseif ($expr instanceof Expr\Match_ && count($expr->arms) <= 16) {
            $values = array_map(static fn(Node\MatchArm $arm): Expr => $arm->body, $expr->arms);
        } else {
            return null;
        }
        $types = [];
        foreach ($values as $value) {
            if ($value instanceof Expr\New_ && $value->class instanceof Node\Name) {
                $id = $this->name($value->class, $class);
                if (in_array(strtolower($id), ['static', 'parent', 'self'], true)) {
                    return null;
                }
                $types[strtolower($id)] = new ObjectType($id);
            } elseif ($value instanceof Expr\ConstFetch && $value->name->toLowerString() === 'null') {
                continue; // Null contributes no dispatch target.
            } else {
                return null;
            }
        }
        $types = array_values($types);
        if (!$types) {
            return null;
        }
        $type = count($types) === 1 ? $types[0] : new UnionType($types);
        $names = $type->getObjectClassNames();
        return $names ? implode('|', $names) : null;
    }
}

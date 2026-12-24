<?php

declare(strict_types=1);

namespace Dog;

use PhpParser\Node;
use PhpParser\Node\Expr;

/** Recognize a single-model result shape. The index must separately check ancestry. */
final class QueryChain
{
    private const FILTERS = [
        'where', 'orwhere', 'wherekey', 'wherein', 'wherenotin', 'wherenull', 'wherenotnull',
        'wherebetween', 'wheredate', 'whereraw', 'wherehas', 'wheredoesnthave', 'has', 'doesnthave',
        'with', 'without', 'withcount', 'withtrashed', 'onlytrashed', 'withouttrashed',
        'select', 'addselect', 'distinct', 'orderby', 'orderbydesc', 'latest', 'oldest',
        'limit', 'take', 'skip', 'offset', 'lockforupdate', 'withoutglobalscopes', 'withoutglobalscope',
    ];

    public static function model(Expr $expr, ?string $class): ?string
    {
        for ($depth = 0; $depth <= 16; ++$depth) {
            if (
                !($expr instanceof Expr\StaticCall || $expr instanceof Expr\MethodCall
                    || $expr instanceof Expr\NullsafeMethodCall)
                || !$expr->name instanceof Node\Identifier || $expr->isFirstClassCallable()
            ) {
                return null;
            }
            $name = $expr->name->toLowerString();
            if ($depth === 0) {
                if (!self::single($expr, $name)) {
                    return null;
                }
            } elseif (
                !in_array($name, self::FILTERS, true)
                && !($expr instanceof Expr\StaticCall && $name === 'query')
            ) {
                return null;
            }
            if ($expr instanceof Expr\StaticCall) {
                if (!$expr->class instanceof Node\Name) {
                    return null;
                }
                if ($expr->class->isSpecialClassName()) {
                    return $expr->class->toLowerString() === 'parent' ? null : $class;
                }
                $resolved = $expr->class->getAttribute('resolvedName');
                return $resolved instanceof Node\Name ? $resolved->toString() : $expr->class->toString();
            }
            $expr = $expr->var;
        }
        return null;
    }

    private static function single(Expr\CallLike $call, string $method): bool
    {
        if (in_array($method, ['find', 'findorfail'], true)) {
            // Array and Arrayable identifiers can return collections.
            $id = $call->getArgs()[0] ?? null;
            return $id !== null && !$id->unpack && ($id->name === null || $id->name->toString() === 'id')
                && ($id->value instanceof Node\Scalar\String_ || $id->value instanceof Node\Scalar\Int_);
        }
        return in_array($method, [
            'first', 'firstorfail', 'firstwhere', 'sole', 'firstornew', 'firstorcreate', 'updateorcreate',
        ], true);
    }
}

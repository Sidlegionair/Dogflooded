<?php

declare(strict_types=1);

namespace Dog;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar\String_;

/** Retrieval hints only. Never persist customer literals or evaluate a condition. */
final class RuleTerms
{
    public static function comparison(BinaryOp $node): ?string
    {
        $literal = $node->right instanceof String_ ? $node->right : $node->left;
        $other = $literal === $node->right ? $node->left : $node->right;
        if (!$literal instanceof String_) {
            return null;
        }
        if (
            $node instanceof BinaryOp\GreaterOrEqual || $node instanceof BinaryOp\SmallerOrEqual
            || $node instanceof BinaryOp\Greater || $node instanceof BinaryOp\Smaller
        ) {
            return self::dateKey($literal->value);
        }
        if (
            ($node instanceof BinaryOp\Identical || $node instanceof BinaryOp\Equal)
            && $other instanceof Expr\Variable && is_string($other->name)
            && array_intersect(['customer', 'account'], TaskTerms::words($other->name))
        ) {
            return '@customer-rule';
        }
        return null;
    }

    private static function dateKey(string $date): ?string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m)) {
            return null;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? '@date-' . $date : null;
    }

    /** @return list<string> */
    public static function query(string $task): array
    {
        $terms = [];
        if (preg_match('/\b\d{4}-\d{2}-\d{2}\b/', $task, $m)) {
            $terms[] = self::dateKey($m[0]);
        } elseif (
            preg_match('/\b(\d{1,2})\s+([a-z]+)\s+(\d{4})\b/i', $task, $m)
        ) {
            $months = explode(
                ' ',
                'januari februari maart april mei juni juli augustus september oktober november december'
            );
            $i = array_search(strtolower($m[2]), $months, true);
            if ($i !== false) {
                $terms[] = self::dateKey(sprintf('%s-%02d-%02d', $m[3], $i + 1, (int) $m[1]));
            }
        }
        if ($terms || preg_match('/\b(uitzondering|afwijking|override|exception)\b/i', $task)) {
            if (preg_match('/\b(klant|customer|account|opdrachtgever)\b/i', $task)) {
                $terms[] = '@customer-rule';
            }
        }
        return array_values(array_filter($terms));
    }
}

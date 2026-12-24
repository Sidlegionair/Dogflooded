<?php

declare(strict_types=1);

namespace Dog;

/**
 * @phpstan-type Edge array{source:string,target:string,type:string,confidence:string,path:string,line:int,evidence:string,depth:int}
 * @phpstan-type Result array{edges:list<Edge>,truncated:bool,cycles:list<list<string>>}
 */
final readonly class Graph
{
    public function __construct(private Index $index)
    {
    }

    /**
     * The whole walk observes a single SQLite snapshot, even during concurrent refreshes.
     * @param array<string,mixed> $args
     * @return Result
     */
    public function traverse(array $args): array
    {
        $this->index->rows('SAVEPOINT graph_snapshot');
        try {
            return $this->walk($args);
        } finally {
            $this->index->rows('RELEASE graph_snapshot');
        }
    }

    /**
     * @param array<string,mixed> $args
     * @return Result
     */
    private function walk(array $args): array
    {
        $root = is_string($args['symbol'] ?? null) ? $args['symbol'] : '';
        $direction = $args['direction'] ?? 'out';
        $depth = is_int($args['depth'] ?? null) ? max(1, min(8, $args['depth'])) : 2;
        $limit = is_int($args['limit'] ?? null) ? max(1, min(500, $args['limit'])) : 100;
        $type = is_string($args['type'] ?? null) ? $args['type'] : null;
        $frontier = [strtolower($root) => $root];
        $visited = $frontier;
        $edges = [];
        $seen = [];
        $truncated = false;
        for ($hop = 1; $hop <= $depth && $frontier; ++$hop) {
            $next = [];
            $params = array_values($frontier);
            // Reuse bound slots for bidirectional lookups on SQLite builds limited to 999 parameters.
            $marks = '?' . implode(',?', range(1, count($params)));
            $where = match ($direction) {
                'in' => "target IN ($marks)",
                'both' => "(source IN ($marks) OR target IN ($marks))",
                default => "source IN ($marks)",
            };
            if ($type !== null) {
                $where .= ' AND type=?';
                $params[] = $type;
            }
            // In both directions some rows may already be visible from an earlier hop.
            // At most $limit rows have been seen, so one extra always detects overflow.
            $params[] = $limit + 1;
            $sql = "SELECT rowid,source,target,type,confidence,path,line,evidence FROM edges
                    WHERE $where ORDER BY source,target,type,path,line,confidence,evidence,rowid LIMIT ?";
            /** @var list<array{rowid:int,source:string,target:string,type:string,confidence:string,path:string,line:int,evidence:string}> $rows */
            $rows = $this->index->rows($sql, $params);
            foreach ($rows as $edge) {
                if (isset($seen[$edge['rowid']])) {
                    continue;
                }
                if (count($edges) >= $limit) {
                    $truncated = true;
                    break 2;
                }
                $seen[$edge['rowid']] = true;
                unset($edge['rowid']);
                $edges[] = $edge + ['depth' => $hop];
                if ($edge['confidence'] === 'unresolved') {
                    continue;
                }
                foreach ([$edge['source'], $edge['target']] as $symbol) {
                    $key = strtolower($symbol);
                    if (!isset($visited[$key])) {
                        $next[$key] = $visited[$key] = $symbol;
                    }
                }
            }
            $frontier = $next;
        }
        return ['edges' => $edges, 'truncated' => $truncated, 'cycles' => self::cycles($edges)];
    }

    /**
     * Tarjan components of the visible directed subgraph. Inferred edges yield candidate cycles.
     * @param list<Edge> $edges
     * @return list<list<string>>
     */
    private static function cycles(array $edges): array
    {
        $adjacent = $names = [];
        foreach ($edges as $edge) {
            if ($edge['confidence'] === 'unresolved') {
                continue;
            }
            $from = strtolower($edge['source']);
            $to = strtolower($edge['target']);
            $names[$from] = $edge['source'];
            $names[$to] ??= $edge['target'];
            $adjacent[$from][$to] = true;
        }

        $order = $low = $stack = $active = $cycles = [];
        $visit = static function (string $node) use (
            &$visit,
            &$order,
            &$low,
            &$stack,
            &$active,
            &$cycles,
            $adjacent,
            $names
        ): void {
            $order[$node] = $low[$node] = count($order);
            $stack[] = $node;
            $active[$node] = true;
            foreach (array_keys($adjacent[$node] ?? []) as $target) {
                if (!isset($order[$target])) {
                    $visit((string) $target);
                    $low[$node] = min($low[$node], $low[$target]);
                } elseif (isset($active[$target])) {
                    $low[$node] = min($low[$node], $order[$target]);
                }
            }
            if ($low[$node] !== $order[$node]) {
                return;
            }
            $group = [];
            do {
                $member = array_pop($stack);
                unset($active[$member]);
                $group[] = $names[$member];
            } while ($member !== $node);
            if (count($group) > 1 || isset($adjacent[$node][$node])) {
                sort($group, SORT_STRING);
                $cycles[] = $group;
            }
        };
        foreach (array_keys($adjacent) as $node) {
            if (!isset($order[$node])) {
                $visit((string) $node);
            }
        }
        return $cycles;
    }
}

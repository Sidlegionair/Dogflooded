<?php

declare(strict_types=1);

namespace Dog;

use InvalidArgumentException;

/**
 * @phpstan-import-type Edge from Graph
 * @phpstan-type Hunk array{string,int,int}
 */
final readonly class Impact
{
    public function __construct(private Index $index)
    {
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public function tests(array $args): array
    {
        if (isset($args['diff'])) {
            return ['error' => 'expected_symbol_or_path'];
        }
        $result = $this->impact($args);
        unset($result['consumers'], $result['entryPoints']);
        return $result;
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public function impact(array $args): array
    {
        $inputs = array_intersect_key($args, array_flip(['symbol', 'path', 'diff']));
        if (count($inputs) !== 1 || !is_string(reset($inputs)) || reset($inputs) === '') {
            return ['error' => 'expected_one_input'];
        }
        $depth = is_int($args['depth'] ?? null) ? max(1, min(8, $args['depth'])) : 3;
        $limit = is_int($args['limit'] ?? null) ? max(1, min(100, $args['limit'])) : 50;
        $this->index->rows('SAVEPOINT impact_snapshot');
        try {
            [$roots, $unmapped, $truncated] = $this->roots((string) key($inputs), reset($inputs), $limit);
            if (!$roots) {
                return ['error' => 'not_found', 'unmapped' => $unmapped];
            }
            $result = $this->reverse($roots, $depth, $limit);
            $result['truncated'] = $result['truncated'] || $truncated;
            if ($unmapped) {
                $result['unmapped'] = $unmapped;
            }
            return $result;
        } catch (InvalidArgumentException $exception) {
            return ['error' => $exception->getMessage()];
        } finally {
            $this->index->rows('RELEASE impact_snapshot');
        }
    }

    /** @return array{list<string>,int,bool} */
    private function roots(string $kind, string $input, int $limit): array
    {
        if ($kind === 'symbol') {
            $rows = $this->index->rows('SELECT id FROM symbols WHERE id=? LIMIT 2', [$input]);
            if (count($rows) > 1) {
                throw new InvalidArgumentException('ambiguous');
            }
            return [$rows ? [(string) $rows[0]['id']] : [], 0, false];
        }
        $ranges = $kind === 'path' ? [[$input, 1, PHP_INT_MAX]] : $this->hunks($input);
        $roots = [];
        $unmapped = 0;
        foreach ($ranges as [$path, $start, $end]) {
            $hits = $this->index->rows(
                'SELECT id FROM symbols WHERE path=? AND line<=? AND endLine>=?
                 ORDER BY endLine-line,line,id LIMIT ?',
                [$path, $end, $start, $limit + 1]
            );
            if (!$hits) {
                ++$unmapped;
            }
            foreach ($hits as $row) {
                $id = (string) $row['id'];
                $roots[strtolower($id)] = $id;
                if (count($roots) > $limit) {
                    return [array_slice(array_values($roots), 0, $limit), $unmapped, true];
                }
            }
        }
        return [array_values($roots), $unmapped, false];
    }

    /**
     * Only map changes to the current (new) side. Keep deleted files unmapped.
     * Consume lines using hunk counts so an added line starting with ++ cannot redirect a lookup.
     * @return list<Hunk>
     */
    private function hunks(string $diff): array
    {
        if (strlen($diff) > 65536 || str_contains($diff, "\0")) {
            throw new InvalidArgumentException('invalid_diff');
        }
        $lines = explode("\n", str_replace("\r\n", "\n", $diff));
        $ranges = [];
        $path = null;
        $count = count($lines);
        for ($i = 0; $i < $count; ++$i) {
            $line = $lines[$i];
            if (str_starts_with($line, 'diff --git ')) {
                $path = null;
            }
            if (str_starts_with($line, '--- ') && str_starts_with($lines[$i + 1] ?? '', '+++ ')) {
                $path = explode("\t", substr($lines[++$i], 4), 2)[0];
                if (str_starts_with($path, 'b/')) {
                    $path = substr($path, 2);
                }
                continue;
            }
            if (!str_starts_with($line, '@@')) {
                continue;
            }
            if (
                !$path
                || !preg_match('/^@@ -[0-9]{1,9}(?:,([0-9]{1,9}))? \+([0-9]{1,9})(?:,([0-9]{1,9}))? @@/', $line, $m)
            ) {
                throw new InvalidArgumentException('invalid_diff');
            }
            $old = $m[1] === '' ? 1 : (int) $m[1];
            $new = (int) ($m[3] ?? 1);
            $position = max(1, (int) $m[2]);
            $start = null;
            while ($old || $new) {
                $prefix = $lines[++$i][0] ?? '';
                if ($prefix === '\\') {
                    continue;
                }
                if (!in_array($prefix, ['+', '-', ' '], true)) {
                    throw new InvalidArgumentException('invalid_diff');
                }
                if ($prefix === ' ' && $start !== null) {
                    $ranges[] = [$path, $start, max($start, $position - 1)];
                    $start = null;
                } elseif ($prefix !== ' ') {
                    $start ??= $position;
                }
                if ($prefix !== '-') {
                    ++$position;
                    --$new;
                }
                if ($prefix !== '+') {
                    --$old;
                }
                if ($old < 0 || $new < 0) {
                    throw new InvalidArgumentException('invalid_diff');
                }
            }
            if ($start !== null) {
                $ranges[] = [$path, $start, max($start, $position - 1)];
            }
            if (count($ranges) > 128) {
                throw new InvalidArgumentException('too_many_changes');
            }
        }
        if (!$ranges) {
            throw new InvalidArgumentException('invalid_diff');
        }
        return $ranges;
    }

    /**
     * Share each hop across all changed symbols and apply a single result limit.
     * @param list<string> $roots
     * @return array{roots:list<string>,consumers:list<Edge>,entryPoints:list<Edge>,tests:list<Edge>,gaps:list<string>,truncated:bool}
     */
    private function reverse(array $roots, int $depth, int $limit): array
    {
        $frontier = array_map('strtolower', $roots);
        $visited = array_fill_keys($frontier, true);
        $consumers = $entryPoints = $tests = $dependencies = $tested = [];
        $truncated = false;
        for ($hop = 1; $hop <= $depth && $frontier; ++$hop) {
            $marks = implode(',', array_fill(0, count($frontier), '?'));
            $frontier[] = $limit + 1;
            /** @var list<array{source:string,target:string,type:string,confidence:string,path:string,line:int,evidence:string}> $rows */
            $rows = $this->index->rows(
                "SELECT source,target,type,confidence,path,line,evidence FROM edges
                 WHERE target IN ($marks) AND confidence IN ('exact','inferred')
                 ORDER BY type IN ('tests','route','schedule','command','listen') DESC,source,target,path,line,type
                 LIMIT ?",
                $frontier
            );
            $frontier = [];
            foreach ($rows as $row) {
                if ($limit-- === 0) {
                    $truncated = true;
                    break 2;
                }
                $edge = $row + ['depth' => $hop];
                $source = strtolower($row['source']);
                $target = strtolower($row['target']);
                if (preg_match('~(?:^|/)tests/|Test\.php$~i', $row['path'])) {
                    $tested[$target] = true;
                    $tests[] = $edge;
                    continue;
                }
                if (in_array($row['type'], ['route', 'schedule', 'command', 'listen', 'gate'], true)) {
                    $entryPoints[] = $edge;
                } else {
                    $consumers[] = $edge;
                }
                $dependencies[$source][] = $target;
                if (!isset($visited[$source])) {
                    $visited[$source] = true;
                    $frontier[] = $source;
                }
            }
        }
        // Propagate test evidence through the returned edges, including shared callers.
        $pending = array_keys($tested);
        for ($hop = 1; $hop < $depth && $pending; ++$hop) {
            $next = [];
            foreach ($pending as $source) {
                foreach ($dependencies[$source] ?? [] as $target) {
                    if (!isset($tested[$target])) {
                        $tested[$target] = true;
                        $next[] = $target;
                    }
                }
            }
            $pending = $next;
        }
        $gaps = array_values(array_filter($roots, static fn(string $id): bool => !isset($tested[strtolower($id)])));
        return compact('roots', 'consumers', 'entryPoints', 'tests', 'gaps', 'truncated');
    }
}

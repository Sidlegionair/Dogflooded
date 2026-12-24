<?php

declare(strict_types=1);

namespace Dog;

/** @phpstan-type Candidate array{id:string,reason:string,priority:int,score:int} */
final readonly class Context
{
    private const LIMIT = 32;

    public function __construct(private Index $index, private Session $session)
    {
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public function build(array $args): array
    {
        $task = $args['task'] ?? '';
        if (!is_string($task) || trim($task) === '') {
            return ['error' => 'task_required'];
        }
        $entries = $args['entryPoints'] ?? [];
        if (!is_array($entries) || count($entries) > 10) {
            return ['error' => 'invalid_entry_points'];
        }
        $seeds = [];
        $candidates = [];
        foreach ($entries as $position => $id) {
            if (!is_int($position) || !is_string($id) || trim($id) === '') {
                return ['error' => 'invalid_entry_points'];
            }
            $seeds[] = $id;
            $this->offer($candidates, $id, 'requested', 0, -$position);
        }
        $budget = is_int($args['budget'] ?? null) ? max(0, $args['budget']) : 8000;
        $limited = false;
        $this->index->rows('SAVEPOINT context_snapshot');
        try {
            foreach ($this->matches($task, $seeds, $limited) as $match) {
                $id = $match['id'];
                $test = $this->testPath($match['path']);
                $rank = $test ? 4 : ($entries ? 3 : 1);
                $this->offer($candidates, $id, $test ? 'test' : 'task', $rank, $match['score']);
                if (!$entries && count($seeds) < 3 && !$test) {
                    $seeds[] = $id;
                }
            }
            foreach (array_unique($seeds) as $id) {
                $this->expand($id, $candidates, $limited);
            }
            usort($candidates, static fn(array $a, array $b): int => self::compare($a, $b));
            return $this->assemble($candidates, $budget, $limited);
        } finally {
            $this->index->rows('RELEASE context_snapshot');
        }
    }

    /**
     * @param Candidate $a
     * @param Candidate $b
     */
    private static function compare(array $a, array $b): int
    {
        return $a['priority'] <=> $b['priority'] ?: $b['score'] <=> $a['score'] ?: strcmp($a['id'], $b['id']);
    }

    /** @param array<string,Candidate> $pool */
    private function offer(array &$pool, string $id, string $reason, int $priority, int $score): void
    {
        $key = strtolower($id);
        $candidate = compact('id', 'reason', 'priority', 'score');
        if (!isset($pool[$key]) || self::compare($candidate, $pool[$key]) < 0) {
            $pool[$key] = $candidate;
        }
    }

    /**
     * @param list<string> $entries
     * @return list<array{id:string,path:string,score:int}>
     */
    private function matches(string $task, array $entries, bool &$limited): array
    {
        preg_match_all('/[a-zA-Z_][a-zA-Z0-9_]{2,}/', $task, $matches);
        $stop = [
            'the', 'for', 'with', 'and', 'that', 'how', 'from', 'this', 'what', 'where', 'into',
            'explain', 'change', 'find', 'update', 'fix', 'add', 'code', 'class', 'function', 'method',
        ];
        $prefixes = [];
        foreach ($entries as $entry) {
            $segments = explode('\\', strtolower($entry));
            $last = array_pop($segments);
            if ($segments !== []) {
                $prefixes[] = implode('\\', $segments) . '\\';
            }
            array_push($stop, ...$segments, ...explode('::', $last));
        }
        $words = array_diff(array_unique(array_map('strtolower', $matches[0])), $stop);
        if (!$words) {
            return [];
        }
        $limited = count($words) > 10;
        $terms = [];
        $params = [];
        foreach (array_slice($words, 0, 10) as $word) {
            // Prefer a complete symbol or method name over matches in a namespace or a comment.
            $terms[] = "(CASE WHEN id=? OR substr(lower(id), -length(?))=? THEN 12
                WHEN instr(lower(id),?) THEN 5 WHEN instr(lower(signature),?) THEN 1 ELSE 0 END)";
            array_push($params, $word, '::' . $word, '::' . $word, $word, $word);
        }
        $score = implode(' + ', $terms);
        // Keep lexical expansion local to explicit seed namespaces. Graph edges can cross modules.
        $where = '';
        if ($prefixes) {
            $prefixes = array_unique($prefixes);
            $conditions = array_fill(0, count($prefixes), 'instr(lower(id),?)=1');
            $where = '(' . implode(' OR ', $conditions) . ') AND ';
            array_push($params, ...$prefixes);
        }
        $rows = $this->index->rows(
            "SELECT id,path,($score) AS score FROM symbols
            WHERE {$where}score>0 ORDER BY score DESC, length(id), id, path, line LIMIT 13",
            $params
        );
        $limited = $limited || count($rows) > 12;
        $matches = [];
        foreach (array_slice($rows, 0, 12) as $row) {
            if (is_string($row['id']) && is_string($row['path']) && is_int($row['score'])) {
                $matches[] = ['id' => $row['id'], 'path' => $row['path'], 'score' => $row['score']];
            }
        }
        return $matches;
    }

    private function testPath(string $path): bool
    {
        return str_ends_with($path, 'Test.php') || preg_match('~(?:^|/)tests/~i', $path) === 1;
    }

    /** @param array<string,Candidate> $pool */
    private function expand(string $id, array &$pool, bool &$limited): void
    {
        $graph = new Graph($this->index);
        $parts = explode('::', $id, 2);
        $classes = [$id => true];
        $walk = $graph->traverse(['symbol' => $id, 'direction' => 'out', 'depth' => 2, 'limit' => 48]);
        $limited = $limited || $walk['truncated'];
        foreach ($walk['edges'] as $edge) {
            if ($edge['confidence'] === 'unresolved') {
                continue;
            }
            $weight = $edge['confidence'] === 'exact' ? 2 : 1;
            $direct = $edge['depth'] === 1;
            if ($direct && count($classes) < 13) {
                $classes[$edge['target']] = true;
            }
            $this->offer($pool, $edge['target'], $direct ? 'dependency' : 'indirect', $direct ? 2 : 5, $weight);
        }
        foreach (array_unique([$id, $parts[0]]) as $seed) {
            $tests = $graph->traverse(['symbol' => $seed, 'direction' => 'in', 'depth' => 1, 'limit' => 48]);
            $limited = $limited || $tests['truncated'];
            foreach ($tests['edges'] as $edge) {
                if ($edge['confidence'] !== 'unresolved' && $this->testPath($edge['path'])) {
                    $this->offer($pool, $edge['source'], 'test', 4, $edge['confidence'] === 'exact' ? 2 : 1);
                }
            }
        }
        foreach (array_keys($classes) as $reference) {
            $this->implementations($reference, $pool, $limited);
        }
    }

    /** @param array<string,Candidate> $pool */
    private function implementations(string $id, array &$pool, bool &$limited): void
    {
        $parts = explode('::', $id, 2);
        $type = $parts[0];
        $member = $parts[1] ?? null;
        $rows = $this->index->rows(
            "SELECT source AS id FROM edges WHERE target=? AND type='implements' AND confidence='exact'
            UNION SELECT target AS id FROM edges WHERE source=? AND type='bind'
            AND confidence!='unresolved' ORDER BY id LIMIT 7",
            [$type, $type]
        );
        $limited = $limited || count($rows) > 6;
        foreach (array_slice($rows, 0, 6) as $row) {
            $implementation = (string) $row['id'];
            if ($member !== null && $this->index->search(['symbol' => $implementation . '::' . $member], true)) {
                $implementation .= '::' . $member;
            }
            $this->offer($pool, $implementation, 'implementation', 1, 0);
        }
    }

    /**
     * @param list<Candidate> $candidates
     * @return array<string,mixed>
     */
    private function assemble(array $candidates, int $budget, bool $limited): array
    {
        $items = $omitted = $whole = $members = [];
        $used = 0;
        $limited = $limited || count($candidates) > self::LIMIT;
        foreach (array_slice($candidates, 0, self::LIMIT) as $candidate) {
            $id = $candidate['id'];
            $requested = $candidate['priority'] === 0;
            $parts = explode('::', strtolower($id), 2);
            if (!$requested && isset($whole[$parts[0]])) {
                continue;
            }
            if (!isset($parts[1]) && isset($members[$parts[0]]) && $candidate['reason'] === 'task') {
                continue;
            }
            if (!$requested && !$this->index->search(['symbol' => $id], true)) {
                continue;
            }
            if ($budget <= $used) {
                $omitted[] = ['id' => $id, 'reason' => 'budget'];
                continue;
            }
            $part = $this->session->slice(['symbol' => $id, 'budget' => $budget - $used]);
            if (isset($part['error']) || isset($part['truncated'])) {
                $omitted[] = ['id' => $id, 'reason' => $part['error'] ?? 'budget'];
                continue;
            }
            $used += is_int($part['estimatedTokens'] ?? null) ? $part['estimatedTokens'] : 0;
            $items[] = $part + ['reason' => $candidate['reason']];
            if (isset($parts[1])) {
                $members[$parts[0]] = true;
            } elseif (in_array($part['kind'] ?? '', ['class','enum','trait','interface'], true)) {
                $whole[$parts[0]] = true;
            }
        }
        $result = ['items' => $items, 'estimatedTokens' => $used, 'truncated' => $limited || $omitted !== []];
        if ($limited) {
            $result['retrievalLimited'] = true;
        }
        if ($omitted) {
            $result['omitted'] = $omitted;
        }
        return $result;
    }
}

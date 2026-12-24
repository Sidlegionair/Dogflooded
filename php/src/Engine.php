<?php

declare(strict_types=1);

namespace Dog;

final class Engine
{
    private Index $index;
    private Session $session;

    public function __construct(
        private readonly Repository $repo,
        int $refreshMs = 2000,
        private readonly bool $metrics = true
    ) {
        $this->index = new Index($repo, $refreshMs);
        $this->session = new Session($this->index, $metrics);
    }

    /** @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public function call(string $name, array $args, bool $wire = false): array
    {
        $this->index->refresh($name === 'code_reset' && ($args['scope'] ?? null) === 'index');
        if ($name === 'code_reset') {
            $this->session = new Session($this->index, $this->metrics);
        }
        $this->index->rows('SAVEPOINT tool_snapshot');
        try {
            $result = $this->dispatch($name, $args);
            if ($wire && empty($args['verbose']) && in_array($name, ['code_slice', 'code_context'], true)) {
                return $this->session->compact($result);
            }
            return $result;
        } finally {
            $this->index->rows('RELEASE tool_snapshot');
        }
    }

    /** @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function dispatch(string $name, array $args): array
    {
        return match ($name) {
            'code_impact' => (new Impact($this->index))->impact($args),
            'code_tests' => (new Impact($this->index))->tests($args),
            'code_context' => (new Context($this->index, $this->session))->build($args),
            'code_graph' => (new Graph($this->index))->traverse($args),
            'code_status' => $this->index->status() + ['session' => $this->session->status()],
            'code_reset' => ['reset' => $args['scope']],
            'code_search' => ['symbols' => $this->index->search($args)],
            'code_orient' => $this->orient($args),
            'code_slice' => $this->session->slice($args),
            default => ['error' => 'unknown_tool']
        };
    }

    /** @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function orient(array $args): array
    {
        $path = is_string($args['path'] ?? null) ? $args['path'] : '';
        return [
            'architecture' => (new Boundaries($this->repo))->overview($this->index),
            'kinds' => $this->index->rows(
                'SELECT kind,count(*) n FROM symbols WHERE instr(path,?)=1 GROUP BY kind',
                [$path]
            ),
            'symbols' => $this->index->rows(
                "SELECT id,kind,path,line FROM symbols WHERE instr(path,?)=1
                AND kind IN ('class','interface','trait','enum','function','file')
                ORDER BY (path LIKE 'routes/%' OR id LIKE '%Controller' OR id LIKE '%ServiceProvider') DESC,id LIMIT ?",
                [$path,is_int($args['limit'] ?? null) ? $args['limit'] : 20]
            )
        ];
    }
}

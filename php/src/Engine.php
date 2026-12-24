<?php

declare(strict_types=1);

namespace Dog;

final class Engine
{
    private Index $index;

    public function __construct(private readonly Repository $repo, int $refreshMs = 2000)
    {
        $this->index = new Index($repo, $refreshMs);
    }

    /** @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public function call(string $name, array $args): array
    {
        $this->index->refresh($name === 'code_reset' && ($args['scope'] ?? null) === 'index');
        return match ($name) {
            'code_graph'=>(new Graph($this->index))->traverse($args),
            'code_status'=>$this->index->status(),
            'code_reset'=>['reset' => $args['scope']],
            'code_search'=>['symbols' => $this->index->search($args)],
            'code_orient'=>$this->orient($args),
            'code_slice'=>$this->slice($args),
            default=>['error' => 'unknown_tool']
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

    /** @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function slice(array $args): array
    {
        $result = $this->index->slice($args);
        $source = $result['source'] ?? null;
        if (is_string($source)) {
            $result['hash'] = hash('sha256', $source);
            $result['estimatedTokens'] = (int)ceil(strlen($source) / 3.7);
            if ($result['estimatedTokens'] > ($args['budget'] ?? 8000)) {
                unset($result['source']);
                $result['truncated'] = true;
                $result['omitted'] = [$result['id']];
            }
        }
        return $result;
    }
}

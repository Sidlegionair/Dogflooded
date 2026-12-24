<?php

declare(strict_types=1);

namespace Dog;

final class Session
{
    /** @var array<string,string> */
    private array $sent = [];
    private int $references = 0;
    private int $saved = 0;

    public function __construct(private readonly Index $index, private readonly bool $metrics)
    {
    }

    /** @return array<string,int> */
    public function status(): array
    {
        return $this->metrics ? [
            'remembered' => count($this->sent),
            'references' => $this->references,
            'estimatedSourceTokensAvoided' => $this->saved,
        ] : [];
    }

    /** @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public function slice(array $args): array
    {
        $remaining = is_int($args['budget'] ?? null) ? $args['budget'] : 8000;
        $result = $this->fragment($args, $remaining);
        if (($args['mode'] ?? '') !== 'dependencies' || isset($result['error'])) {
            return $result;
        }
        $ids = $args['dependencies'] ?? [];
        if (!$ids) {
            $graph = (new Graph($this->index))->traverse([
                'symbol' => $args['symbol'], 'depth' => 1, 'limit' => 24
            ]);
            $ids = [];
            foreach ($graph['edges'] as $edge) {
                if ($edge['confidence'] !== 'unresolved') {
                    $ids[] = $edge['target'];
                }
            }
            if ($graph['truncated']) {
                $result['graphTruncated'] = true;
            }
        }
        $parts = [];
        $seen = [];
        $omitted = [];
        foreach (is_array($ids) ? $ids : [] as $id) {
            if (!is_string($id) || isset($seen[$id]) || $id === $args['symbol']) {
                continue;
            }
            $seen[$id] = true;
            if (isset($result['truncated']) || $remaining < 1) {
                $omitted[] = $id;
                continue;
            }
            $dependency = $this->fragment(['symbol' => $id], $remaining);
            if (isset($dependency['source'])) {
                $parts[] = $dependency;
            } else {
                $omitted[] = $id;
            }
        }
        if ($omitted) {
            $result['truncated'] = true;
            $result['omitted'] = array_merge((array) ($result['omitted'] ?? []), $omitted);
        }
        $result['dependencies'] = $parts;
        return $result;
    }

    /** @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function fragment(array $args, int &$remaining): array
    {
        $result = $this->index->slice($args);
        $source = $result['source'] ?? null;
        if (!is_string($source)) {
            return $result;
        }
        $hash = hash('sha256', $source);
        $tokens = (int) ceil(strlen($source) / 3.7);
        $result['estimatedTokens'] = $tokens;
        $key = serialize([$result['path'], $result['id'], $result['mode']]);
        $retained = ($this->sent[$key] ?? null) === $hash || ($args['restore'] ?? false) === true;
        if ($retained && ($args['knownHash'] ?? null) === $hash && !($args['force'] ?? false)) {
            unset($result['source']);
            $this->remember($key, $hash);
            if ($this->metrics) {
                ++$this->references;
                $this->saved += $tokens;
            }
            return $result + ['reference' => true, 'hash' => $hash];
        }
        if ($tokens > $remaining) {
            unset($result['source']);
            return $result + ['truncated' => true, 'omitted' => [$result['id']]];
        }
        $remaining -= $tokens;
        $this->remember($key, $hash);
        return $result + ['hash' => $hash];
    }

    private function remember(string $key, string $hash): void
    {
        if (!isset($this->sent[$key]) && count($this->sent) >= 4096) {
            array_shift($this->sent);
        }
        $this->sent[$key] = $hash;
    }
}

<?php

declare(strict_types=1);

namespace Dog;

/** Derive call-site candidates without choosing which provider runs at runtime. */
final class ServiceDispatch
{
    private const LINKS = "(type IN ('bind','facade_accessor','config_class')
        OR (type='alias' AND evidence='container alias'))";

    /** @var array<string,true> */
    private array $keys = [];

    public function __construct(private readonly Index $index)
    {
        $index->rows('CREATE TEMP TABLE IF NOT EXISTS service_paths(path TEXT PRIMARY KEY)');
        $index->rows('DELETE FROM service_paths');
    }

    /** Capture old registrations before deletion and new registrations after insert. */
    public function mark(string $path): void
    {
        $this->index->rows('INSERT OR IGNORE INTO service_paths VALUES (?)', [$path]);
        $rows = $this->index->rows("SELECT source, type, evidence FROM edges
            WHERE path=? AND (" . self::LINKS . " OR type='contextual_bind')", [$path]);
        foreach ($rows as $row) {
            $key = $row['type'] === 'contextual_bind'
                ? substr((string) $row['evidence'], strlen('when/needs/give '))
                : (string) $row['source'];
            $this->keys[$key] = true;
        }
    }

    public function rebuild(): void
    {
        $this->index->rows('CREATE TEMP TABLE IF NOT EXISTS service_keys(id TEXT PRIMARY KEY COLLATE NOCASE)');
        $this->index->rows('DELETE FROM service_keys');
        foreach (array_keys($this->keys) as $key) {
            $this->index->rows('INSERT OR IGNORE INTO service_keys VALUES (?)', [$key]);
        }
        // UNION breaks alias cycles. Contextual targets can themselves be config keys.
        $this->index->rows("WITH RECURSIVE changed(id) AS (
            SELECT id FROM service_keys UNION
            SELECT CASE WHEN type='contextual_bind' THEN substr(evidence,17) ELSE source END
            FROM edges JOIN changed ON target=changed.id
            WHERE " . self::LINKS . " OR type='contextual_bind')
            INSERT OR IGNORE INTO service_paths
            SELECT path FROM edges WHERE type IN ('calls','service_call')
            AND substr(target,1,instr(target,'::')-1) COLLATE NOCASE IN (SELECT id FROM changed)");
        $this->index->rows("DELETE FROM edges WHERE type='resolved_call'
            AND path IN (SELECT path FROM service_paths)");
        $calls = $this->index->rows("SELECT DISTINCT source,target,path,line FROM edges
            WHERE path IN (SELECT path FROM service_paths) AND type IN ('service_call','calls')
            AND confidence!='unresolved' AND instr(target,'::')>1
            AND substr(target,1,instr(target,'::')-1) COLLATE NOCASE IN (
                SELECT source FROM edges WHERE " . self::LINKS . "
                UNION SELECT substr(evidence,17) FROM edges WHERE type='contextual_bind')");
        foreach ($calls as $call) {
            [$service, $method] = explode('::', (string) $call['target'], 2);
            $consumer = explode('::', (string) $call['source'], 2)[0];
            foreach ($this->targets($service, $consumer) as $target => $evidence) {
                $this->index->rows('INSERT INTO edges VALUES (?,?,?,?,?,?,?)', [
                    $call['source'], $target === '?' ? '?' : $target . '::' . $method,
                    'resolved_call', $target === '?' ? 'unresolved' : 'inferred',
                    $call['path'], $call['line'], Repository::redact($evidence)
                ]);
            }
        }
    }

    /** @return array<string,string> */
    private function targets(string $service, string $consumer): array
    {
        $pending = [[$service, $service]];
        $visited = $result = [];
        while ($pending && count($visited) < 64) {
            [$id, $trail] = array_shift($pending);
            $key = strtolower($id);
            if (isset($visited[$key])) {
                continue;
            }
            $visited[$key] = true;
            $edges = $this->index->rows("SELECT type,target,confidence,path,line FROM edges
                WHERE (source=? AND " . self::LINKS . ")
                OR (source=? AND type='contextual_bind' AND evidence=?)
                ORDER BY type,target,path,line LIMIT 65", [$id, $consumer, 'when/needs/give ' . $id]);
            if (!$edges && $id === $service) {
                // A contextual registration may belong to a different consumer.
                return [];
            }
            if (!$edges) {
                $result[str_contains($id, ':') ? '?' : $id] = $trail;
            }
            foreach ($edges as $row) {
                if (count($pending) + count($visited) >= 64) {
                    $result['?'] = 'service resolution limit';
                    break;
                }
                $target = (string) $row['target'];
                $next = mb_strcut($trail . ' > ' . $row['type'] . ' ' . $target, 0, 512);
                if ($row['confidence'] === 'unresolved') {
                    $result['?'] = $next;
                } else {
                    $pending[] = [$target, $next];
                }
            }
        }
        return $result ?: ['?' => 'cyclic or unknown service ' . $service];
    }
}

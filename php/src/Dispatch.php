<?php

declare(strict_types=1);

namespace Dog;

/** Recompute method candidates only for affected types and their dependents. */
final readonly class Dispatch
{
    private const LINKS = "type IN ('extends','implements','trait') AND confidence='exact'";

    public function __construct(private Index $index)
    {
        $index->rows('CREATE TEMP TABLE IF NOT EXISTS dirty(id TEXT PRIMARY KEY COLLATE NOCASE)');
        $index->rows('DELETE FROM dirty');
    }

    public function mark(string $path): void
    {
        $this->index->rows("INSERT OR IGNORE INTO dirty
            SELECT id FROM symbols WHERE path=? AND kind IN ('class','enum','trait','interface','anonymous')", [$path]);
    }

    public function rebuild(): void
    {
        $this->index->rows("WITH RECURSIVE affected(id) AS (
            SELECT id FROM dirty UNION SELECT source FROM edges JOIN affected ON target=affected.id
            WHERE " . self::LINKS . ")
            INSERT OR IGNORE INTO dirty SELECT id FROM affected");
        $this->index->rows("DELETE FROM edges WHERE type IN ('inherits_method','implements_method','specialized_return')
            AND path IN (SELECT path FROM symbols JOIN dirty USING(id))");
        // A provider file may declare sibling types. Recreate their derived edges too.
        $this->index->rows("INSERT OR IGNORE INTO dirty
            SELECT id FROM symbols WHERE kind IN ('class','enum','trait','interface','anonymous')
            AND path IN (SELECT path FROM symbols JOIN dirty USING(id))");
        $links = $this->index->rows("SELECT source, target, type, path, line FROM edges
            JOIN dirty ON id=source WHERE " . self::LINKS . " ORDER BY source, type, target");
        foreach ($links as $link) {
            $child = (string) $link['source'];
            $ancestor = (string) $link['target'];
            $contracts = $link['type'] === 'implements';
            $frontier = [$ancestor];
            $seen = [strtolower($child) => true];
            $resolved = [];
            while ($frontier && count($seen) < 128) {
                $parent = array_shift($frontier);
                if (isset($seen[strtolower($parent)])) {
                    continue;
                }
                $seen[strtolower($parent)] = true;
                $methods = $this->index->rows("SELECT id,signature FROM symbols INDEXED BY by_owner
                    WHERE kind IN ('method','alias')
                    AND substr(id,1,instr(id,'::')-1) COLLATE NOCASE=?", [$parent]);
                foreach ($methods as $method) {
                    $id = (string) $method['id'];
                    $suffix = substr($id, strlen($parent));
                    $key = strtolower($suffix);
                    if (isset($resolved[$key])) {
                        continue;
                    }
                    $resolved[$key] = true;
                    if (!$contracts && preg_match('/\bprivate\b/i', (string) $method['signature'])) {
                        continue;
                    }
                    $member = $child . $suffix;
                    if (
                        !$contracts && $this->index->rows(
                            "SELECT 1 FROM symbols WHERE id=? AND kind IN ('method','alias') LIMIT 1",
                            [$member]
                        )
                    ) {
                        continue;
                    }
                    $this->index->rows('INSERT INTO edges VALUES (?,?,?,?,?,?,?)', [
                        $contracts ? $id : $member, $contracts ? $member : $id,
                        $contracts ? 'implements_method' : 'inherits_method', 'inferred',
                        $link['path'], $link['line'], $link['type'] . ' ' . $ancestor
                    ]);
                }
                foreach (
                    $this->index->rows("SELECT target FROM edges WHERE source=? AND type IN ('extends','trait')
                    AND confidence='exact' ORDER BY type DESC,target LIMIT 128", [$parent]) as $next
                ) {
                    $frontier[] = (string) $next['target'];
                }
            }
        }
        $this->index->rows("INSERT INTO edges
            SELECT DISTINCT CASE WHEN bridge.type='implements_method' THEN bridge.target ELSE bridge.source END,
                arg.target,'specialized_return','inferred',arg.path,arg.line,arg.evidence
            FROM edges arg JOIN dirty ON dirty.id=arg.source
            JOIN edges template ON template.target=arg.evidence AND template.type='template_return'
            JOIN edges bridge ON bridge.path=arg.path AND (
                (bridge.type='inherits_method' AND bridge.target=template.source
                    AND substr(bridge.source,1,instr(bridge.source,'::')-1)=arg.source)
                OR (bridge.type='implements_method' AND bridge.source=template.source
                    AND substr(bridge.target,1,instr(bridge.target,'::')-1)=arg.source)
            ) WHERE arg.type='type_argument'");
    }
}

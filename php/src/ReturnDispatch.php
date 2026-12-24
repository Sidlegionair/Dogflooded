<?php

declare(strict_types=1);

namespace Dog;

/** Reconcile pending receiver calls against the current graph within the refresh transaction. */
final readonly class ReturnDispatch
{
    public function __construct(private Index $index)
    {
        $index->rows('CREATE TEMP TABLE IF NOT EXISTS changed_sources(path TEXT PRIMARY KEY)');
        $index->rows('DELETE FROM changed_sources');
    }

    public function mark(string $path): void
    {
        $this->index->rows('INSERT OR IGNORE INTO changed_sources VALUES (?)', [$path]);
    }

    public function rebuild(): void
    {
        // Dispatch has already expanded dirty to descendants, including deleted base classes.
        $this->index->rows('INSERT OR IGNORE INTO changed_sources
            SELECT path FROM flows WHERE owner IN (SELECT id FROM dirty)');
        $this->index->rows("DELETE FROM edges WHERE type='return_call'
            AND path IN (SELECT path FROM changed_sources)");
        $this->index->rows("INSERT INTO edges
            SELECT DISTINCT f.source, e.target || '::' || f.method, 'return_call', 'inferred',
                f.path, f.line, f.producer || ' via ' || e.type
            FROM flows f JOIN changed_sources c ON c.path=f.path
            JOIN edges e ON e.source=f.producer AND e.type IN ('returns','specialized_return')
            WHERE e.confidence!='unresolved' AND f.owner!=f.producer");
        $this->index->rows("INSERT INTO edges
            SELECT DISTINCT f.source, e.target || '::' || f.method, 'return_call', 'inferred',
                f.path, f.line, e.source || ' via collection_item'
            FROM flows f JOIN changed_sources c ON c.path=f.path
            JOIN edges e ON e.source=substr(f.producer,1,length(f.producer)-2) AND e.type='collection_item'
            WHERE substr(f.producer,-2)='[]'");
        $this->index->rows("WITH RECURSIVE ancestry(model,base) AS (
            SELECT owner, owner FROM flows JOIN changed_sources USING(path) WHERE owner=producer
            UNION SELECT model, target FROM ancestry JOIN edges ON source=base
                WHERE type='extends' AND confidence='exact'
        ) INSERT INTO edges
            SELECT DISTINCT f.source, f.owner || '::' || f.method, 'return_call', 'inferred',
                f.path, f.line, 'Eloquent single model via ' || f.owner
            FROM flows f JOIN changed_sources c ON c.path=f.path
            WHERE f.owner=f.producer AND f.owner IN (
                SELECT model FROM ancestry WHERE base='Illuminate\\Database\\Eloquent\\Model')");
    }
}

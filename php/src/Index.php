<?php

declare(strict_types=1);

namespace Dog;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/** @phpstan-type Hit array{id:string,kind:string,path:string,line:int,endLine:int,signature:string} */
final class Index
{
    private PDO $db;
    private Analyzer $parser;
    private int $last = 0;
    private int $changed = 0;

    public function __construct(private readonly Repository $repo, private readonly int $refreshMs)
    {
        $this->parser = new Analyzer(new LaravelResolver());
        $path = $repo->database();
        try {
            $this->open($path);
        } catch (PDOException $e) {
            if (!in_array($e->errorInfo[1] ?? null, [11,26], true)) {
                throw $e;
            }
            unset($this->db);
            $suffix = '.bad-' . bin2hex(random_bytes(6));
            foreach (['','-wal','-shm'] as $ext) {
                if (is_file($path . $ext) && !rename($path . $ext, $path . $ext . $suffix)) {
                    throw new RuntimeException('Cache quarantine failed');
                }
            }
            $this->open($repo->database());
        }
    }

    private function open(string $path): void
    {
        $this->db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_TIMEOUT => 5]);
        $this->db->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON');
        if ((int)$this->rows('PRAGMA user_version')[0]['user_version'] !== 4) {
            $this->db->exec('BEGIN IMMEDIATE;
                DROP TABLE IF EXISTS edges; DROP TABLE IF EXISTS symbols; DROP TABLE IF EXISTS files;
                CREATE TABLE files(path TEXT PRIMARY KEY, hash TEXT, errors INTEGER);
                CREATE TABLE symbols(id TEXT COLLATE NOCASE, kind TEXT, path TEXT REFERENCES files ON DELETE CASCADE,
                line INTEGER, endLine INTEGER, signature TEXT, startByte INTEGER, endByte INTEGER);
                CREATE INDEX by_name ON symbols(id);
                CREATE INDEX by_path ON symbols(path);
                CREATE INDEX by_kind ON symbols(kind,id);
                CREATE TABLE edges(source TEXT COLLATE NOCASE,target TEXT COLLATE NOCASE,type TEXT,
                confidence TEXT,path TEXT REFERENCES files ON DELETE CASCADE,line INTEGER,evidence TEXT);
                CREATE INDEX by_source ON edges(source,type);
                CREATE INDEX by_target ON edges(target,type);
                CREATE INDEX by_file ON edges(path);
                PRAGMA user_version=4; COMMIT');
        }
    }

    /** @param list<string|int> $params
     * @return list<array<string,string|int>>
     */
    public function rows(string $sql, array $params = []): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $record = [];
            foreach ($row as $name => $value) {
                if (!(is_int($value) || is_string($value))) {
                    throw new RuntimeException('Unexpected column');
                }
                $record[$name] = $value;
            }
            $rows[] = $record;
        }
        return $rows;
    }

    public function refresh(bool $rebuild = false): void
    {
        if (!$rebuild && $this->last && hrtime(true) - $this->last < $this->refreshMs * 1000000) {
            return;
        }
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            if ($rebuild) {
                $this->db->exec('DELETE FROM files');
            }
            $known = array_column($this->rows('SELECT path,hash FROM files'), 'hash', 'path');
            $changes = 0;
            foreach ($this->repo->files() as $path) {
                try {
                    $code = $this->repo->read($path);
                } catch (RuntimeException) {
                    continue;
                }
                $hash = hash('sha256', $code);
                $old = $known[$path] ?? null;
                unset($known[$path]);
                if ($old === $hash) {
                    continue;
                }
                ++$changes;
                $this->rows('DELETE FROM files WHERE path=?', [$path]);
                $parsed = $this->parser->parse($path, $code);
                $this->rows('INSERT INTO files VALUES (?,?,?)', [$path,$hash,count($parsed['errors'])]);
                foreach ($parsed['symbols'] as $s) {
                    $this->rows('INSERT INTO symbols VALUES (?,?,?,?,?,?,?,?)', [
                        $s['id'],$s['kind'],$path,$s['line'],$s['endLine'],
                        mb_strcut(Repository::redact($s['signature']), 0, 2048), $s['start'], $s['end']
                    ]);
                    foreach ($s['edges'] as $edge) {
                        $this->rows('INSERT INTO edges VALUES (?,?,?,?,?,?,?)', [
                            Repository::redact($edge['source'] ?? $s['id']), Repository::redact($edge['target']),
                            $edge['type'], $edge['confidence'], $path,
                            $edge['line'], Repository::redact($edge['evidence'])
                        ]);
                    }
                }
            }
            foreach (array_keys($known) as $path) {
                $this->rows('DELETE FROM files WHERE path=?', [$path]);
            }
            $this->db->exec('COMMIT');
            $this->changed = $changes + count($known);
            $this->last = hrtime(true);
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** @return array<string,int|string> */
    public function status(): array
    {
        return $this->rows('SELECT count(*) files,coalesce(sum(errors),0) diagnostics,
          (SELECT count(*) FROM edges) edges,(SELECT count(*) FROM symbols) symbols FROM files')[0] + [
            'lastChanged' => $this->changed,'refreshMs' => $this->refreshMs];
    }

    /** @param array<string,mixed> $args
     * @return list<Hit>
     */
    public function search(array $args, bool $exact = false): array
    {
        $sql = 'SELECT id,kind,path,line,endLine,signature FROM symbols WHERE 1';
        $params = [];
        foreach (['kind','path','signature','namespace','query','symbol'] as $key) {
            $value = $args[$key] ?? '';
            if (!is_string($value) || $value === '') {
                continue;
            }
            $column = match ($key) {
                'namespace','query','symbol'=>'id',
                default=>$key
            };
            if ($key === 'kind' || $key === 'symbol' || ($exact && $key === 'path')) {
                $sql .= " AND $column=?";
                $params[] = $value;
            } elseif ($key === 'namespace' || $key === 'path') {
                $sql .= " AND instr($column,?)=1";
                $params[] = $key === 'namespace' ? rtrim($value, '\\') . '\\' : $value;
            } else {
                $sql .= " AND instr(lower($column),lower(?))>0";
                $params[] = $value;
            }
        }
        $params[] = is_string($args['query'] ?? null) ? $args['query'] : '';
        $params[] = $exact ? 10 : min(100, max(1, is_int($args['limit'] ?? null) ? $args['limit'] : 20));
        /** @var list<Hit> $hits */
        $hits = $this->rows($sql . ' ORDER BY id=? DESC, id,path,line LIMIT ?', $params);
        return $hits;
    }

    /** @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    public function slice(array $args): array
    {
        $hits = $this->search($args, true);
        if (count($hits) !== 1) {
            return ['error' => $hits ? 'ambiguous' : 'not_found','matches' => $hits];
        }
        $hit = $hits[0];
        $path = $hit['path'];
        $code = $this->repo->read($path);
        $expected = ($this->rows('SELECT hash FROM files WHERE path=?', [$path])[0]['hash'] ?? null);
        if (hash('sha256', $code) !== $expected) {
            $this->last = 0;
            return ['error' => 'source_changed_retry'];
        }
        $mode = $args['mode'] ?? 'implementation';
        unset($hit['signature']);
        if (in_array($mode, ['implementation', 'compact', 'dependencies'], true)) {
            $span = $this->rows(
                'SELECT startByte, endByte FROM symbols WHERE id=? AND path=? AND line=?',
                [$hit['id'], $path, $hit['line']]
            )[0];
            $start = (int) $span['startByte'];
            $end = (int) $span['endByte'];
            if ($start < 0 || $end < $start || $end >= strlen($code)) {
                return ['error' => 'invalid_span'];
            }
            $body = substr($code, $start, $end - $start + 1);
            $text = $mode === 'compact' ? self::compact($body) : $body;
            return $hit + ['mode' => $mode, 'source' => Repository::redact($text)];
        }
        foreach ($this->parser->parse($path, $code)['symbols'] as $s) {
            if ($s['id'] !== $hit['id'] || $s['line'] !== $hit['line'] || $s['kind'] !== $hit['kind']) {
                continue;
            }
            $body = substr($code, $s['start'], $s['end'] - $s['start'] + 1);
            $text = match ($mode) {
                'signature'=>$s['signature'],
                'skeleton'=>$s['skeleton'],
                'imports'=>trim($s['imports'] . "\n" . $body),
                default=>$body
            };
            return $hit + ['mode' => $mode,'source' => Repository::redact($text)];
        }
        return ['error' => 'invalid_span'];
    }

    private static function compact(string $body): string
    {
        // Only shrink indentation tokens. Keep literal strings, comments and line boundaries intact.
        $output = '';
        foreach (\PhpToken::tokenize('<?php ' . $body) as $token) {
            if ($token->pos === 0) {
                continue;
            }
            $output .= $token->id === T_WHITESPACE
                ? (strpbrk($token->text, "\r\n") === false ? ' ' : "\n")
                : $token->text;
        }
        return $output;
    }
}

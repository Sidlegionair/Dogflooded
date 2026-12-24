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
    /** @var resource */
    private $lease;
    private PDO $db;
    private Analyzer $parser;
    private int $last = 0;
    private int $changed = 0;
    private int $verified = 0;
    private int $hashed = 0;
    private int $wall = 0;
    /** @var array<string,string> */
    private array $stamps = [];

    public function __construct(private readonly Repository $repo, private readonly int $refreshMs)
    {
        $this->parser = new Analyzer(new LaravelResolver());
        $path = $repo->database();
        $lease = fopen(dirname($path), 'r');
        if (!$lease || !flock($lease, LOCK_SH | LOCK_NB)) {
            throw new RuntimeException('Cache recovery in progress');
        }
        $this->lease = $lease;
        try {
            $this->open($path);
        } catch (PDOException $e) {
            if (!in_array($e->errorInfo[1] ?? null, [11,26], true)) {
                throw $e;
            }
            unset($this->db);
            if (!flock($this->lease, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Close other readers before recovering the cache');
            }
            $suffix = '.bad-' . bin2hex(random_bytes(6));
            foreach (['','-wal','-shm'] as $ext) {
                if (is_file($path . $ext) && !rename($path . $ext, $path . $ext . $suffix)) {
                    throw new RuntimeException('Cache quarantine failed');
                }
            }
            $this->open($repo->database());
            flock($this->lease, LOCK_SH);
        }
    }

    private function open(string $path): void
    {
        $this->db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_TIMEOUT => 5]);
        $this->db->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON');
        $version = (int) $this->rows('PRAGMA user_version')[0]['user_version'];
        if ($version > 10) {
            throw new RuntimeException('Cache requires a newer release');
        }
        if ($version < 10) {
            $this->db->exec('BEGIN IMMEDIATE;
                DROP TABLE IF EXISTS flows; DROP TABLE IF EXISTS terms; DROP TABLE IF EXISTS edges;
                DROP TABLE IF EXISTS symbols;
                DROP TABLE IF EXISTS files;
                CREATE TABLE files(path TEXT PRIMARY KEY, hash TEXT, errors INTEGER);
                CREATE TABLE flows(source TEXT, owner TEXT COLLATE NOCASE, producer TEXT COLLATE NOCASE,
                    method TEXT, path TEXT REFERENCES files ON DELETE CASCADE, line INTEGER);
                CREATE INDEX flow_owner ON flows(owner);
                CREATE INDEX flow_path ON flows(path);
                CREATE TABLE symbols(sid INTEGER PRIMARY KEY, id TEXT COLLATE NOCASE, kind TEXT, path TEXT
                REFERENCES files ON DELETE CASCADE, line INTEGER, endLine INTEGER, signature TEXT,
                startByte INTEGER, endByte INTEGER);
                CREATE TABLE terms(sid INTEGER REFERENCES symbols ON DELETE CASCADE,
                term TEXT, weight INTEGER, PRIMARY KEY(sid,term)) WITHOUT ROWID;
                CREATE INDEX by_term ON terms(term,sid,weight);
                CREATE INDEX by_name ON symbols(id);
                CREATE INDEX by_path ON symbols(path);
                CREATE INDEX by_kind ON symbols(kind,id);
                CREATE INDEX by_owner ON symbols(substr(id,1,instr(id,\'::\')-1) COLLATE NOCASE);
                CREATE TABLE edges(source TEXT COLLATE NOCASE,target TEXT COLLATE NOCASE,type TEXT,
                confidence TEXT,path TEXT REFERENCES files ON DELETE CASCADE,line INTEGER,evidence TEXT);
                CREATE INDEX by_source ON edges(source,type);
                CREATE INDEX by_receiver ON edges(substr(target,1,instr(target,\'::\')-1) COLLATE NOCASE)
                    WHERE type IN (\'calls\',\'service_call\');
                CREATE INDEX by_edge_type ON edges(type,source);
                CREATE INDEX by_target ON edges(target,type);
                CREATE INDEX by_file ON edges(path);
                PRAGMA user_version=10; COMMIT');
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
        $now = time();
        $full = $rebuild || $this->refreshMs === 0 || !$this->verified || $now < $this->wall
            || hrtime(true) - $this->verified >= 60_000_000_000;
        $stamps = [];
        $hashed = 0;
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            if ($rebuild) {
                $this->db->exec('DELETE FROM files');
            }
            $known = array_column($this->rows('SELECT path,hash FROM files'), 'hash', 'path');
            $changes = 0;
            $returns = new ReturnDispatch($this);
            $dispatch = new Dispatch($this);
            $services = new ServiceDispatch($this);
            foreach ($this->repo->inventory() as $path => $stamp) {
                $old = $known[$path] ?? null;
                if (!$full && $old !== null && $stamp !== '' && ($this->stamps[$path] ?? null) === $stamp . $old) {
                    $stamps[$path] = $stamp . $old;
                    unset($known[$path]);
                    continue;
                }
                try {
                    $code = $this->repo->read($path);
                } catch (RuntimeException) {
                    continue;
                }
                $hash = hash('sha256', $code);
                ++$hashed;
                if ($stamp !== '') {
                    $stamps[$path] = $stamp . $hash;
                }
                unset($known[$path]);
                if ($old === $hash) {
                    continue;
                }
                ++$changes;
                $dispatch->mark((string) $path);
                $services->mark((string) $path);
                $returns->mark((string) $path);
                $this->rows('DELETE FROM files WHERE path=?', [$path]);
                $parsed = $this->parser->parse($path, $code);
                $this->rows('INSERT INTO files VALUES (?,?,?)', [$path,$hash,count($parsed['errors'])]);
                $jobs = [];
                foreach ($parsed['symbols'] as $s) {
                    if ($s['kind'] === 'class') {
                        foreach ($s['edges'] as $edge) {
                            if (
                                $edge['type'] === 'implements'
                                && $edge['target'] === 'Illuminate\Contracts\Queue\ShouldQueue'
                            ) {
                                $jobs[$s['id'] . '::handle'] = true;
                            }
                        }
                    }
                    $signature = mb_strcut(Repository::redact($s['signature']), 0, 2048);
                    $this->rows('INSERT INTO symbols VALUES (NULL,?,?,?,?,?,?,?,?)', [
                        $s['id'],$s['kind'],$path,$s['line'],$s['endLine'],
                        $signature, $s['start'], $s['end']
                    ]);
                    $sid = (int) $this->db->lastInsertId();
                    $terms = TaskTerms::weights($s['id'], $s['kind'], $signature, $path, $s['edges']);
                    $terms = array_slice(($s['rules'] ?? []) + $terms, 0, 64, true);
                    if (isset($jobs[$s['id']])) {
                        $terms['job'] = 10;
                        $terms['queue'] = 5;
                    }
                    if ($terms) {
                        $values = implode(',', array_fill(0, count($terms), '(?,?,?)'));
                        $params = [];
                        foreach ($terms as $word => $weight) {
                            array_push($params, $sid, $word, $weight);
                        }
                        $this->rows("INSERT INTO terms VALUES $values", $params);
                    }
                    foreach ($s['flows'] ?? [] as [$producer, $method, $line]) {
                        $producer = Repository::redact($producer);
                        $this->rows('INSERT INTO flows VALUES (?,?,?,?,?,?)', [
                            Repository::redact($s['id']), explode('::', $producer, 2)[0],
                            $producer, Repository::redact($method), $path, $line
                        ]);
                    }
                    foreach ($s['edges'] as $edge) {
                        $this->rows('INSERT INTO edges VALUES (?,?,?,?,?,?,?)', [
                            Repository::redact($edge['source'] ?? $s['id']), Repository::redact($edge['target']),
                            $edge['type'], $edge['confidence'], $path,
                            $edge['line'], Repository::redact($edge['evidence'])
                        ]);
                    }
                }
                $dispatch->mark((string) $path);
                $services->mark((string) $path);
                $returns->mark((string) $path);
            }
            foreach (array_keys($known) as $path) {
                $dispatch->mark((string) $path);
                $services->mark((string) $path);
                $returns->mark((string) $path);
                $this->rows('DELETE FROM files WHERE path=?', [$path]);
            }
            if ($changes || $known) {
                $dispatch->rebuild();
                $services->rebuild();
                $returns->rebuild();
            }
            $this->db->exec('COMMIT');
            $this->stamps = $stamps;
            $this->hashed = $hashed;
            $this->wall = $now;
            if ($full) {
                $this->verified = hrtime(true);
            }
            $this->changed = $changes + count($known);
            $this->last = hrtime(true);
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** @return array<string,mixed> */
    public function status(): array
    {
        $health = $this->rows('SELECT count(*) files,coalesce(sum(errors),0) diagnostics,
          (SELECT count(*) FROM edges) edges,(SELECT count(*) FROM symbols) symbols FROM files')[0] + [
            'lastHashed' => $this->hashed, 'lastChanged' => $this->changed,'refreshMs' => $this->refreshMs];
        if ($health['diagnostics']) {
            $health['affectedFiles'] = $this->rows(
                'SELECT path,errors FROM files WHERE errors>0 ORDER BY path LIMIT 20'
            );
        }
        return $health;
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
            if ($key === 'symbol') {
                $sql .= " AND id=? AND (kind NOT IN ('property','constant','case') OR id COLLATE BINARY=?)";
                array_push($params, $value, $value);
            } elseif ($key === 'kind' || ($exact && $key === 'path')) {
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
            $this->last = $this->verified = 0;
            return ['error' => 'source_changed_retry'];
        }
        $mode = $args['mode'] ?? 'implementation';
        unset($hit['signature']);
        if (in_array($mode, ['implementation', 'compact', 'dependencies'], true)) {
            $span = $this->rows(
                'SELECT startByte, endByte FROM symbols WHERE id=? COLLATE BINARY AND path=? AND line=?',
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

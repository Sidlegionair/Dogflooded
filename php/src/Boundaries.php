<?php

declare(strict_types=1);

namespace Dog;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reports inert Composer mappings and a bounded sample of possible Deptrac violations.
 * Only direct layer allowlists and literal directory/.* collectors are interpreted.
 * Paths and regex-like strings from the manifests are data, never read targets.
 *
 * @phpstan-type Layers array<string,list<string>>
 */
final readonly class Boundaries
{
    public function __construct(private Repository $repo)
    {
    }

    /** @return array<string,mixed> */
    public function overview(Index $index): array
    {
        $summary = $this->mappings();
        foreach (['deptrac.yaml', 'deptrac.yml'] as $name) {
            try {
                $yaml = $this->repo->read($name);
            } catch (RuntimeException) {
                continue;
            }
            try {
                $summary['deptrac'] = $this->evaluate($index, $yaml);
            } catch (ParseException | InvalidArgumentException) {
                $summary['deptrac'] = ['status' => 'unsupported_or_invalid'];
            }
            break;
        }
        return $summary;
    }

    /** @return array<string,mixed> */
    private function mappings(): array
    {
        $result = ['psr4' => []];
        $count = 0;
        foreach ($this->repo->files(true) as $manifest) {
            if (++$count > 64) {
                $result['psr4Truncated'] = true;
                break;
            }
            try {
                $json = $this->repo->read($manifest);
                if (strlen($json) > 524288) {
                    $result['psr4Truncated'] = true;
                    continue;
                }
                $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
            } catch (RuntimeException | JsonException) {
                continue;
            }
            foreach (['autoload', 'autoload-dev'] as $section) {
                if (!is_array($data) || !is_array($data[$section] ?? null)) {
                    continue;
                }
                $prefixes = $data[$section]['psr-4'] ?? [];
                if (!is_array($prefixes)) {
                    continue;
                }
                foreach ($prefixes as $namespace => $dirs) {
                    if (
                        !is_string($namespace) || strlen($namespace) > 200
                        || !preg_match('~^(?:[a-zA-Z_][a-zA-Z_0-9]*\\\\)*$~D', $namespace)
                    ) {
                        continue;
                    }
                    foreach (is_array($dirs) ? $dirs : [$dirs] as $dir) {
                        if (!is_string($dir) || str_starts_with($dir, '/')) {
                            continue;
                        }
                        $dir = str_starts_with($dir, './') ? substr($dir, 2) : $dir;
                        $path = substr($manifest, 0, -strlen('composer.json')) . rtrim($dir, '/');
                        if ($path !== '' && !self::literal(rtrim($path, '/'))) {
                            continue;
                        }
                        if (count($result['psr4']) >= 32) {
                            $result['psr4Truncated'] = true;
                            return $result;
                        }
                        $result['psr4'][] = [
                            'namespace' => Repository::redact($namespace),
                            'path' => ($path === '' ? './' : Repository::redact(rtrim($path, '/') . '/')),
                            'dev' => $section === 'autoload-dev',
                        ];
                    }
                }
            }
        }
        return $result;
    }

    private static function literal(mixed $path): bool
    {
        return is_string($path) && strlen($path) <= 256
            && preg_match('~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$~D', $path) === 1;
    }

    /** @return array<string,mixed> */
    private function evaluate(Index $index, string $yaml): array
    {
        if (strlen($yaml) > 65536 || str_contains($yaml, '!')) {
            throw new InvalidArgumentException();
        }
        $flags = Yaml::PARSE_EXCEPTION_ON_ALIAS | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE;
        $doc = Yaml::parse($yaml, $flags, 12, 0);
        $config = is_array($doc) ? ($doc['deptrac'] ?? null) : null;
        if (
            !is_array($doc) || count($doc) !== 1 || !is_array($config)
            || array_diff(array_keys($config), ['layers', 'ruleset', 'paths'])
            || !is_array($config['layers'] ?? null) || !is_array($config['ruleset'] ?? null)
            || !array_is_list($config['layers']) || !$config['layers'] || count($config['layers']) > 64
            || (array_key_exists('paths', $config) && (
                !is_array($config['paths']) || !array_is_list($config['paths']) || !$config['paths']
            ))
        ) {
            throw new InvalidArgumentException();
        }
        $paths = [];
        foreach ($config['paths'] ?? [] as $path) {
            if (!self::literal($path) || !is_string($path)) {
                throw new InvalidArgumentException();
            }
            $paths[] = $path . '/';
        }
        if (count($paths) > 64) {
            throw new InvalidArgumentException();
        }
        $layers = [];
        foreach ($config['layers'] as $layer) {
            if (!is_array($layer)) {
                throw new InvalidArgumentException();
            }
            $name = $layer['name'] ?? null;
            $collectors = $layer['collectors'] ?? null;
            if (
                count($layer) !== 2 || !is_string($name)
                || !preg_match('~^[A-Za-z_][A-Za-z0-9_-]{0,63}$~D', $name)
                || isset($layers[$name]) || !is_array($collectors) || !array_is_list($collectors)
                || !$collectors || count($collectors) > 8
            ) {
                throw new InvalidArgumentException();
            }
            foreach ($collectors as $collector) {
                $value = is_array($collector) ? ($collector['value'] ?? null) : null;
                if (
                    !is_array($collector) || count($collector) !== 2 || ($collector['type'] ?? '') !== 'directory'
                    || !is_string($value) || !str_ends_with($value, '/.*')
                ) {
                    throw new InvalidArgumentException();
                }
                $dir = substr($value, str_starts_with($value, '^') ? 1 : 0, -3);
                if (!self::literal($dir)) {
                    throw new InvalidArgumentException();
                }
                $layers[$name][] = $dir . '/';
            }
        }
        $rules = [];
        foreach ($config['ruleset'] as $source => $allowed) {
            if (!is_string($source) || !isset($layers[$source]) || !is_array($allowed) || !array_is_list($allowed)) {
                throw new InvalidArgumentException();
            }
            $rules[$source] = [];
            foreach ($allowed as $target) {
                if (!is_string($target) || !isset($layers[$target])) {
                    throw new InvalidArgumentException();
                }
                $rules[$source][] = $target;
            }
        }
        return $this->candidates($index, $layers, $paths, $rules);
    }

    /**
     * @param Layers $layers
     * @param list<string> $paths
     * @param Layers $rules
     * @return array<string,mixed>
     */
    private function candidates(Index $index, array $layers, array $paths, array $rules): array
    {
        $output = [
            'status' => 'subset',
            'layers' => array_map(Repository::redact(...), array_keys($layers)),
            'candidates' => [],
            'truncated' => false,
        ];
        $rows = $index->rows(
            "SELECT e.source,e.target,e.path,e.line,e.type,e.confidence,
             coalesce((SELECT s.path FROM symbols s WHERE s.id=e.target
                AND NOT EXISTS (SELECT 1 FROM symbols x WHERE x.id=s.id AND x.rowid<>s.rowid)
                LIMIT 1),'') targetPath
             FROM edges e ORDER BY e.rowid LIMIT 1001"
        );
        foreach ($rows as $offset => $row) {
            if ($offset === 1000) {
                $output['truncated'] = true;
                break;
            }
            if ($row['targetPath'] === '' || $row['confidence'] === 'unresolved') {
                continue;
            }
            $from = self::layer((string) $row['path'], $layers, $paths);
            $to = self::layer((string) $row['targetPath'], $layers, $paths);
            if (
                $from === null || $to === null || $from === $to
                || !isset($rules[$from]) || in_array($to, $rules[$from], true)
            ) {
                continue;
            }
            if (count($output['candidates']) === 10) {
                $output['truncated'] = true;
                break;
            }
            $row['from'] = Repository::redact($from);
            $row['to'] = Repository::redact($to);
            $output['candidates'][] = $row;
        }
        return $output;
    }

    /**
     * @param Layers $layers
     * @param list<string> $paths
     */
    private static function layer(string $file, array $layers, array $paths): ?string
    {
        if ($paths && !array_filter($paths, static fn(string $path): bool => str_starts_with($file, $path))) {
            return null;
        }
        $match = null;
        foreach ($layers as $name => $dirs) {
            foreach ($dirs as $dir) {
                if (str_starts_with($file, $dir)) {
                    if ($match !== null) {
                        return null;
                    }
                    $match = $name;
                    break;
                }
            }
        }
        return $match;
    }
}

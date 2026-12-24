<?php

declare(strict_types=1);

namespace Dog;

use InvalidArgumentException;
use RuntimeException;

/**
 * POSIX source boundary. Only the operator supplies the root and exclusions.
 * No MCP argument can override the root or opt out of the default exclusions.
 */
final class Repository
{
    private const LIMIT = 8 * 1024 * 1024;
    private const FORBIDDEN = [
        'vendor', 'node_modules', 'storage', 'logs', 'sessions', 'dumps', 'backups',
        'bootstrap/cache', 'auth.json', 'credentials', 'secrets', 'private-keys',
    ];
    private readonly string $root;

    /** @param list<string> $excludes Relative or basename shell globs, * may span directories. */
    public function __construct(string $root, private readonly array $excludes = [])
    {
        if (!str_starts_with($root, '/') || str_contains($root, "\0")) {
            throw new InvalidArgumentException('An absolute repository directory is required');
        }
        $canonical = realpath($root);
        if ($canonical === false || $canonical === '/' || !is_dir($canonical) || !is_readable($canonical)) {
            throw new InvalidArgumentException('Invalid repository directory');
        }
        $this->root = $canonical;
        foreach ($excludes as $pattern) {
            if ($pattern === '' || strlen($pattern) > 1024 || str_contains($pattern, "\0")) {
                throw new InvalidArgumentException('Invalid exclusion glob');
            }
        }
    }

    private function allowed(string $relative, string $part): bool
    {
        if (
            $part === '' || $part[0] === '.' || preg_match('/[\x00-\x1f\x7f:\\\\]/', $part)
            || !preg_match('//u', $part) || strlen($relative) > 4096
            || in_array(strtolower($part), self::FORBIDDEN, true)
            || in_array(strtolower($relative), self::FORBIDDEN, true)
            || preg_match(
                '/(?:^|[-_.])(?:credentials?|secrets?|tokens?|passwords?|private[-_]?key|id_rsa|id_ed25519'
                . '|env|pem|p12|pfx|key|log|sql|dump)(?:[-_.]|$)/i',
                $part
            )
        ) {
            return false;
        }
        foreach ($this->excludes as $glob) {
            if (fnmatch($glob, $relative) || fnmatch($glob, $part)) {
                return false;
            }
        }
        return true;
    }

    /** @return iterable<string> */
    public function files(bool $manifests = false): iterable
    {
        foreach ($this->inventory($manifests) as $path => $stamp) {
            yield $path;
        }
    }

    /** @return iterable<string,string> */
    public function inventory(bool $manifests = false): iterable
    {
        $started = time();
        $pending = [''];
        while (($prefix = array_pop($pending)) !== null) {
            $directory = $this->root . ($prefix === '' ? '' : '/' . rtrim($prefix, '/'));
            clearstatcache(true);
            if (realpath($directory) !== $directory || ($entries = @scandir($directory)) === false) {
                throw new RuntimeException('Cannot enumerate repository directory');
            }
            foreach ($entries as $part) {
                $relative = $prefix . $part;
                if (!$this->allowed($relative, $part)) {
                    continue;
                }
                $path = $directory . '/' . $part;
                $stat = @lstat($path);
                if ($stat === false) {
                    continue;
                }
                $type = $stat['mode'] & 0170000;
                if ($type === 0040000) {
                    $pending[] = $relative . '/';
                } elseif (
                    $type === 0100000 && $stat['nlink'] === 1 && $stat['size'] <= self::LIMIT
                    && ($manifests ? $part === 'composer.json' : str_ends_with(strtolower($part), '.php'))
                    && is_readable($path)
                ) {
                    // A second-resolution ctime cannot disambiguate writes in the scan's own second.
                    yield $relative => $stat['ctime'] >= $started ? '' : implode(':', [
                        $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime'], $stat['mode']
                    ]);
                }
            }
        }
    }

    public function read(string $path): string
    {
        if (
            strlen($path) > 4096
            || (!str_ends_with(strtolower($path), '.php') && basename($path) !== 'composer.json'
                && !in_array($path, ['deptrac.yaml','deptrac.yml'], true))
        ) {
            throw new RuntimeException('Unsupported source path');
        }
        $relative = '';
        foreach (explode('/', $path) as $part) {
            $relative .= ($relative === '' ? '' : '/') . $part;
            if (!$this->allowed($relative, $part)) {
                throw new RuntimeException('Excluded source path');
            }
        }
        $absolute = $this->root . '/' . $path;
        clearstatcache(true);
        if (
            realpath($absolute) !== $absolute || ($before = @lstat($absolute)) === false
            || ($before['mode'] & 0170000) !== 0100000 || $before['nlink'] !== 1 || $before['size'] > self::LIMIT
        ) {
            throw new RuntimeException('Unsafe or unavailable source file');
        }

        $handle = @fopen($absolute, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Source file unavailable');
        }
        try {
            // Verify the actual open descriptor before consuming any bytes.
            clearstatcache(true);
            $stat = fstat($handle);
            if (
                $stat === false || $stat['ino'] !== $before['ino'] || $stat['dev'] !== $before['dev']
                || $stat['nlink'] !== 1 || realpath($absolute) !== $absolute
            ) {
                throw new RuntimeException('Source path changed');
            }
            $data = stream_get_contents($handle, self::LIMIT + 1);
            $after = fstat($handle);
            self::verifyPath($absolute, $stat['dev'], $stat['ino'], $stat['ctime']);
            if (
                $data === false || strlen($data) > self::LIMIT || strlen($data) !== $stat['size']
                || $after === false || $after['mtime'] !== $stat['mtime'] || $after['size'] !== $stat['size']
            ) {
                throw new RuntimeException('Source file changed or oversized');
            }
            return $data;
        } finally {
            fclose($handle);
        }
    }

    private static function verifyPath(string $absolute, int $device, int $inode, int $ctime): void
    {
        clearstatcache(true);
        $current = @lstat($absolute);
        if (
            $current === false || $current['ino'] !== $inode || $current['dev'] !== $device
            || $current['nlink'] !== 1 || realpath($absolute) !== $absolute || $current['ctime'] !== $ctime
        ) {
            throw new RuntimeException('Source path changed while reading');
        }
    }

    /** Only this method may create files, exclusively in a private external cache. */
    public function database(): string
    {
        $base = getenv('XDG_CACHE_HOME') ?: ((getenv('HOME') ?: '') . '/.cache');
        if (!str_starts_with($base, '/') || $base === '/.cache') {
            throw new RuntimeException('Configure an absolute XDG_CACHE_HOME');
        }
        $key = hash('sha256', serialize([$this->root, $this->excludes]));
        $dir = '';
        $parts = explode('/', trim($base, '/'));
        $private = count($parts);
        $parts[] = 'dogflooded-php';
        $parts[] = $key;
        foreach ($parts as $index => $part) {
            $dir .= '/' . $part;
            if ($part === '' || $part === '.' || $part === '..' || $dir === $this->root) {
                throw new RuntimeException('Unsafe cache location');
            }
            clearstatcache(true);
            if (!file_exists($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
                throw new RuntimeException('Cannot create private cache directory');
            }
            $stat = @lstat($dir);
            if (
                $stat === false || ($stat['mode'] & 0170000) !== 0040000 || realpath($dir) !== $dir
                || !in_array($stat['uid'], [0, fileowner('/'), posix_geteuid()], true)
                || (($stat['mode'] & 0022) !== 0 && ($stat['mode'] & 01000) === 0)
                || ($index >= $private && (($stat['mode'] & 0077) !== 0 || $stat['uid'] !== posix_geteuid()))
            ) {
                throw new RuntimeException('Unsafe cache directory or permissions');
            }
        }
        $db = $dir . '/index.sqlite';
        // Never follow a pre-existing SQLite database or journal link.
        foreach (['', '-shm', '-wal', '-journal'] as $suffix) {
            $file = $db . $suffix;
            if ($suffix === '' && !file_exists($file)) {
                $mask = umask(0077);
                try {
                    $handle = @fopen($file, 'xb');
                    if ($handle !== false) {
                        fclose($handle);
                    }
                } finally {
                    umask($mask);
                }
            }
            clearstatcache(true);
            $stat = @lstat($file);
            if ($stat === false && $suffix !== '') {
                continue;
            }
            if (
                $stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1
                || $stat['uid'] !== posix_geteuid() || ($stat['mode'] & 0077) !== 0
            ) {
                throw new RuntimeException('Unsafe cache file');
            }
        }
        return $db;
    }

    public static function redact(string $text): string
    {
        $patterns = [
            '~-----BEGIN [^-\r\n]*PRIVATE KEY-----.*?(?:-----END [^-\r\n]*PRIVATE KEY-----|\\z)~s',
            '~\\b(?:AKIA|ASIA)[A-Z0-9]{16}\\b|\\b(?:gh[pousr]_|github_pat_|sk-)[A-Za-z0-9_-]{16,}~',
            '~\\bBearer\\s+[A-Za-z0-9._+/=-]+~i',
            '~[a-z][a-z0-9+.-]*://[^/\\s:@]+:[^@\\s]+@~i',
            <<<'REGEX'
~(?:password|passwd|secret|token|api[_-]?key|private[_-]?key|authorization)
['"]?\s*(?:=>|=|:)\s*\K(?:"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|[^\s,;\]]+)~ix
REGEX,
        ];
        return preg_replace($patterns, '[REDACTED]', $text) ?? '[REDACTED]';
    }
}

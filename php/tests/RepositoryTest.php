<?php

declare(strict_types=1);

namespace Dog;

use FilesystemIterator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class RepositoryTest extends TestCase
{
    private string $base;
    private string $root;
    private string|false $cache;

    protected function setUp(): void
    {
        $this->base = realpath(sys_get_temp_dir()) . '/dog-test-' . bin2hex(random_bytes(12));
        $this->root = $this->base . '/app';
        mkdir($this->root, 0700, true);
        $this->cache = getenv('XDG_CACHE_HOME');
        putenv('XDG_CACHE_HOME=' . $this->base . '/cache');
    }

    protected function tearDown(): void
    {
        putenv($this->cache === false ? 'XDG_CACHE_HOME' : 'XDG_CACHE_HOME=' . $this->cache);
        $paths = new RecursiveDirectoryIterator($this->base, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($paths, RecursiveIteratorIterator::CHILD_FIRST) as $path) {
            if (!$path instanceof \SplFileInfo) {
                throw new RuntimeException("Unexpected file iterator entry");
            }
            if ($path->isLink() || !$path->isDir()) {
                unlink($path->getPathname());
            } else {
                rmdir($path->getPathname());
            }
        }
        rmdir($this->base);
    }

    public function testOnlyPermittedSourcesAreReadAsData(): void
    {
        mkdir($this->root . '/Module');
        $source = '<?php throw new Exception("never executed");';
        file_put_contents($this->root . '/Module/Salary.php', $source);
        file_put_contents($this->root . '/composer.json', '{}');
        $excluded = [
            '.env', '.env.local.php', '.git/config.php', '.aws/a.php', 'storage/framework/sessions/aa.php',
            'secrets.php', 'id_rsa.php', 'keys/private.key.php', 'backup.sql.php', 'laravel.log.php',
            'auth.json', 'credentials.php', 'bootstrap/cache/config.php', 'vendor/autoload.php',
            'Module/Ignore.php', 'docs/hidden.php', 'my-token.php', 'private-key.php',
        ];
        foreach ($excluded as $path) {
            $file = $this->root . '/' . $path;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0700, true);
            }
            file_put_contents($file, 'forbidden');
        }
        $repo = new Repository($this->root, ['Ignore*', 'docs/*']);
        self::assertSame(['Module/Salary.php'], iterator_to_array($repo->files()));
        self::assertSame($source, $repo->read('Module/Salary.php'));
        self::assertSame('{}', $repo->read('composer.json'));
        $this->assertExcluded($repo, $excluded);
    }

    public function testPathsLinksOversizeAndWrappersAreRejected(): void
    {
        file_put_contents($this->base . '/other.php', 'external');
        symlink($this->base, $this->root . '/link');
        symlink($this->base . '/other.php', $this->root . '/soft.php');
        link($this->base . '/other.php', $this->root . '/hard.php');
        file_put_contents($this->root . '/huge.php', str_repeat('x', 8388609));
        $repo = new Repository($this->root);
        self::assertSame([], iterator_to_array($repo->files()));
        $this->assertExcluded($repo, [
            '../other.php', '/other.php', 'link/other.php', 'soft.php', 'hard.php',
            'php://filter/resource=other.php', 'phar://app.php', 'huge.php', "foo\0.php", '..\\other.php',
        ]);
        $this->expectException(InvalidArgumentException::class);
        new Repository('/');
    }

    /** @param list<string> $paths */
    private function assertExcluded(Repository $repo, array $paths): void
    {
        foreach ($paths as $path) {
            try {
                $repo->read($path);
                self::fail('Allowed path ' . $path);
            } catch (RuntimeException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testPrivateCacheIsIsolatedFromRepositoryAndConfiguration(): void
    {
        $repo = new Repository($this->root);
        $first = $repo->database();
        self::assertSame($first, $repo->database());
        self::assertSame(0600, fileperms($first) & 0777);
        self::assertSame(0700, fileperms(dirname($first)) & 0777);
        mkdir($this->base . '/other');
        self::assertNotSame($first, (new Repository($this->base . '/other'))->database());
        self::assertNotSame($first, (new Repository($this->root, ['Module']))->database());
        symlink($this->root . '/absent', $first . '-wal');
        $this->expectException(RuntimeException::class);
        $repo->database();
    }

    public function testNoDirectoryCreatedInSourceEvenThroughCacheSymlink(): void
    {
        symlink($this->root, $this->base . '/alias');
        foreach (['app', 'alias'] as $name) {
            putenv('XDG_CACHE_HOME=' . $this->base . '/' . $name . '/forbidden');
            try {
                (new Repository($this->root))->database();
                self::fail('Cache path accepted');
            } catch (RuntimeException) {
                self::assertDirectoryDoesNotExist($this->root . '/forbidden');
            }
        }
    }

    public function testRedaction(): void
    {
        $input = <<<'DATA'
$apiKey = 'sensitive value';
['password' => "sensitive password"]
// Bearer sensitive
https://id:sensitive@example.com
-----BEGIN RSA PRIVATE KEY-----
sensitive
-----END RSA PRIVATE KEY-----
function verify() {}
DATA;
        $output = Repository::redact($input);
        self::assertStringNotContainsString('sensitive', $output);
        self::assertStringContainsString('function verify()', $output);
        self::assertSame(5, substr_count($output, '[REDACTED]'));
    }
}

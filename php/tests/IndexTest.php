<?php

declare(strict_types=1);

namespace Dog;

use PHPUnit\Framework\TestCase;

final class IndexTest extends TestCase
{
    private string $root;
    private Repository $repo;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/dg-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        $this->repo = new Repository($this->root);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root);
    }

    public function testSnapshotsAndIsolation(): void
    {
        $path = $this->root . '/A.php';
        file_put_contents($path, '<?php class A extends B {}');
        file_put_contents($this->root . '/B.php', '<?php class B {}');
        $reader = new Index($this->repo, 0);
        $reader->refresh();
        $writer = new Index($this->repo, 0);
        $writer->refresh();
        self::assertSame(0, $writer->status()['lastChanged']);
        $reader->rows('BEGIN');
        self::assertSame('B', $reader->rows('SELECT target FROM edges')[0]['target']);
        $time = filemtime($path);
        self::assertIsInt($time);
        file_put_contents($path, '<?php class A extends C {}');
        touch($path, $time);
        $writer->refresh();
        self::assertSame(1, $writer->status()['lastChanged']);
        self::assertSame('B', $reader->rows('SELECT target FROM edges')[0]['target']);
        $reader->rows('COMMIT');
        self::assertSame('C', $reader->rows('SELECT target FROM edges')[0]['target']);
        // Simulate checkout with rename, deletion and a new declaration.
        rename($path, $this->root . '/Moved.php');
        unlink($this->root . '/B.php');
        file_put_contents($this->root . '/C.php', '<?php class C {}');
        $writer->refresh();
        $snapshot = $writer->search([]);
        self::assertSame(['A','C'], array_column($snapshot, 'id'));
        self::assertSame(['Moved.php'], array_column($writer->rows('SELECT path FROM edges'), 'path'));
        $writer->refresh(true);
        self::assertSame($snapshot, $writer->search([]));
        $isolated = new Index(new Repository($this->root, ['Moved.php']), 0);
        $isolated->refresh();
        self::assertSame(1, $isolated->status()['symbols']);
        self::assertSame(2, $reader->status()['symbols']);
    }

    public function testCorruptedCacheAndInvalidFile(): void
    {
        file_put_contents($this->repo->database(), 'broken sqlite');
        file_put_contents($this->root . '/Bad.php', '<?php class {');
        file_put_contents($this->root . '/Ok.php', '<?php class Ok {}');
        $index = new Index($this->repo, 0);
        $index->refresh();
        self::assertGreaterThan(0, $index->status()['diagnostics']);
        self::assertCount(1, $index->search(['query' => 'Ok']));
    }
}

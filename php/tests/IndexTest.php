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

    public function testIncrementalDispatchAndCaseSensitiveMembers(): void
    {
        $parent = $this->root . '/Provider.php';
        file_put_contents($parent, '<?php interface Bill { function fee(); } trait Fees { function fee() {} }');
        file_put_contents($this->root . '/Child.php', <<<'CODE'
        <?php
        class BaseFee { use Fees; }
        class Child extends BaseFee implements Bill { const Fee = 1, FEE = 2; public $net, $NET; }
        CODE);
        $engine = new Engine($this->repo, 0);
        $query = ['symbol' => 'Bill::fee', 'depth' => 3];
        $walk = $engine->call('code_graph', $query);
        self::assertIsArray($walk['edges']);
        self::assertSame(['Child::fee','Fees::fee'], array_column($walk['edges'], 'target'));
        self::assertSame(['inferred','inferred'], array_column($walk['edges'], 'confidence'));
        foreach (['Child::Fee', 'Child::FEE', 'Child::$NET', 'Child::$net'] as $member) {
            self::assertSame($member, $engine->call('code_slice', ['symbol' => $member])['id']);
        }
        file_put_contents($parent, '<?php interface Bill { function fee(); } trait Fees { function tax() {} }');
        $walk = $engine->call('code_graph', $query);
        self::assertIsArray($walk['edges']);
        self::assertSame(['Child::fee'], array_column($walk['edges'], 'target'));
        unlink($parent);
        self::assertSame([], $engine->call('code_graph', $query)['edges']);
    }

    public function testRefreshReusesOnlyStableFingerprints(): void
    {
        $path = $this->root . '/Recent.php';
        file_put_contents($path, '<?php class Recent {}');
        $mtime = filemtime($path);
        self::assertIsInt($mtime);
        while (time() <= $mtime) {
            usleep(10000);
        }
        $index = new Index($this->repo, 1);
        $index->refresh();
        self::assertSame(1, $index->status()['lastHashed']);
        usleep(5000);
        $index->refresh();
        self::assertSame(0, $index->status()['lastHashed']);
        file_put_contents($path, '<?php class Edited {}');
        touch($path, $mtime);
        usleep(5000);
        $index->refresh();
        self::assertSame(1, $index->status()['lastHashed']);
        self::assertSame('Edited', $index->search([])[0]['id']);
    }

    public function testGenericReturnAcrossFiles(): void
    {
        file_put_contents($this->root . '/Repository.php', <<<'CODE'
        <?php
        namespace Domain;
        /** @template TModel */
        class Repository {
            /** @return TModel */
            public function fetch() {}
        }
        CODE);
        $child = $this->root . '/Employees.php';
        $code = <<<'CODE'
        <?php
        namespace Domain;
        use Entities\Employee as Staff;
        /** @extends Repository<Staff> */
        class Employees extends Repository {}
        CODE;
        file_put_contents($child, $code);
        $engine = new Engine($this->repo, 0);
        $query = ['symbol' => 'Domain\Employees::fetch', 'type' => 'specialized_return'];
        foreach (['Employee','Worker'] as $name) {
            file_put_contents($child, str_replace('Entities\Employee', 'Entities\\' . $name, $code));
            $result = $engine->call('code_graph', $query);
            self::assertIsArray($result['edges']);
            self::assertSame(['Entities\\' . $name], array_column($result['edges'], 'target'));
        }
    }

    public function testRecoveryWaitsForOtherReaderAndReportsOversizeFiles(): void
    {
        $database = $this->repo->database();
        file_put_contents($database, 'not a database');
        $lease = fopen(dirname($database), 'r');
        self::assertIsResource($lease);
        self::assertTrue(flock($lease, LOCK_SH));
        try {
            new Index($this->repo, 0);
            self::fail('Concurrent recovery should have failed closed');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('other readers', $error->getMessage());
        } finally {
            fclose($lease);
        }
        self::assertSame('not a database', file_get_contents($database));
        file_put_contents($this->root . '/Over.php', '<?php ' . str_repeat(';', 22000));
        file_put_contents($this->root . '/Good.php', '<?php class Good {}');
        $engine = new Engine($this->repo);
        $status = $engine->call('code_status', []);
        self::assertSame([['path' => 'Over.php', 'errors' => 1]], $status['affectedFiles']);
        self::assertSame(1, $status['symbols']);
    }
}

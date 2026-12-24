<?php

declare(strict_types=1);

namespace Dog;

use PHPUnit\Framework\TestCase;

final class SessionTest extends TestCase
{
    private const METHOD = 'Pay::calculate';
    private const HELPER = 'Rate::value';
    private const SOURCE = <<<'PHP_SOURCE'
<?php
final class Pay
{
    public static function calculate(int $minutes): int
    {
        return $minutes * Rate::value();
    }
}

final class Rate
{
    public static function value(): int
    {
        // The negotiated rate is in cents per minute.
        return 42;
    }
}
PHP_SOURCE;

    private string $path;
    private Repository $repo;
    private string|false $cache;
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = realpath(sys_get_temp_dir()) . '/session-' . bin2hex(random_bytes(12));
        $this->path = $this->dir . '/app/Pay.php';
        mkdir(dirname($this->path), 0700, true);
        file_put_contents($this->path, self::SOURCE);
        $this->cache = getenv('XDG_CACHE_HOME');
        putenv('XDG_CACHE_HOME=' . $this->dir . '/cache');
        $this->repo = new Repository(dirname($this->path));
    }

    protected function tearDown(): void
    {
        putenv($this->cache === false ? 'XDG_CACHE_HOME' : 'XDG_CACHE_HOME=' . $this->cache);
        foreach (glob($this->dir . '/cache/dogflooded-php/*') ?: [] as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
        rmdir($this->dir . '/cache/dogflooded-php');
        rmdir($this->dir . '/cache');
        unlink($this->path);
        rmdir(dirname($this->path));
        rmdir($this->dir);
    }

    public function testReturningSourceRequiresExplicitAcknowledgmentToSkip(): void
    {
        $engine = new Engine($this->repo, 0);
        $params = ['symbol' => self::METHOD];
        $first = $engine->call('code_slice', $params);
        self::assertIsString($first['source']);
        self::assertSame(hash('sha256', $first['source']), $first['hash']);
        self::assertSame($first['source'], $engine->call('code_slice', $params)['source']);
        $known = $params + ['knownHash' => $first['hash']];
        $again = $engine->call('code_slice', $known);
        self::assertTrue($again['reference']);
        self::assertArrayNotHasKey('source', $again);
        foreach (['id', 'hash', 'path', 'line'] as $key) {
            self::assertSame($first[$key], $again[$key]);
        }
        $forced = $engine->call('code_slice', $known + ['force' => true]);
        self::assertSame($first['source'], $forced['source']);
        $unknown = $engine->call('code_slice', $params + ['knownHash' => str_repeat('0', 64)]);
        self::assertSame($first['source'], $unknown['source']);
    }

    public function testIdenticalBytesInDifferentModesAreIndependent(): void
    {
        $engine = new Engine($this->repo, 0);
        $params = ['symbol' => self::METHOD, 'mode' => 'implementation'];
        $first = $engine->call('code_slice', $params);
        // No namespace or imports, so these two modes return identical bytes.
        $imports = ['symbol' => self::METHOD, 'mode' => 'imports', 'knownHash' => $first['hash']];
        $second = $engine->call('code_slice', $imports);
        self::assertSame($first['source'], $second['source']);
        self::assertTrue($engine->call('code_slice', $imports)['reference']);
    }

    public function testIsolationCompactionAndRestart(): void
    {
        $a = new Engine($this->repo, 0);
        $b = new Engine($this->repo, 0);
        $first = $a->call('code_slice', ['symbol' => self::METHOD]);
        $ack = ['symbol' => self::METHOD, 'knownHash' => $first['hash']];
        self::assertSame($first['source'], $b->call('code_slice', $ack)['source']);
        self::assertTrue($a->call('code_slice', $ack)['reference']);
        $a->call('code_reset', ['scope' => 'session']);
        self::assertSame($first['source'], $a->call('code_slice', $ack)['source']);
        self::assertTrue($b->call('code_slice', $ack)['reference']);
        $a->call('code_reset', ['scope' => 'session']);
        self::assertTrue($a->call('code_slice', $ack + ['restore' => true])['reference']);
        unset($a, $b);
        $restart = new Engine($this->repo, 0);
        self::assertSame($first['source'], $restart->call('code_slice', $ack)['source']);
        $restored = new Engine($this->repo, 0);
        self::assertTrue($restored->call('code_slice', $ack + ['restore' => true])['reference']);
    }

    public function testStaleAcknowledgmentCannotSuppressChangedContent(): void
    {
        $engine = new Engine($this->repo, 0);
        $first = $engine->call('code_slice', ['symbol' => self::HELPER]);
        $mtime = filemtime($this->path);
        self::assertIsInt($mtime);
        file_put_contents($this->path, str_replace('return 42;', 'return 99;', self::SOURCE));
        touch($this->path, $mtime);
        $changed = $engine->call('code_slice', [
            'symbol' => self::HELPER,
            'knownHash' => $first['hash'],
            'restore' => true,
        ]);
        self::assertIsString($changed['source']);
        self::assertStringContainsString('return 99;', $changed['source']);
        self::assertNotSame($first['hash'], $changed['hash']);
    }

    public function testTruncatedOutputIsNeverRecordedAsComplete(): void
    {
        $engine = new Engine($this->repo, 0);
        $params = ['symbol' => self::METHOD];
        $full = (new Engine($this->repo, 0))->call('code_slice', $params);
        self::assertIsInt($full['estimatedTokens']);
        $truncated = $engine->call('code_slice', $params + ['budget' => $full['estimatedTokens'] - 1]);
        self::assertTrue($truncated['truncated']);
        self::assertSame([self::METHOD], $truncated['omitted']);
        self::assertArrayNotHasKey('source', $truncated);
        self::assertArrayNotHasKey('hash', $truncated);
        $retry = $engine->call('code_slice', $params + [
            'budget' => $full['estimatedTokens'],
            'knownHash' => $full['hash'],
        ]);
        self::assertSame($full['source'], $retry['source']);
    }

    public function testDependencyBudgetPrioritizesRequestedSymbol(): void
    {
        $engine = new Engine($this->repo, 0);
        $full = $engine->call('code_slice', ['symbol' => self::METHOD]);
        $params = ['symbol' => self::METHOD, 'mode' => 'dependencies', 'dependencies' => [self::HELPER]];
        $limited = $engine->call('code_slice', $params + ['budget' => $full['estimatedTokens']]);
        self::assertSame($full['source'], $limited['source']);
        self::assertTrue($limited['truncated']);
        self::assertSame([self::HELPER], $limited['omitted']);
        self::assertEmpty($limited['dependencies'] ?? []);
        $expanded = $engine->call('code_slice', $params + ['budget' => 1000]);
        self::assertSame($full['source'], $expanded['source']);
        self::assertIsArray($expanded['dependencies']);
        self::assertCount(1, $expanded['dependencies']);
        $helper = $expanded['dependencies'][0];
        self::assertIsArray($helper);
        self::assertSame(self::HELPER, $helper['id']);
        self::assertIsString($helper['source']);
        self::assertStringContainsString('return 42;', $helper['source']);
    }

    public function testAcknowledgedParentDoesNotHideChangedDependency(): void
    {
        $engine = new Engine($this->repo, 0);
        $params = ['symbol' => self::METHOD, 'mode' => 'dependencies'];
        $first = $engine->call('code_slice', $params);
        file_put_contents($this->path, str_replace('return 42;', 'return 99;', self::SOURCE));
        $again = $engine->call('code_slice', $params + ['knownHash' => $first['hash']]);
        self::assertTrue($again['reference']);
        self::assertIsArray($again['dependencies']);
        self::assertCount(1, $again['dependencies']);
        $changed = $again['dependencies'][0];
        self::assertIsArray($changed);
        self::assertSame(self::HELPER, $changed['id']);
        self::assertIsString($changed['source']);
        self::assertStringContainsString('return 99;', $changed['source']);
    }

    public function testMetricsAreOptionalAndSessionLocal(): void
    {
        $params = ['symbol' => self::METHOD];
        foreach ([true, false] as $metrics) {
            $engine = new Engine($this->repo, 0, $metrics);
            $first = $engine->call('code_slice', $params);
            $again = $engine->call('code_slice', $params + ['knownHash' => $first['hash']]);
            self::assertTrue($again['reference']);
            $stats = $engine->call('code_status', [])['session'];
            if (!$metrics) {
                self::assertSame([], $stats);
                continue;
            }
            self::assertIsArray($stats);
            self::assertSame(1, $stats['references']);
            self::assertSame($first['estimatedTokens'], $stats['estimatedSourceTokensAvoided']);
            $engine->call('code_reset', ['scope' => 'session']);
            $reset = $engine->call('code_status', [])['session'];
            self::assertIsArray($reset);
            self::assertSame(0, $reset['references']);
        }
    }

    public function testWireReferenceNeedsCurrentPossession(): void
    {
        $engine = new Engine($this->repo, 0);
        $args = ['symbol' => self::HELPER];
        $first = $engine->call('code_slice', $args, wire: true);
        self::assertIsString($first['ref']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{16}$/D', $first['ref']);
        self::assertSame($first, $engine->call('code_slice', $args, wire: true));
        $ack = $args + ['knownRef' => $first['ref']];
        $repeat = $engine->call('code_slice', $ack, wire: true);
        self::assertTrue($repeat['reference']);
        self::assertArrayNotHasKey('source', $repeat);
        self::assertSame(self::HELPER, $repeat['id']);
        self::assertSame($first['at'], $repeat['at']);
        self::assertIsString($first['source']);
        self::assertSame(hash('sha256', $first['source']), $repeat['hash']);
        self::assertSame($first, $engine->call('code_slice', $ack + ['force' => true], wire: true));
        $signature = $engine->call('code_slice', $ack + ['mode' => 'signature'], wire: true);
        self::assertNotSame($first['ref'], $signature['ref']);
        $agent = new Engine($this->repo, 0);
        self::assertArrayHasKey('source', $agent->call('code_slice', $ack, wire: true));
        $engine->call('code_reset', ['scope' => 'session']);
        self::assertArrayHasKey('source', $engine->call('code_slice', $ack + ['restore' => true], wire: true));
        $before = $engine->call('code_slice', $args, wire: true);
        file_put_contents($this->path, str_replace('return 42;', 'return 99;', self::SOURCE));
        $after = $engine->call('code_slice', $args + ['knownRef' => $before['ref']], wire: true);
        self::assertIsString($after['source']);
        self::assertStringContainsString('return 99;', $after['source']);
        self::assertNotSame($before['ref'], $after['ref']);
    }

    public function testWirePreservesExplicitOmissionsAndDependencyChoice(): void
    {
        $engine = new Engine($this->repo);
        $args = ['symbol' => self::METHOD, 'mode' => 'dependencies'];
        $empty = $engine->call('code_slice', $args + ['dependencies' => []], wire: true);
        self::assertSame([], $empty['dependencies']);
        $tiny = $engine->call('code_slice', $args + ['budget' => 1], wire: true);
        self::assertTrue($tiny['truncated']);
        self::assertArrayNotHasKey('ref', $tiny);
        self::assertIsArray($tiny['omitted']);
        self::assertContains(self::METHOD, $tiny['omitted']);
        $auto = $engine->call('code_slice', $args, wire: true);
        self::assertIsArray($auto['dependencies']);
        self::assertSame([self::HELPER], array_column($auto['dependencies'], 'id'));
    }
}

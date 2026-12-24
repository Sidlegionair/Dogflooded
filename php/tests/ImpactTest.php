<?php

declare(strict_types=1);

namespace Dog;

use PHPUnit\Framework\TestCase;

final class ImpactTest extends TestCase
{
    private string $base;
    private string|false $cache;
    private Impact $impact;

    protected function setUp(): void
    {
        $this->base = realpath(sys_get_temp_dir()) . '/dog-impact-' . bin2hex(random_bytes(12));
        $app = $this->base . '/app';
        mkdir($app, 0700, true);
        $this->cache = getenv('XDG_CACHE_HOME');
        putenv('XDG_CACHE_HOME=' . $this->base . '/cache');
        file_put_contents($app . '/Rate.php', <<<'SOURCE'
<?php
class Rate {
    public static function cents() {
        return 40;
    }
    public static function other() {}
}
SOURCE);
        file_put_contents($app . '/PayController.php', <<<'SOURCE'
<?php
class PayController {
    public static function show() { return Rate::cents(); }
}
SOURCE);
        file_put_contents($app . '/web.php', <<<'SOURCE'
<?php
use Illuminate\Support\Facades\Route;
Route::get('/pay', [PayController::class, 'show']);
SOURCE);
        file_put_contents($app . '/PayTest.php', '<?php function testPay() { PayController::show(); }');
        $index = new Index(new Repository($app), 0);
        $index->refresh();
        $this->impact = new Impact($index);
    }

    protected function tearDown(): void
    {
        unset($this->impact);
        putenv($this->cache === false ? 'XDG_CACHE_HOME' : 'XDG_CACHE_HOME=' . $this->cache);
        foreach (glob($this->base . '/cache/dogflooded-php/*', GLOB_ONLYDIR) ?: [] as $dir) {
            foreach (glob($dir . '/index.sqlite*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
        rmdir($this->base . '/cache/dogflooded-php');
        rmdir($this->base . '/cache');
        foreach (glob($this->base . '/app/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->base . '/app');
        rmdir($this->base);
    }

    public function testReverseEvidenceAndDepthLimitedTestGaps(): void
    {
        $args = ['symbol' => 'Rate::cents'];
        $impact = $this->impact->impact($args);
        self::assertIsArray($impact['consumers']);
        self::assertIsArray($impact['consumers'][0]);
        self::assertSame('PayController::show', $impact['consumers'][0]['source']);
        self::assertSame('inferred', $impact['consumers'][0]['confidence']);
        self::assertIsArray($impact['entryPoints']);
        self::assertIsArray($impact['entryPoints'][0]);
        self::assertSame('route', $impact['entryPoints'][0]['type']);
        self::assertSame([], $impact['gaps']);
        $tests = $this->impact->tests($args);
        self::assertArrayNotHasKey('consumers', $tests);
        self::assertArrayNotHasKey('coverage', $tests);
        self::assertIsArray($tests['tests']);
        self::assertIsArray($tests['tests'][0]);
        self::assertSame('PayTest.php', $tests['tests'][0]['path']);
        self::assertSame(2, $tests['tests'][0]['depth']);
        self::assertSame(['Rate::cents'], $this->impact->tests($args + ['depth' => 1])['gaps']);
        self::assertTrue($this->impact->impact($args + ['limit' => 1])['truncated']);
        $file = $this->impact->tests(['path' => 'Rate.php']);
        self::assertIsArray($file['gaps']);
        self::assertContains('Rate::other', $file['gaps']);
        self::assertNotContains('Rate::cents', $file['gaps']);
    }

    public function testOnlyChangedLinesAreMappedAndDeletionsStayUnmapped(): void
    {
        $diff = <<<'DIFF'
diff --git a/Rate.php b/Rate.php
--- a/Rate.php
+++ b/Rate.php
@@ -3,4 +3,4 @@
     public static function cents() {
-        return 30;
+        return 40;
     }
     public static function other() {}
--- a/Removed.php
+++ /dev/null
@@ -1 +0,0 @@
-DO_NOT_RETURN
DIFF;
        $result = $this->impact->impact(['diff' => $diff]);
        self::assertSame(['Rate::cents', 'Rate'], $result['roots']);
        self::assertSame(1, $result['unmapped']);
        self::assertStringNotContainsString('DO_NOT_RETURN', json_encode($result, JSON_THROW_ON_ERROR));
        $diff = "--- a/Rate.php\n+++ b/Rate.php\n@@ -4 +4 @@\n-abc\n+++ b/PayTest.php";
        self::assertSame(['Rate::cents', 'Rate'], $this->impact->impact(['diff' => $diff])['roots']);
    }

    public function testInvalidOrAmbiguousInputFailsClosed(): void
    {
        $diff = "--- a/Rate.php\n+++ b/Rate.php\n@@ -1,2 +1 @@\n-abc\n+def";
        self::assertSame(['error' => 'invalid_diff'], $this->impact->impact(['diff' => $diff]));
        self::assertSame(['error' => 'invalid_diff'], $this->impact->impact(['diff' => str_repeat('x', 65537)]));
        self::assertArrayHasKey('error', $this->impact->impact(['path' => '../Rate.php']));
        self::assertArrayHasKey('error', $this->impact->impact(['path' => 'Rate.php', 'symbol' => 'Rate']));
        self::assertArrayHasKey('error', $this->impact->tests(['diff' => $diff]));
    }
}

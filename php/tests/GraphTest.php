<?php

declare(strict_types=1);

namespace Dog;

use PHPUnit\Framework\TestCase;

final class GraphTest extends TestCase
{
    private string $base;
    private string|false $cache;
    private Index $index;
    private Graph $graph;

    protected function setUp(): void
    {
        $this->base = realpath(sys_get_temp_dir()) . '/dog-graph-' . bin2hex(random_bytes(12));
        mkdir($this->base . '/app', 0700, true);
        $this->cache = getenv('XDG_CACHE_HOME');
        putenv('XDG_CACHE_HOME=' . $this->base . '/cache');
        $this->index = new Index(new Repository($this->base . '/app'), 0);
        $this->graph = new Graph($this->index);
        $this->index->rows("INSERT INTO files VALUES ('Payroll.php','demo',0)");
    }

    protected function tearDown(): void
    {
        unset($this->graph, $this->index);
        putenv($this->cache === false ? 'XDG_CACHE_HOME' : 'XDG_CACHE_HOME=' . $this->cache);
        foreach (glob($this->base . '/cache/dogflooded-php/*', GLOB_ONLYDIR) ?: [] as $dir) {
            foreach (glob($dir . '/index.sqlite*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
        rmdir($this->base . '/cache/dogflooded-php');
        rmdir($this->base . '/cache');
        rmdir($this->base . '/app');
        rmdir($this->base);
    }

    private function add(string $from, string $to, string $type = 'calls', string $confidence = 'exact'): void
    {
        $this->index->rows(
            "INSERT INTO edges VALUES (?,?,?,?,'Payroll.php',7,'fixture')",
            [$from, $to, $type, $confidence]
        );
    }

    public function testTraversalPreservesDirectedEvidenceAndBounds(): void
    {
        $this->add('A', 'B');
        $this->add('B', 'C');
        $this->add('C', 'D');
        $this->add('B', 'I', 'implements');
        $out = $this->graph->traverse(['symbol' => 'a']);
        self::assertSame(['B', 'C', 'I'], array_column($out['edges'], 'target'));
        self::assertSame([1, 2, 2], array_column($out['edges'], 'depth'));
        self::assertSame([], $out['cycles']);
        self::assertFalse($out['truncated']);
        $in = $this->graph->traverse(['symbol' => 'D', 'direction' => 'in', 'depth' => 3]);
        self::assertSame(['C', 'B', 'A'], array_column($in['edges'], 'source'));
        self::assertSame('Payroll.php', $in['edges'][0]['path']);
        self::assertSame(7, $in['edges'][0]['line']);
        self::assertSame('fixture', $in['edges'][0]['evidence']);
        $both = ['symbol' => 'B', 'direction' => 'both', 'type' => 'calls'];
        $full = $this->graph->traverse($both + ['limit' => 3]);
        self::assertSame(['B', 'C', 'D'], array_column($full['edges'], 'target'));
        self::assertFalse($full['truncated']);
        $partial = $this->graph->traverse($both + ['limit' => 2]);
        self::assertCount(2, $partial['edges']);
        self::assertTrue($partial['truncated']);
    }

    public function testComponentsKeepSelfLoopsAndIgnoreUnresolvedTargets(): void
    {
        $this->add('A', 'B');
        $this->add('B', 'a', 'calls', 'inferred');
        $this->add('B', 'C');
        $this->add('C', 'C');
        $this->add('C', 'B', 'calls', 'unresolved');
        $this->add('C', 'Unknown', 'calls', 'unresolved');
        $this->add('Unknown', 'Other');
        $out = $this->graph->traverse(['symbol' => 'A', 'depth' => 8]);
        self::assertCount(6, $out['edges']);
        self::assertSame([['C'], ['A', 'B']], $out['cycles']);
        self::assertSame('inferred', $out['edges'][1]['confidence']);
        self::assertSame([], $this->graph->traverse(['symbol' => 'A', 'depth' => 1])['cycles']);
    }
}

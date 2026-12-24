<?php

declare(strict_types=1);

namespace Dog\Bench;

use Dog\Engine;
use Dog\Repository;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/fixtures.php';

$modules = filter_var($argv[1] ?? '10', FILTER_VALIDATE_INT);
$rounds = filter_var($argv[2] ?? '5', FILTER_VALIDATE_INT);
if (count($argv ?? []) > 3 || !$modules || !$rounds || $modules < 1 || $rounds < 1 || $modules * $rounds > 10000) {
    fwrite(STDERR, "Usage: php bench/run.php [modules] [rounds] (positive integers, product <= 10000)\n");
    exit(2);
}

$work = realpath(sys_get_temp_dir()) . '/dog-bench-' . bin2hex(random_bytes(16));
if (!mkdir($work, 0700)) {
    throw new RuntimeException('Cannot create private workspace');
}

try {
    putenv('XDG_CACHE_HOME=' . $work . '/cache');
    $root = $work . '/app';
    $tasks = generate($root, $modules);
    $repo = new Repository($root);
    $ms = static fn(int $start): float => (hrtime(true) - $start) / 1e6;
    memory_reset_peak_usage();
    $start = hrtime(true);
    $engine = new Engine($repo);
    $initial = $engine->call('code_status', []);
    $cold = $ms($start);
    if (($initial['files'] ?? null) !== 16 * $modules || ($initial['diagnostics'] ?? null) !== 0) {
        throw new RuntimeException('Incomplete fixture index');
    }

    $searchOk = $sliceOk = $matched = $expected = $reported = $references = 0;
    $fullTokens = $sliceTokens = $toolCalls = 0;
    $samples = [];
    $startQueries = hrtime(true);
    for ($round = 0; $round < $rounds; ++$round) {
        foreach ($tasks as $task) {
            $id = $task['symbol'];
            $start = hrtime(true);
            $search = $engine->call('code_search', ['query' => $task['query']]);
            $samples['search'][] = $ms($start);
            $start = hrtime(true);
            $slice = $engine->call('code_slice', ['symbol' => $id, 'force' => true]);
            $samples['slice'][] = $ms($start);
            $start = hrtime(true);
            $graph = $engine->call('code_graph', ['symbol' => $id, 'depth' => 1]);
            $samples['graph'][] = $ms($start);
            $toolCalls += 3;

            $symbols = $search['symbols'] ?? null;
            $hit = is_array($symbols) ? ($symbols[0] ?? null) : null;
            if (is_array($hit) && ($hit['id'] ?? null) === $id && ($hit['path'] ?? null) === $task['path']) {
                ++$searchOk;
            }
            $source = $slice['source'] ?? null;
            if (is_string($source) && ($slice['id'] ?? null) === $id && str_contains($source, $task['contains'])) {
                ++$sliceOk;
                $sliceTokens += (int) ceil(strlen($source) / 3.7);
            }

            // Only unique first-round task calls count toward the hand-labelled dependency score.
            if ($round === 0) {
                $fullTokens += (int) ceil(strlen($repo->read($task['path'])) / 3.7);
                $truth = array_column($task['edges'], 'target');
                $actual = [];
                if (!is_array($graph['edges'] ?? null)) {
                    throw new RuntimeException('Graph missing');
                }
                foreach ($graph['edges'] as $edge) {
                    if (
                        is_array($edge) && ($edge['type'] ?? null) === 'calls' && ($edge['source'] ?? null) === $id
                        && ($edge['confidence'] ?? null) !== 'unresolved'
                        && is_string($edge['target'] ?? null) && str_starts_with($edge['target'], 'Enterprise\\')
                    ) {
                        $actual[$edge['target']] = true;
                    }
                }
                $expected += count($truth);
                $reported += count($actual);
                $matched += count(array_intersect($truth, array_keys($actual)));
            }
        }
    }
    $duration = $ms($startQueries);
    $peak = memory_get_peak_usage(true);
    $latency = [];
    foreach ($samples as $tool => $times) {
        sort($times, SORT_NUMERIC);
        foreach ([50, 95, 99] as $percentile) {
            $rank = (int) ceil(count($times) * $percentile / 100);
            $latency[$tool]['p' . $percentile] = round($times[$rank - 1], 4);
        }
    }

    // Separate duplicate probe avoids changing the timed warm workload.
    foreach ($tasks as $task) {
        $params = ['symbol' => $task['symbol']];
        $first = $engine->call('code_slice', $params + ['force' => true]);
        if (!is_string($first['hash'] ?? null)) {
            throw new RuntimeException('Missing hash for duplicate probe');
        }
        $again = $engine->call('code_slice', $params + ['knownHash' => $first['hash']]);
        if (($again['reference'] ?? false) === true && !isset($again['source'])) {
            ++$references;
        }
    }
    // Evaluate retrieval separately from the warm timing loop. No model is involved.
    $probes = $contextOk = $related = $routes = 0;
    foreach ($tasks as $task) {
        if (!str_ends_with($task['symbol'], 'Payroll::calculate') || $probes >= 100) {
            continue;
        }
        ++$probes;
        $id = $task['symbol'];
        $module = explode('\\', $id)[1];
        $context = $engine->call('code_context', [
            'task' => 'Explain payroll policy', 'entryPoints' => [$id], 'budget' => 1200
        ]);
        $items = $context['items'] ?? [];
        $ids = is_array($items) ? array_column($items, 'id') : [];
        $required = array_merge([$id], array_column($task['edges'], 'target'));
        if (!array_diff($required, array_filter($ids, 'is_string'))) {
            ++$contextOk;
        }
        $impact = $engine->call('code_impact', ['symbol' => $id, 'depth' => 4]);
        $tests = $impact['tests'] ?? [];
        $entries = $impact['entryPoints'] ?? [];
        $test = 'Tests\\' . $module . '\\PayrollTest::testPilotContractCapsClaims';
        if (is_array($tests) && in_array($test, array_column($tests, 'source'), true)) {
            ++$related;
        }
        if (is_array($entries) && in_array('routes/' . $module . '.php', array_column($entries, 'path'), true)) {
            ++$routes;
        }
    }
    unset($engine);
    clearstatcache();
    $bytes = 0;
    $db = $repo->database();
    foreach ([$db, $db . '-wal', $db . '-shm'] as $file) {
        if (is_file($file)) {
            $bytes += filesize($file);
        }
    }

    // Only the synthetic tree created by this invocation is writable in this benchmark.
    $incremental = new Engine($repo, 1);
    $incremental->call('code_status', []);
    $path = 'modules/M001/Payroll.php';
    $edit = str_replace('function gross(', 'function wages(', $repo->read($path), $edits);
    if ($edits !== 1 || file_put_contents($root . '/' . $path, $edit) !== strlen($edit)) {
        throw new RuntimeException('Fixture edit failed');
    }
    usleep(3000);
    $start = hrtime(true);
    $status = $incremental->call('code_status', []);
    $elapsed = $ms($start);
    if (($status['lastChanged'] ?? null) !== 1) {
        throw new RuntimeException('Expected exactly one changed file');
    }
    $found = $incremental->call('code_search', ['query' => 'Enterprise\\M001\\Payroll::wages']);
    $hits = $found['symbols'] ?? null;
    $old = $incremental->call('code_search', ['query' => 'Enterprise\\M001\\Payroll::gross']);
    if (!is_array($hits) || count($hits) !== 1 || ($old['symbols'] ?? null) !== []) {
        throw new RuntimeException('Renamed declaration was not refreshed');
    }
    unset($incremental);

    $n = count($tasks) * $rounds;
    $baseline = $fullTokens * $rounds;
    echo json_encode([
        'mode' => 'deterministic in-process Engine calls; no agent, MCP transport or model',
        'php' => PHP_VERSION,
        'os' => php_uname('s') . ' ' . php_uname('m'),
        'modules' => $modules,
        'rounds' => $rounds,
        'initial' => $initial,
        'coldMs' => round($cold, 3),
        'warmSamplesPerTool' => $n,
        'warmMs' => $latency,
        'warmLoopMsIncludingScoring' => round($duration, 3),
        'warmToolCalls' => $toolCalls,
        'oneFileRefreshMs' => round($elapsed, 3),
        'hashedFiles' => $status['lastHashed'],
        'changedFiles' => $status['lastChanged'],
        'peakPhpAllocatedBytes' => $peak,
        'indexBytesAfterClose' => $bytes,
        'top1SearchCorrect' => $searchOk,
        'slicesCorrect' => $sliceOk,
        'directInternalCalls' => [
            'matched' => $matched,
            'reported' => $reported,
            'expected' => $expected,
            'precision' => $reported ? $matched / $reported : null,
            'recall' => $matched / $expected,
        ],
        'sourceOnlyEstimate' => [
            'method' => 'ceil(bytes / 3.7) per fragment, excludes metadata',
            'naiveFullFileTokens' => $baseline,
            'forcedSliceTokens' => $sliceOk === $n ? $sliceTokens : null,
            'reductionPercent' => $sliceOk === $n ? round((1 - $sliceTokens / $baseline) * 100, 2) : null,
        ],
        'payrollProbes' => compact('probes', 'contextOk', 'related', 'routes'),
        'duplicateProbe' => ['acknowledgedRepeats' => count($tasks), 'referencesReturned' => $references],
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
} finally {
    $paths = new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($paths, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        if (!$entry instanceof SplFileInfo) {
            throw new RuntimeException('Unexpected file iterator entry');
        }
        if ($entry->isLink() || !$entry->isDir()) {
            unlink($entry->getPathname());
        } else {
            rmdir($entry->getPathname());
        }
    }
    rmdir($work);
}

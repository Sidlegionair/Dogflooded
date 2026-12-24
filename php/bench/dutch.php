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

// Fixed pairs targeting the same business question. Only the prompts reach code_context.
$cases = [
    'Payroll::calculate' => [
        'nl' => 'Hoe berekenen we het loon inclusief de onkostenvergoeding?',
        'en' => 'How do we calculate pay including expense reimbursement?',
    ],
    'Payroll::gross' => [
        'nl' => 'Waar wordt het brutoloon afgerond op hele centen?',
        'en' => 'Where is gross pay rounded to whole cents?',
    ],
    'Payroll::close' => [
        'nl' => 'Welke stap rondt de loonverwerking af en meldt dat aan andere onderdelen?',
        'en' => 'Which step closes payroll and notifies other components?',
    ],
    'Policy::rate' => [
        'nl' => 'Welk uurtarief geldt voor een klant op een bepaalde datum?',
        'en' => 'Which hourly rate applies to a customer on a given date?',
    ],
    'Policy::standard' => [
        'nl' => 'Vanaf welke ingangsdatum gebruiken we het nieuwe standaardtarief?',
        'en' => 'From which effective date do we use the new standard rate?',
    ],
    'Policy::override' => [
        'nl' => 'Waar staat het afwijkende tarief voor de proefklant?',
        'en' => 'Where is the special rate for the pilot customer defined?',
    ],
    'Reimbursement::approved' => [
        'nl' => 'Waarom vergoeden we nooit meer dan het bedrag op de bon?',
        'en' => 'Why do we never reimburse more than the receipt amount?',
    ],
    'Reimbursement::limitFor' => [
        'nl' => 'Waar wordt de maximale vergoeding per klant bepaald?',
        'en' => 'Where is the maximum reimbursement per customer determined?',
    ],
    'Reimbursement::receipt' => [
        'nl' => 'Waar worden negatieve declaratiebedragen afgewezen?',
        'en' => 'Where are negative expense claims rejected?',
    ],
    'ExternalHr::minutesFor' => [
        'nl' => 'Hoe halen we gewerkte minuten op uit het externe personeelsysteem?',
        'en' => 'How do we fetch minutes worked from the external HR system?',
    ],
    'SendStatement::handle' => [
        'nl' => 'Wie zet na de salarisverwerking de loonstrook in de wachtrij?',
        'en' => 'Who queues the payslip after payroll processing?',
    ],
    'PublishStatement::handle' => [
        'nl' => 'Welke achtergrondtaak slaat een nieuwe loonstrook op?',
        'en' => 'Which background job saves a new payslip?',
    ],
    'Employee::statements' => [
        'nl' => 'Hoe vind ik alle loonstroken van een medewerker?',
        'en' => 'How do I find all pay statements for an employee?',
    ],
    'PayrollServiceProvider::register' => [
        'nl' => 'Waar kiest de container een urenbron voor de loonadministratie?',
        'en' => 'Where does the container select an hours source for payroll?',
    ],
    'PayrollController::close' => [
        'nl' => 'Welk HTTP-eindpunt sluit de salarisperiode af?',
        'en' => 'Which HTTP endpoint closes the pay period?',
    ],
];

$work = realpath(sys_get_temp_dir()) . '/dog-ranking-' . bin2hex(random_bytes(16));
if (!mkdir($work, 0700)) {
    throw new RuntimeException('Cannot create private workspace');
}

try {
    putenv('XDG_CACHE_HOME=' . $work . '/cache');
    generate($work . '/app', 1);
    $engine = new Engine(new Repository($work . '/app'));
    $summary = $details = [];
    foreach (['nl', 'en'] as $language) {
        $top1 = $top3 = $empty = $covered3 = 0;
        $rr = 0.0;
        foreach ($cases as $method => $pair) {
            $id = 'Enterprise\\M001\\' . $method;
            $result = $engine->call('code_context', ['task' => $pair[$language], 'budget' => 8000]);
            if (!is_array($result['items'] ?? null)) {
                throw new RuntimeException('No context response');
            }
            // Validate the target exists. A whole-class slice may contain it without ranking its ID.
            $gold = $engine->call('code_slice', ['symbol' => $id, 'force' => true]);
            if (!is_string($gold['source'] ?? null) || $gold['source'] === '') {
                throw new RuntimeException('Missing benchmark declaration ' . $id);
            }
            $ids = [];
            $covered = false;
            foreach ($result['items'] as $item) {
                if (!is_array($item) || !is_string($item['id'] ?? null) || !is_string($item['source'] ?? null)) {
                    throw new RuntimeException('Invalid context item');
                }
                $ids[] = $item['id'];
                if (
                    count($ids) <= 3 && $item['path'] === $gold['path']
                    && str_contains($item['source'], $gold['source'])
                ) {
                    $covered = true;
                }
            }
            $position = array_search($id, $ids, true);
            $rank = $position === false ? null : $position + 1;
            $top1 += (int) ($rank === 1);
            $top3 += (int) ($rank !== null && $rank <= 3);
            $covered3 += (int) $covered;
            $empty += (int) (!$ids);
            $rr += $rank === null ? 0.0 : 1 / $rank;
            $details[$id][$language] = [
                'prompt' => $pair[$language],
                'rank' => $rank,
                'firstThree' => array_slice($ids, 0, 3),
                'sourceInFirstThree' => $covered,
            ];
        }
        $summary[$language] = [
            'queries' => count($cases),
            'top1' => $top1,
            'top3' => $top3,
            'mrr' => round($rr / count($cases), 5),
            'sourceInTop3' => $covered3,
            'empty' => $empty,
        ];
    }
    unset($engine);
    echo json_encode([
        'workload' => 'One synthetic module, no entry points, 8000 estimated tokens per query',
        'scoring' => 'Exact method IDs, zero reciprocal rank for misses. Source hits include whole classes.',
        'summary' => $summary,
        'cases' => $details,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), "\n";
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

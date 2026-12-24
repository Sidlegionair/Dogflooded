<?php

declare(strict_types=1);

namespace Dog;

use PHPUnit\Framework\TestCase;

final class CollectionTest extends TestCase
{
    public function testInferredElementsStayWithinScope(): void
    {
        $parsed = (new Analyzer())->parse('Example.php', <<<'CODE'
        <?php
        namespace Payroll;
        use Illuminate\Support\Collection as Rows;
        use Finance\Invoice as Bill;
        class Report {
            /** @return Rows<int, Bill> */
            function rows() {}
            /** @param Bill[] $items */
            function handle(array $items) {
                $items[0]->check();
                foreach ($items as $item) { $item->pay(); }
                $item->escape();
                $this->rows()->filter()->first()?->approve();
                $this->rows()->map()->first()->unknown();
            }
        }
        CODE);
        self::assertSame([], $parsed['errors']);
        $calls = [];
        foreach ($parsed['symbols'] as $symbol) {
            foreach ($symbol['edges'] as $edge) {
                if ($edge['type'] === 'calls') {
                    $calls[$edge['target']] = $edge['confidence'];
                }
            }
        }
        foreach (['check', 'pay', 'approve'] as $method) {
            self::assertSame('inferred', $calls['Finance\Invoice::' . $method] ?? null);
        }
        foreach (['escape', 'unknown'] as $method) {
            self::assertSame('unresolved', $calls['?::' . $method] ?? null);
        }
    }
}

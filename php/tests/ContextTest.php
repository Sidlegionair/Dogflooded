<?php

declare(strict_types=1);

namespace Dog;

use PHPUnit\Framework\TestCase;

final class ContextTest extends TestCase
{
    private string $root;
    private Context $context;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/context-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        file_put_contents($this->root . '/Payroll.php', <<<'CODE'
        <?php
        namespace {
        interface Rate { public function get(): int; }
        class Regional implements Rate {
            /** Pilot rates for July */
            public function get(): int { return 20; }
        }
        final class Payroll {
            public function calculate(Rate $rate): int { return $rate->get() * 60; }
        }
        }
        namespace Policies {
            class Rules {
                function alpha($day) { return $day >= '2026-01-01'; }
                function beta($customer) { return $customer === 'example'; }
            }
        }
        namespace Finance {
            class Invoice { function calculateTax() {} }
            class Verlof { function berekenSaldo() {} }
        }
        namespace A {
            class Pay { function calculate() { Policy::rate(); } }
            class Policy { static function rate() {} }
        }
        namespace B { class Policy { static function rate() {} } }
        CODE);
        file_put_contents($this->root . '/CalculationTest.php', <<<'CODE'
        <?php
        class CalculationTest {
            public function testPay(): void { $subject = new Payroll(); }
        }
        CODE);
        $index = new Index(new Repository($this->root), 0);
        $index->refresh();
        $this->context = new Context($index, new Session($index, true));
    }

    protected function tearDown(): void
    {
        unlink($this->root . '/Payroll.php');
        unlink($this->root . '/CalculationTest.php');
        rmdir($this->root);
    }

    public function testPolicyComparisons(): void
    {
        $items = $this->context->build(['task' => 'Vanaf 1 januari 2026 voor klant X'])['items'];
        self::assertIsArray($items);
        self::assertSame(['Policies\Rules::alpha', 'Policies\Rules::beta'], array_column($items, 'id'));
        self::assertSame([], RuleTerms::query('2026-02-31'));
        self::assertSame(['@date-2026-01-01'], RuleTerms::query('2026-01-01'));
    }

    public function testCrossLanguageRanking(): void
    {
        $cases = [
            'Hoe bereken ik de btw voor een factuur?' => 'Finance\Invoice::calculateTax',
            'calculate leave balance' => 'Finance\Verlof::berekenSaldo',
            'verlofsaldo' => 'Finance\Verlof::berekenSaldo',
        ];
        foreach ($cases as $task => $expected) {
            $items = $this->context->build(['task' => $task])['items'];
            self::assertIsArray($items);
            self::assertSame($expected, array_column($items, 'id')[0] ?? null, $task);
        }
    }

    public function testTaskAndGraphRanking(): void
    {
        $args = ['task' => 'Explain the pilot rates', 'entryPoints' => ['Payroll::calculate']];
        $result = $this->context->build($args);
        self::assertSame($result, $this->context->build($args));
        $items = $result['items'];
        self::assertIsArray($items);
        $ids = array_column($items, 'id');
        self::assertSame('Payroll::calculate', $ids[0]);
        self::assertContains('implementation', array_column($items, 'reason'));
        self::assertContains('test', array_column($items, 'reason'));
        self::assertContains('CalculationTest::testPay', $ids);
        $source = implode('', array_filter(array_column($items, 'source'), 'is_string'));
        self::assertStringContainsString('Pilot rates', $source);
        self::assertSame(array_sum(array_column($items, 'estimatedTokens')), $result['estimatedTokens']);
    }

    public function testAvoidsMatchingSiblingModule(): void
    {
        $result = $this->context->build(['task' => 'Pay policy', 'entryPoints' => ['A\Pay::calculate']]);
        $items = $result['items'];
        self::assertIsArray($items);
        self::assertSame(['A\Pay::calculate', 'A\Policy::rate'], array_column($items, 'id'));
    }

    public function testTaskOnlyAndBudget(): void
    {
        $result = $this->context->build(['task' => 'explain payroll calculate']);
        $items = $result['items'];
        self::assertIsArray($items);
        self::assertSame('Payroll::calculate', array_column($items, 'id')[0]);
        $tiny = $this->context->build(['task' => 'Pay', 'entryPoints' => ['Missing', 'Payroll'], 'budget' => 1]);
        self::assertTrue($tiny['truncated']);
        self::assertSame(0, $tiny['estimatedTokens']);
        $omitted = $tiny['omitted'];
        self::assertIsArray($omitted);
        self::assertSame(['not_found','budget'], array_slice(array_column($omitted, 'reason'), 0, 2));
    }
}

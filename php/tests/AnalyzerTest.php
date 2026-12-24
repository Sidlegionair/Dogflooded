<?php

declare(strict_types=1);

namespace Dog;

use PHPUnit\Framework\TestCase;

final class AnalyzerTest extends TestCase
{
    public function testDeclarationsAndLocations(): void
    {
        $code = <<<'CODE'
        <?php
        namespace Payroll;
        use Vendor\{Tax as Levy, Deductible, Rules};
        enum Rate: int { case Basic = 10; }
        trait Extras { function add(): void {} }
        interface Policy extends Deductible {}
        /** Payments in € */
        #[Rules]
        final class Pay implements Policy {
            use Extras { add as append; }
            private const LIMIT = 9;
            public string $name, $id;
            public function __construct(public readonly ?Levy $tax) {}
            /** @throws \Exception */
            // Do not pay negative hours.
            public function apply((Levy&Policy)|Rules $input, int $hours = 0): ?Levy {
                $fn = fn() => new class {};
                if ($hours < 0) { throw new \Exception(); }
                return $this->tax;
            }
        }
        function bonus(): int { return 7; }
        const SUM = 3;
        CODE;
        $result = (new Analyzer())->parse('pay.php', $code);
        self::assertSame([], $result['errors']);
        $symbols = array_column($result['symbols'], null, 'id');
        $names = [
            'Policy', 'Pay', 'Pay::$tax', 'Pay::$name', 'Pay::$id', 'Pay::LIMIT', 'Rate::Basic',
            'Extras::add', 'bonus', 'SUM',
        ];
        foreach ($names as $name) {
            self::assertArrayHasKey('Payroll\\' . $name, $symbols);
        }
        $pay = $symbols['Payroll\Pay'];
        self::assertStringContainsString('Payments in €', $pay['signature']);
        self::assertStringContainsString('#[Rules]', $pay['signature']);
        self::assertStringContainsString('function apply', $pay['skeleton']);
        self::assertStringNotContainsString('return $this->tax', $pay['skeleton']);
        $method = $symbols['Payroll\Pay::apply'];
        $source = substr($code, $method['start'], $method['end'] - $method['start'] + 1);
        self::assertStringStartsWith('/** @throws', $source);
        self::assertStringEndsWith('}', $source);
        self::assertStringContainsString('Do not pay negative', $method['signature']);
        self::assertStringContainsString('Tax as Levy', $method['imports']);
        self::assertContains('anonymous', array_column($symbols, 'kind'));
        self::assertContains('closure', array_column($symbols, 'kind'));
    }

    public function testInvalidSourceAndStateIsolation(): void
    {
        $parser = new Analyzer();
        self::assertNotEmpty($parser->parse('broken.php', '<?php namespace X; class Invalid {')['errors']);
        $fresh = $parser->parse('fresh.php', '<?php class Fresh {}');
        self::assertSame(['Fresh'], array_column($fresh['symbols'], 'id'));
        self::assertSame('', $fresh['symbols'][0]['imports']);
    }

    public function testStatementsHaveFileOwner(): void
    {
        $result = (new Analyzer())->parse('routes.php', '<?php use API\Route; Route::post("pay", Pay::class);');
        self::assertSame('file', $result['symbols'][0]['kind']);
    }

    public function testGraphExtraction(): void
    {
        $code = <<<'CODE'
        <?php
        namespace Payroll;
        use Vendor\{Tax as Levy, Error as Failed};
        class Pay {
            use Extras { add as append; }
            /** @return Collection<Levy> */
            public function execute(): self {
                $this->service->apply(hours: 8);
                self::boot();
                $other->unknown();
                throw new Failed();
            }
            public function __construct(private Levy $service) {}
        }
        CODE;
        $result = (new Analyzer())->parse('pay.php', $code);
        self::assertSame([], $result['errors']);
        $symbols = array_column($result['symbols'], null, 'id');
        $edges = array_column($symbols['Payroll\Pay::execute']['edges'], null, 'target');
        self::assertSame('inferred', $edges['Vendor\Tax::apply']['confidence']);
        self::assertSame('inferred', $edges['Payroll\Pay::boot']['confidence']);
        self::assertSame('unresolved', $edges['?::unknown']['confidence']);
        self::assertSame('phpdoc', $edges['Vendor\Tax']['type']);
        self::assertContains('throws', array_column($symbols['Payroll\Pay::execute']['edges'], 'type'));
        self::assertSame('Payroll\Extras::add', $symbols['Payroll\Pay::append']['edges'][0]['target']);
    }

    public function testConstructedReceiversAreInferredWithinEachBlock(): void
    {
        $code = <<<'CODE'
        <?php
        namespace Tests;
        use Enterprise\M001\Payroll as Pay;
        class PayrollTest {
            public function testPilot(): void {
                $payroll = new Pay(new LocalHours(), new Reimbursement());
                $other = new Different();
                self::assertSame(1200, $payroll->calculate('pilot', 60));
                $payroll = new OtherPayroll();
                $payroll?->preview();
                $payroll = factory();
                $payroll->dynamic();
                $payroll = new Pay();
                if (enabled()) {
                    $payroll = new Alternative();
                    $payroll->inside();
                } else {
                    $payroll->otherBranch();
                }
                $payroll->after();
            }
            public function testSeparate(): void {
                $payroll->calculate();
            }
        }
        CODE;
        $result = (new Analyzer())->parse('tests/PayrollTest.php', $code);
        self::assertSame([], $result['errors']);
        $symbols = array_column($result['symbols'], null, 'id');
        $edges = array_column($symbols['Tests\PayrollTest::testPilot']['edges'], null, 'target');
        $calls = ['Enterprise\M001\Payroll::calculate', 'Tests\OtherPayroll::preview', 'Tests\Alternative::inside'];
        foreach ($calls as $id) {
            self::assertSame('inferred', $edges[$id]['confidence']);
            self::assertSame('calls', $edges[$id]['type']);
        }
        foreach (['?::dynamic', '?::otherBranch', '?::after'] as $id) {
            self::assertSame('unresolved', $edges[$id]['confidence']);
        }
        $other = $symbols['Tests\PayrollTest::testSeparate']['edges'][0];
        self::assertSame('?::calculate', $other['target']);
        self::assertSame('unresolved', $other['confidence']);
    }

    public function testUncertainWritesInvalidateFileReceivers(): void
    {
        $code = <<<'CODE'
        <?php
        $service = new \Acme\Service();
        $service->known();
        doSomething($service = factory());
        $service->nested();
        $service = new \Acme\Service();
        $alias =& $service;
        $service->aliased();
        $service = new \Acme\Service();
        unset($service);
        $service->gone();
        CODE;
        $result = (new Analyzer())->parse('run.php', $code);
        self::assertSame([], $result['errors']);
        $edges = array_column($result['symbols'][0]['edges'], null, 'target');
        self::assertSame('inferred', $edges['Acme\Service::known']['confidence']);
        foreach (['?::nested', '?::aliased', '?::gone'] as $id) {
            self::assertSame('unresolved', $edges[$id]['confidence']);
        }
    }
}

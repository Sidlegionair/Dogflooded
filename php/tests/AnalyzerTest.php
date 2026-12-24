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
}

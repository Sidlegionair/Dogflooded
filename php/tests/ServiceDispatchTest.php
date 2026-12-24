<?php

declare(strict_types=1);

namespace Dog;

use PHPUnit\Framework\TestCase;

final class ServiceDispatchTest extends TestCase
{
    private string $root;
    private Engine $engine;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/bindings-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0700, true);
        $this->engine = new Engine(new Repository($this->root), 0);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/config/*.php') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root . '/config');
        foreach (glob($this->root . '/*.php') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root);
    }

    /** @return list<string> */
    private function targets(string $symbol): array
    {
        $graph = $this->engine->call('code_graph', ['symbol' => $symbol, 'type' => 'resolved_call', 'depth' => 1]);
        self::assertIsArray($graph['edges']);
        $targets = [];
        foreach ($graph['edges'] as $edge) {
            self::assertIsArray($edge);
            self::assertIsString($edge['target']);
            self::assertSame($edge['target'] === '?' ? 'unresolved' : 'inferred', $edge['confidence']);
            self::assertNotEmpty($edge['evidence']);
            $targets[] = $edge['target'];
        }
        return $targets;
    }

    public function testFacadeAliasesAndDynamicConfigReconcileWithoutBoot(): void
    {
        file_put_contents($this->root . '/config/pay.php', <<<'PHP'
        <?php return ['engine' => match (env('NEVER_READ')) {
            'a' => Remote::class, 'b' => LocalPay::class, default => $dynamic,
        }];
        PHP);
        file_put_contents($this->root . '/Provider.php', <<<'PHP'
        <?php
        $app->alias(Contract::class, 'pay.engine');
        $app->singleton(Contract::class, fn () => app(config('pay.engine')));
        class Pay extends Facade { protected static function getFacadeAccessor() { return 'pay.engine'; } }
        PHP);
        file_put_contents($this->root . '/Consumer.php', <<<'PHP'
        <?php
        function calculate() { return Pay::run(); }
        function execute() { return app('pay.engine')->run(); }
        class Remote { public function run() {} }
        class LocalPay { public function run() {} }
        PHP);
        self::assertSame(['?', 'LocalPay::run','Remote::run'], $this->targets('calculate'));
        self::assertSame($this->targets('calculate'), $this->targets('execute'));
        $impact = $this->engine->call('code_impact', ['symbol' => 'Remote::run']);
        self::assertIsArray($impact['consumers']);
        self::assertContains('calculate', array_column($impact['consumers'], 'source'));
        file_put_contents($this->root . '/config/pay.php', "<?php return ['engine' => LocalPay::class];");
        self::assertSame(['LocalPay::run'], $this->targets('execute'));
        self::assertSame(['LocalPay::run'], $this->targets('calculate'));
        unlink($this->root . '/Provider.php');
        self::assertSame([], $this->targets('calculate'));
        self::assertSame([], $this->targets('execute'));
    }

    public function testContextualChoicesAreIsolatedAndAliasCyclesTerminate(): void
    {
        file_put_contents($this->root . '/App.php', <<<'PHP'
        <?php
        class Billing { public function send(Gateway $gateway) { $gateway->send(); } }
        class Ledger { public function post(Gateway $gateway) { $gateway->send(); } }
        function cycle() { app('a')->run(); }
        PHP);
        file_put_contents($this->root . '/Provider.php', <<<'PHP'
        <?php
        $app->when(Billing::class)->needs(Gateway::class)->giveConfig('pay.gateway');
        $app->alias('a', 'b');
        $app->alias('b', 'a');
        PHP);
        file_put_contents($this->root . '/config/pay.php', "<?php return ['gateway' => Fast::class];");
        self::assertSame(['Fast::send'], $this->targets('Billing::send'));
        self::assertSame([], $this->targets('Ledger::post'));
        self::assertSame(['?'], $this->targets('cycle'));
        unlink($this->root . '/config/pay.php');
        self::assertSame(['?'], $this->targets('Billing::send'));
    }
}

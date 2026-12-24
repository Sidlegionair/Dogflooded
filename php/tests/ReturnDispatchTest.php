<?php

declare(strict_types=1);

namespace Dog;

use PHPUnit\Framework\TestCase;

final class ReturnDispatchTest extends TestCase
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
        $graph = $this->engine->call('code_graph', ['symbol' => $symbol, 'type' => 'return_call', 'depth' => 1]);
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

    public function testReturnEditsAndDeletion(): void
    {
        file_put_contents($this->root . '/Caller.php', <<<'CODE'
        <?php
        function invoice(Store $store) {
            $row = $store->load();
            $row?->pay();
            $row = unknown();
            $row->ignore();
            Store::create()->cancel();
        }
        CODE);
        $path = $this->root . '/Store.php';
        file_put_contents($path, '<?php class Store {
            function load(): ?Bill {}
            static function create(): Order|Receipt {}
        }');
        self::assertSame(['Bill::pay', 'Order::cancel', 'Receipt::cancel'], $this->targets('invoice'));
        file_put_contents($path, '<?php class Store { function load(): Payment {} }');
        self::assertSame(['Payment::pay'], $this->targets('invoice'));
        unlink($path);
        self::assertSame([], $this->targets('invoice'));
    }

    public function testGenericCollectionReturn(): void
    {
        file_put_contents($this->root . '/Caller.php', <<<'CODE'
        <?php
        function collectBills(Store $store) {
            $rows = $store->rows();
            $rows->first()?->pay();
            $store->rows()->last()->cancel();
            $store->rows()->map()->first()->skip();
        }
        CODE);
        $path = $this->root . '/Store.php';
        file_put_contents($path, '<?php use Illuminate\Support\Collection as Rows;
            class Store { /** @return Rows<int, Bill> */ function rows(): Rows {} }');
        self::assertSame([
            'Bill::cancel', 'Bill::pay', 'Illuminate\Support\Collection::first',
            'Illuminate\Support\Collection::last', 'Illuminate\Support\Collection::map',
        ], $this->targets('collectBills'));
        file_put_contents($path, '<?php class Store { function rows(): array {} }');
        self::assertSame([], $this->targets('collectBills'));
    }

    public function testModelVerification(): void
    {
        file_put_contents($this->root . '/Caller.php', <<<'CODE'
        <?php
        use Sales\Order as Purchase;
        function send() {
            $row = Purchase::query()->where('ok', true)->firstOrFail();
            $row->ship();
            Purchase::find(1)?->cancel();
            Fake::where('id', 1)->first()->skip();
        }
        class Fake {}
        CODE);
        file_put_contents($this->root . '/Order.php', '<?php namespace Sales; class Order extends Base {}');
        $base = $this->root . '/Base.php';
        self::assertSame([], $this->targets('send'));
        file_put_contents($base, '<?php namespace Sales; class Base extends \Illuminate\Database\Eloquent\Model {}');
        self::assertSame(['Sales\Order::cancel', 'Sales\Order::ship'], $this->targets('send'));
        unlink($base);
        self::assertSame([], $this->targets('send'));
    }

    public function testConditionalTypesWithoutAutoload(): void
    {
        $trap = static function (string $name): void {
            if (str_starts_with($name, 'Target\\')) {
                self::fail('Attempted to load target class');
            }
        };
        spl_autoload_register($trap, true, true);
        try {
            $parsed = (new Analyzer())->parse('Example.php', <<<'CODE'
            <?php
            namespace Target;
            function choose($flag) {
                $obj = $flag ? new A : new B;
                $obj->run();
                $second = match ($flag) { 1 => new C, default => null };
                $second?->stop();
                $obj = $flag ? new D : $other;
                $obj->skip();
            }
            CODE);
            $calls = [];
            foreach ($parsed['symbols'][0]['edges'] as $edge) {
                if ($edge['type'] === 'calls' && $edge['confidence'] === 'inferred') {
                    $calls[] = $edge['target'];
                }
            }
            self::assertSame(['Target\A::run', 'Target\B::run', 'Target\C::stop'], $calls);
        } finally {
            spl_autoload_unregister($trap);
        }
    }
}

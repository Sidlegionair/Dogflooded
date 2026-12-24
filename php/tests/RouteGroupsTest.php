<?php

declare(strict_types=1);

namespace Dog;

use PHPUnit\Framework\TestCase;

/** @phpstan-import-type Edge from Analyzer */
final class RouteGroupsTest extends TestCase
{
    /** @return array<string,list<Edge>> */
    private function registrations(string $source): array
    {
        $parsed = (new Analyzer(new RouteGroups()))->parse('routes/pay.php', '<?php ' . $source);
        self::assertSame([], $parsed['errors']);
        $edges = [];
        foreach ($parsed['symbols'] as $symbol) {
            foreach ($symbol['edges'] as $edge) {
                $edges[$edge['type']][] = $edge;
            }
        }
        foreach ($edges as &$records) {
            usort($records, static fn(array $a, array $b): int => $a['line'] <=> $b['line']);
        }
        return $edges;
    }

    public function testNestedGroupsAndChainedMiddleware(): void
    {
        $edges = $this->registrations(<<<'CODE'
        use Illuminate\Support\Facades\Route as Router;
        use Module\PayController as Payroll;
        use Module\Admin;
        Router::middleware(['auth:web,api', Admin::class])->controller(Payroll::class)->group(function () {
            Router::prefix('staff')->middleware('staff')->group(function () {
                Router::get('/pay', 'show')->middleware('can:read')->name('staff.pay');
            });
            Router::post(action: 'submit', uri: '/pay');
        });
        Router::get('/outside', 'outside');
        CODE);
        self::assertSame(
            ['Module\PayController::show', 'Module\PayController::submit'],
            array_column($edges['route'], 'target')
        );
        self::assertSame('inferred', $edges['route'][0]['confidence']);
        self::assertSame(6, $edges['route'][0]['line']);
        self::assertSame([
            'middleware:auth', 'Module\Admin', 'middleware:staff', 'middleware:can',
            'middleware:auth', 'Module\Admin',
        ], array_column($edges['middleware'], 'target'));
        self::assertSame('Module\PayController::show', $edges['middleware'][3]['source'] ?? null);
        self::assertSame('Module\PayController::submit', $edges['middleware'][4]['source'] ?? null);
    }

    public function testLegacyActionsNestedOverridesAndDynamicTargets(): void
    {
        $edges = $this->registrations(<<<'CODE'
        Route::get('/show', 'App\Pay@show');
        Route::group(['middleware' => 'web', 'namespace' => 'Corp'], function () {
            Route::match(['GET', 'POST'], '/old', 'Legacy@run');
            Route::controller(NewPay::class)->group(fn () => Route::get('/new', 'show'));
            Route::controller($name)->group(fn () => Route::get('/dynamic', 'unknown'));
            Route::post('/other', [Other::class, 'send']);
        });
        Route::get('/outside', 'Old@submit');
        Vendor\Route::get('/wrong', 'Ignored@submit');
        CODE);
        self::assertSame([
            'App\Pay::show', 'Corp\Legacy::run', 'NewPay::show', '?', 'Other::send', 'Old::submit',
        ], array_column($edges['route'], 'target'));
        self::assertSame('unresolved', $edges['route'][3]['confidence']);
        self::assertCount(4, $edges['middleware']);
    }

    public function testDynamicActionsAndExcludedNestedFunctions(): void
    {
        $edges = $this->registrations(<<<'CODE'
        Route::controller(Pay::class)->group(function () {
            Route::get('/dynamic', $method);
            Route::get('/invalid', 'bad action');
            $later = function () { Route::get('/later', 'deferred'); };
            Route::controller(Other::class)->group(fn () => Route::any('/inner', 'test'));
            Route::patch('/outer', 'edit');
        });
        CODE);
        self::assertSame(['?', '?', 'Other::test', 'Pay::edit'], array_column($edges['route'], 'target'));
    }

    public function testLaravelResolverAvoidsDuplicateRegistrations(): void
    {
        $source = <<<'CODE'
        <?php
        Route::controller(Pay::class)->middleware('pay')->group(function () {
            Route::get('/show', 'show')->middleware('staff');
        });
        Route::post('/legacy', 'Pay@submit');
        CODE;
        $parsed = (new Analyzer(new LaravelResolver()))->parse('routes/pay.php', $source);
        $targets = [];
        foreach ($parsed['symbols'] as $symbol) {
            foreach ($symbol['edges'] as $edge) {
                $targets[$edge['type']][] = $edge['target'];
            }
        }
        self::assertEqualsCanonicalizing(['Pay::show', 'Pay::submit'], $targets['route']);
        self::assertSame(['middleware:pay', 'middleware:staff'], $targets['middleware']);
    }
}

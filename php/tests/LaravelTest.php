<?php

declare(strict_types=1);

namespace Dog;

use PHPUnit\Framework\TestCase;

/** @phpstan-import-type Edge from Analyzer */
final class LaravelTest extends TestCase
{
    /** @return array<string,list<Edge&array{source:string}>> */
    private function edges(string $php, string $file = 'modules/Pay.php'): array
    {
        $result = (new Analyzer(new LaravelResolver()))->parse($file, '<?php ' . $php);
        self::assertSame([], $result['errors']);
        $edges = [];
        foreach ($result['symbols'] as $symbol) {
            foreach ($symbol['edges'] as $edge) {
                $edge['source'] ??= $symbol['id'];
                $edges[$edge['type']][] = $edge;
            }
        }
        return $edges;
    }

    public function testBindingsAndEvents(): void
    {
        $edges = $this->edges(<<<'CODE'
        namespace Corp\Payroll;
        use Illuminate\Support\Facades\{Event,Gate};
        use Vendor\Rate as Remote;
        class Provider extends \Illuminate\Support\ServiceProvider {
            protected $listen = [Created::class => [Log::class]];
            public function register(): void {
                $this->app->bind(Rate::class, Remote::class);
                $this->app->when(Pay::class)->needs(Rate::class)->give(Local::class);
                $this->app->singleton(Clock::class, fn () => app($which));
                Event::listen(Paid::class, Mail::class);
                Gate::policy(Payment::class, Policy::class);
                event(new Paid());
                QueueMail::dispatch();
            }
        }
        CODE);
        self::assertSame('Corp\Payroll\Rate', $edges['bind'][0]['source']);
        self::assertSame('Vendor\Rate', $edges['bind'][0]['target']);
        self::assertSame('inferred', $edges['bind'][0]['confidence']);
        self::assertSame('unresolved', $edges['bind'][1]['confidence']);
        self::assertSame('Corp\Payroll\Pay', $edges['contextual_bind'][0]['source']);
        self::assertSame('Corp\Payroll\Local', $edges['contextual_bind'][0]['target']);
        self::assertSame('Corp\Payroll\Log::handle', $edges['listen'][0]['target']);
        self::assertSame('Corp\Payroll\Mail::handle', $edges['listen'][1]['target']);
        self::assertSame('Corp\Payroll\Payment', $edges['policy'][0]['source']);
        self::assertSame('Corp\Payroll\Paid', $edges['event'][0]['target']);
        self::assertSame('Corp\Payroll\QueueMail::handle', $edges['dispatch'][0]['target']);
    }

    public function testRoutesAndDynamicTargets(): void
    {
        $edges = $this->edges(<<<'CODE'
        use Illuminate\Support\Facades\Route as Router;
        use Module\PayController;
        Router::post(action: [PayController::class, 'submit'], uri: '/pay')->middleware('auth');
        Router::get('/history', $controller);
        Router::get('/show', Show::class);
        Other\Route::get('/example', Ignore::class);
        CODE, 'routes/pay.php');
        self::assertCount(3, $edges['route']);
        self::assertSame('Module\PayController::submit', $edges['route'][0]['target']);
        self::assertSame('unresolved', $edges['route'][1]['confidence']);
        self::assertSame('Show::__invoke', $edges['route'][2]['target']);
        self::assertSame('middleware:auth', $edges['middleware'][0]['target']);
    }

    public function testModelsRequestsAndConfig(): void
    {
        $edges = $this->edges(<<<'CODE'
        class Payment extends \Illuminate\Database\Eloquent\Model {
            protected $casts = ['date' => DateCast::class];
            public function payroll() { return $this->belongsTo(Payroll::class); }
            public function owner() { return $this->morphTo(); }
            public function scopeActive() {}
            public function getDateAttribute() {}
            public function setDateAttribute() {}
            public static function booted() { static::addGlobalScope(new AccountScope()); }
        }
        class PayRequest { function rules() { return ['date' => 'required']; } }
        class PayController {
            public function submit(PayRequest $request) { return config('pay.limit'); }
        }
        CODE);
        self::assertSame('Payroll', $edges['relationship'][0]['target']);
        self::assertSame('unresolved', $edges['relationship'][1]['confidence']);
        self::assertSame('AccountScope', $edges['global_scope'][0]['target']);
        self::assertSame('DateCast', $edges['cast'][0]['target']);
        self::assertSame('Payment::scopeActive', $edges['scope'][0]['target']);
        self::assertSame('Payment::getDateAttribute', $edges['accessor'][0]['target']);
        self::assertSame('Payment::setDateAttribute', $edges['mutator'][0]['target']);
        self::assertSame('PayRequest', $edges['request'][0]['target']);
        self::assertSame('PayRequest::rules', $edges['validation'][0]['target']);
        self::assertSame('config:pay.limit', $edges['config'][0]['target']);
        $config = $this->edges("return ['limit' => ['hours' => 12]];", 'config/pay.php');
        self::assertSame('config:pay.limit.hours', $config['config_file'][1]['source']);
    }

    public function testConsoleSchemaAndPest(): void
    {
        $edges = $this->edges(<<<'CODE'
        Schedule::command('pay:run');
        Schema::create('payments', function () {});
        it('calculates', fn () => new Payroll());
        CODE, 'tests/Feature/Run.php');
        self::assertSame('command:pay:run', $edges['schedule'][0]['target']);
        self::assertSame('table:payments', $edges['migration'][0]['target']);
        self::assertSame('Payroll', $edges['tests'][0]['target']);
        self::assertSame($edges['test_case'][0]['target'], $edges['tests'][0]['source']);
    }

    public function testResourcesAliasesAndBindings(): void
    {
        $edges = $this->edges(<<<'CODE'
        use Illuminate\Support\Facades\Route;
        Route::resource('pay', PayController::class)->only(['edit','show'])->middleware('pay');
        Route::apiResource('tax', TaxController::class)->except('destroy');
        Route::resource('dyn', OtherController::class)->only($methods);
        $middleware->alias(['pay' => CheckPay::class]);
        $app->singleton('pay.engine', fn () => new Engine());
        class Pay extends Facade {
            protected static function getFacadeAccessor() { return 'pay.engine'; }
        }
        class PayRequest {
            public function rules() { return ['rate' => ['required|min:4', new Positive()]]; }
        }
        CODE);
        self::assertSame([
            'PayController::show','PayController::edit','TaxController::index','TaxController::show',
            'TaxController::store','TaxController::update','?'
        ], array_column($edges['route'], 'target'));
        self::assertSame('unresolved', $edges['route'][6]['confidence']);
        self::assertSame('middleware:pay', $edges['middleware_alias'][0]['source']);
        self::assertSame('CheckPay', $edges['middleware_alias'][0]['target']);
        self::assertSame('container:pay.engine', $edges['facade_accessor'][0]['target']);
        self::assertSame('container:pay.engine', $edges['bind'][0]['source']);
        self::assertSame('Engine', $edges['bind'][0]['target']);
        self::assertSame(['rule:required','rule:min','Positive'], array_column($edges['validation_rule'], 'target'));
    }
}

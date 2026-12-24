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

    public function testConditionalFactoriesAliasesAndResolution(): void
    {
        $edges = $this->edges(<<<'CODE'
        namespace Corp;
        use Illuminate\Support\Facades\App;
        $app->singleton(Engine::class, function ($app) {
            $ignored = function () { return new Wrong(); };
            if (feature()) { return new Pilot(); }
            return match ($choice) {
                'remote' => $app->make(Remote::class),
                'basic' => new Basic(),
                default => $dynamic,
            };
        });
        App::bindIf(concrete: fn() => $switch ? new A() : new B(), abstract: Rate::class);
        $app->alias(alias: 'pay.engine', abstract: Engine::class);
        $app->makeWith(parameters: [], abstract: 'pay.engine');
        app()->make(Engine::class);
        resolve($dynamic);
        app(Rate::class);
        CODE);
        self::assertSame(
            ['Corp\Pilot','Corp\Remote','Corp\Basic','?','Corp\A','Corp\B'],
            array_column($edges['bind'], 'target')
        );
        $confidence = array_values(array_unique(array_column($edges['bind'], 'confidence')));
        self::assertSame(['inferred','unresolved'], $confidence);
        self::assertSame('container:pay.engine', $edges['alias'][0]['source']);
        self::assertSame('Corp\Engine', $edges['alias'][0]['target']);
        $targets = array_column($edges['resolve'], 'target');
        foreach (['container:pay.engine', 'Corp\Rate', 'Corp\Engine', 'Corp\Remote', '?'] as $name) {
            self::assertContains($name, $targets);
        }
    }

    public function testConfigBackedBindingsAndTags(): void
    {
        $edges = $this->edges(<<<'CODE'
        namespace Corp;
        $app->bind(Engine::class, config('pay.engine', Basic::class));
        $app->when([Controller::class, Export::class])->needs(Rate::class)->giveConfig('pay.rate');
        $app->tag([Pilot::class, Standard::class], 'policies');
        $app->tagged('policies');
        $app->when(Policy::class)->needs(Rule::class)->giveTagged('policies');
        $app->when(Other::class)->needs(Rate::class)->give(fn () => flag() ? new Low() : new High());
        $app->when(Unknown::class)->needs(Rate::class)->give(fn () => new $dynamic());
        class HttpKernel {
            protected $middlewareGroups = ['web' => ['auth:web', 'throttle:10,1']];
        }
        CODE);
        self::assertSame(['config:pay.engine', 'Corp\Basic'], array_column($edges['bind'], 'target'));
        self::assertSame(
            ['config:pay.rate','config:pay.rate','tag:policies','Corp\Low','Corp\High','?'],
            array_column($edges['contextual_bind'], 'target')
        );
        self::assertSame('Corp\Export', $edges['contextual_bind'][1]['source']);
        self::assertSame('when/needs/give Corp\Rate', $edges['contextual_bind'][1]['evidence']);
        self::assertSame('tag:policies', $edges['tagged'][0]['target']);
        self::assertSame(['Corp\Pilot','Corp\Standard'], array_column($edges['tag'], 'target'));
        self::assertSame(['middleware:auth','middleware:throttle'], array_column($edges['middleware_alias'], 'target'));
        $config = $this->edges(<<<'CODE'
        namespace Corp;
        return [
            'engine' => isPilot() ? Pilot::class : $dynamic,
            'rate' => 'Corp\\Rate',
            'unrelated' => 'not-a-service',
        ];
        CODE, 'config/pay.php');
        self::assertSame(['Corp\Pilot', '?', 'Corp\Rate'], array_column($config['config_class'], 'target'));
        self::assertSame('config:pay.engine', $config['config_class'][0]['source']);
    }

    public function testChainedServiceCallsAndSensitiveLiterals(): void
    {
        $edges = $this->edges(<<<'CODE'
        namespace Corp;
        use Illuminate\Support\Facades\App;
        app(Engine::class)->run();
        resolve('engine')->run();
        $app->make(Engine::class)?->stop();
        App::makeWith(Engine::class, [1])->apply();
        app()->make(config('pay.engine'))->fetch();
        app($unknown)->run();
        resolve(Engine::class)->$dynamic();
        $app->bind('sk-abcdefghijklmnopqrst', Engine::class);
        $app->make('secret:fake');
        $app->alias(Engine::class, 'github_pat_abcdefghijklmn');
        CODE);
        self::assertSame([
            'Corp\Engine::run', 'container:engine::run', 'Corp\Engine::stop',
            'Corp\Engine::apply', 'config:pay.engine::fetch', '?', '?',
        ], array_column($edges['service_call'], 'target'));
        self::assertSame('unresolved', $edges['service_call'][5]['confidence']);
        self::assertSame('unresolved', $edges['bind'][0]['confidence']);
        self::assertSame('unresolved', $edges['alias'][0]['confidence']);
        foreach (['abcdefghijkl', 'secret:fake'] as $sensitive) {
            self::assertStringNotContainsString($sensitive, serialize($edges));
        }
    }

    public function testProvidersValidationAndFactoryFallthrough(): void
    {
        $edges = $this->edges(<<<'CODE'
        $app->register(provider: PayrollProvider::class);
        $app->bind(Rate::class, function () { if ($pilot) return new SpecialRate(); });
        Validator::make(rules: ['cost' => ['required', new Cap()]], data: []);
        $request->validate(['hours' => 'min:5']);
        CODE);
        self::assertSame('PayrollProvider', $edges['provider'][0]['target']);
        self::assertSame(['SpecialRate', '?'], array_column($edges['bind'], 'target'));
        self::assertSame(['rule:required','Cap','rule:min'], array_column($edges['validation_rule'], 'target'));
        $bootstrap = $this->edges('return [PayrollProvider::class, $dynamic];', 'bootstrap/providers.php');
        self::assertSame(['PayrollProvider', '?'], array_column($bootstrap['provider'], 'target'));
    }
}

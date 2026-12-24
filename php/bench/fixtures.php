<?php

declare(strict_types=1);

namespace Dog\Bench;

use RuntimeException;

/**
 * The returned manifest describes hand-labelled calls. Never bootstrap generated PHP.
 * @return list<array{
 *     query:string, symbol:string, path:string, contains:string,
 *     edges:list<array{source:string,type:string,target:string}>
 * }>
 */
function generate(string $root, int $count): array
{
    if (
        $count < 1 || $count > 10000 || !str_starts_with($root, '/') || str_contains($root, '/..')
        || file_exists($root) || is_link($root)
    ) {
        throw new RuntimeException('Expected an unused absolute directory and 1 to 10000 modules');
    }
    if (!mkdir($root, 0700, true)) {
        throw new RuntimeException('Unable to create fixture root');
    }

    $write = static function (string $relative, string $text) use ($root): void {
        $path = $root . '/' . $relative;
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            throw new RuntimeException('Unable to create directory');
        }
        $bytes = $text . "\n";
        if (file_put_contents($path, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Incomplete fixture');
        }
    };

    $write('composer.json', json_encode([
        'name' => 'synthetic/payroll',
        'autoload' => ['psr-4' => ['Enterprise\\' => 'modules/']],
        'autoload-dev' => ['psr-4' => ['Tests\\' => 'tests/']],
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

    $templates = [
        'Payroll' => <<<'SOURCE'
    final readonly class Payroll
    {
        public function __construct(private HoursSource $hours, private Reimbursement $expenses)
        {
        }

        /** All arithmetic is in cents, with rounding applied only after computing the full pay period. */
        public function calculate(string $account, string $date, int $minutes, int $claim): int
        {
            $rate = Policy::rate($account, $date);
            return self::gross($minutes, $rate) + $this->expenses->approved($claim, $account);
        }

        public static function gross(int $minutes, int $hourlyCents): int
        {
            if ($minutes < 0 || $hourlyCents < 0) {
                throw new \DomainException('Negative time or hourly rate');
            }
            return intdiv($minutes * $hourlyCents + 30, 60);
        }

        public function close(string $account, string $date, int $claim): int
        {
            $minutes = $this->hours->minutesFor($account, $date);
            $amount = $this->calculate($account, $date, $minutes, $claim);
            event(new PayrollClosed($account, $amount));
            return $amount;
        }
    }
    SOURCE,
        'Policy' => <<<'SOURCE'
    final class Policy
    {
        /** The new rate starts on the effective date inclusively, except for negotiated customers. */
        public static function rate(string $account, string $date): int
        {
            $negotiated = self::override($account);
            return $negotiated ?? self::standard($date);
        }

        private static function override(string $account): ?int
        {
            return $account === 'pilot-@module' ? @pilot : null;
        }

        private static function standard(string $date): int
        {
            $effective = config('@module.effective', '2025-07-01');
            return $date >= $effective ? @new : @old;
        }
    }
    SOURCE,
        'Reimbursement' => <<<'SOURCE'
    final class Reimbursement
    {
        /** Never reimburse more than the receipt value or the contractual cap. */
        public function approved(int $claim, string $account): int
        {
            return min(self::limitFor($account), self::receipt($claim));
        }

        private static function receipt(int $claim): int
        {
            if ($claim < 0) {
                throw new \InvalidArgumentException('Negative claim');
            }
            return $claim;
        }

        private static function limitFor(string $account): int
        {
            return $account === 'pilot-@module' ? 10000 : (int) config('@module.limit', 5000);
        }
    }
    SOURCE,
        'HoursSource' => <<<'SOURCE'
    interface HoursSource
    {
        public function minutesFor(string $account, string $date): int;
    }
    SOURCE,
        'ExternalHr' => <<<'SOURCE'
    use Illuminate\Http\Client\Factory;

    final readonly class ExternalHr implements HoursSource
    {
        public function __construct(private Factory $http)
        {
        }

        public function minutesFor(string $account, string $date): int
        {
            return (int) $this->http->get('https://hr.invalid/hours', compact('account', 'date'))
                ->throw()->json('minutes');
        }
    }
    SOURCE,
        'LocalHours' => <<<'SOURCE'
    final class LocalHours implements HoursSource
    {
        public function minutesFor(string $account, string $date): int
        {
            return 480;
        }
    }
    SOURCE,
        'PayrollClosed' => <<<'SOURCE'
    final readonly class PayrollClosed
    {
        public function __construct(public string $account, public int $amount)
        {
        }
    }
    SOURCE,
        'SendStatement' => <<<'SOURCE'
    final class SendStatement
    {
        public function handle(PayrollClosed $event): void
        {
            PublishStatement::dispatch($event->account, $event->amount);
        }
    }
    SOURCE,
        'PublishStatement' => <<<'SOURCE'
    use Illuminate\Contracts\Queue\ShouldQueue;
    use Illuminate\Foundation\Bus\Dispatchable;

    final class PublishStatement implements ShouldQueue
    {
        use Dispatchable;

        public function __construct(public string $account, public int $amount)
        {
        }

        public function handle(): void
        {
            Statement::create(['account' => $this->account, 'amount' => $this->amount]);
        }
    }
    SOURCE,
        'Statement' => <<<'SOURCE'
    use Illuminate\Database\Eloquent\Model;

    final class Statement extends Model
    {
        protected $fillable = ['account', 'amount'];

        public function employee()
        {
            return $this->belongsTo(Employee::class, 'account', 'account');
        }
    }
    SOURCE,
        'Employee' => <<<'SOURCE'
    use Illuminate\Database\Eloquent\Model;

    final class Employee extends Model
    {
        public function statements()
        {
            return $this->hasMany(Statement::class, 'account', 'account');
        }
    }
    SOURCE,
        'PayrollController' => <<<'SOURCE'
    final class PayrollController
    {
        public function close(Payroll $payroll, string $account, string $date): int
        {
            return $payroll->close($account, $date, 0);
        }
    }
    SOURCE,
        'PayrollServiceProvider' => <<<'SOURCE'
    use Illuminate\Support\Facades\Event;
    use Illuminate\Support\ServiceProvider;

    final class PayrollServiceProvider extends ServiceProvider
    {
        public function register(): void
        {
            $this->app->bind(HoursSource::class, ExternalHr::class);
            $this->app->when(Payroll::class)->needs(HoursSource::class)->give(LocalHours::class);
        }

        public function boot(): void
        {
            Event::listen(PayrollClosed::class, SendStatement::class);
        }
    }
    SOURCE,
    ];

    $tasks = [];
    for ($i = 1; $i <= $count; ++$i) {
        $module = sprintf('M%03d', $i);
        $namespace = 'Enterprise\\' . $module;
        $replace = [
            '@module' => $module,
            '@old' => (string) (2000 + $i),
            '@new' => (string) (2300 + $i),
            '@pilot' => (string) (2800 + $i),
            '@total' => (string) (12800 + $i),
        ];
        $header = "<?php\n\ndeclare(strict_types=1);\n\nnamespace $namespace;\n\n";
        foreach ($templates as $class => $template) {
            $write("modules/$module/$class.php", $header . strtr($template, $replace));
        }
        $write("config/$module.php", "<?php\nreturn ['effective' => '2025-07-01', 'limit' => 5000];");
        $write("routes/$module.php", strtr(<<<'SOURCE'
    <?php

    use Enterprise\@module\PayrollController;
    use Illuminate\Support\Facades\Route;

    Route::post('/@module/payroll/{account}/{date}', [PayrollController::class, 'close'])->middleware('auth');
    SOURCE, $replace));
        $write("tests/$module/PayrollTest.php", strtr(<<<'SOURCE'
    <?php

    namespace Tests\@module;

    use Enterprise\@module\LocalHours;
    use Enterprise\@module\Payroll;
    use Enterprise\@module\Reimbursement;
    use PHPUnit\Framework\TestCase;

    final class PayrollTest extends TestCase
    {
        public function testPilotContractCapsClaims(): void
        {
            $payroll = new Payroll(new LocalHours(), new Reimbursement());
            self::assertSame(@total, $payroll->calculate('pilot-@module', '2025-06-30', 60, 11000));
        }
    }
    SOURCE, $replace));

        // Independent hand-labelled direct calls; do not derive expected results from the analyzer.
        foreach (
            [
            ['Payroll::calculate', 'Policy::rate(', ['Policy::rate', 'Payroll::gross', 'Reimbursement::approved']],
            ['Reimbursement::approved', 'self::limitFor(', ['Reimbursement::limitFor', 'Reimbursement::receipt']],
            ['Policy::rate', 'self::override(', ['Policy::override', 'Policy::standard']],
            ] as [$method, $needle, $targets]
        ) {
            $symbol = $namespace . '\\' . $method;
            $class = explode('::', $method)[0];
            $edges = [];
            foreach ($targets as $target) {
                $edges[] = ['source' => $symbol, 'type' => 'calls', 'target' => $namespace . '\\' . $target];
            }
            $tasks[] = [
                'query' => $symbol,
                'symbol' => $symbol,
                'path' => "modules/$module/$class.php",
                'contains' => $needle,
                'edges' => $edges,
            ];
        }
    }

    $manifest = json_encode(['modules' => $count, 'tasks' => $tasks], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
    $write('manifest.json', $manifest);
    return $tasks;
}

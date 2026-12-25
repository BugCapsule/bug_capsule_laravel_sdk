<?php

declare(strict_types=1);

/*
 * A real Laravel application (orchestra/testbench skeleton) with the fixture
 * routes, for child processes:
 *
 *   php -S 127.0.0.1:<port> tests/Support/app.php    web SAPI stand-in (cli-server)
 *   php tests/Support/app.php artisan <command>       artisan-style console run
 *
 * BugCapsule is configured only through BUGCAPSULE_* environment variables
 * read by config/bugcapsule.php. FIXTURE_PROVIDER=none runs the baseline
 * without the package. FIXTURE_DB=<sqlite file> adds the database fixture
 * (DatabaseRoutes, connection DatabaseRoutes::CONNECTION_CANARY, artisan
 * fixture:db-reset and fixture:db).
 */

use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Tests\Support\DatabaseRoutes;
use BugCapsule\Laravel\Tests\Support\FixtureException;
use BugCapsule\Laravel\Tests\Support\ProbeJob;
use BugCapsule\Laravel\Tests\Support\Routes;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\Foundation\Application as Testbench;

$autoload = getenv('BUGCAPSULE_LARAVEL_AUTOLOAD');
$loader = require is_string($autoload) && $autoload !== '' ? $autoload : __DIR__ . '/../../vendor/autoload.php';

if (getenv('FIXTURE_MISSING_CORE') === '1') {
    // As during `composer remove bugcapsule/laravel bugcapsule/sdk`: the
    // autoloader still maps the core, but its files are gone.
    $loader->addClassMap(['BugCapsule\\BugCapsule' => __DIR__ . '/missing-core/BugCapsule.php']);
}

$console = PHP_SAPI === 'cli' && ($argv[1] ?? null) === 'artisan';
$database = getenv('FIXTURE_DB');
$database = is_string($database) && $database !== '' ? $database : null;
if ($console && !defined('ARTISAN_BINARY')) {
    // The `artisan` script that schedule:run starts child processes with
    // (defined before the console kernel, which otherwise defines "artisan").
    define('ARTISAN_BINARY', __DIR__ . '/artisan');
}

$app = Testbench::create(
    null,
    null,
    [
        'load_environment_variables' => false,
        'extra' => ['providers' => array_merge(
            getenv('FIXTURE_PROVIDER') === 'none' ? [] : [BugCapsuleServiceProvider::class],
            // Laravel Horizon's provider (laravel/horizon, dev dependency).
            getenv('FIXTURE_HORIZON') === '1' ? ['Laravel\\Horizon\\HorizonServiceProvider'] : [],
        )],
    ],
);

$queueDb = getenv('FIXTURE_QUEUE_DB');
if (is_string($queueDb) && $queueDb !== '') {
    // Queue processes: a SQLite file shared by producer and
    // worker processes, database queue driver, failed_jobs and batches.
    $config = $app['config'];
    $config->set('database.default', 'fixture');
    $config->set('database.connections.fixture', ['driver' => 'sqlite', 'database' => $queueDb, 'prefix' => '', 'foreign_key_constraints' => true, 'busy_timeout' => 10000, 'journal_mode' => 'wal', 'synchronous' => null, 'transaction_mode' => 'IMMEDIATE']);
    $config->set('queue.default', 'database');
    $config->set('queue.connections.database', ['driver' => 'database', 'connection' => 'fixture', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90, 'after_commit' => false]);
    $config->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'fixture', 'table' => 'failed_jobs']);
    $config->set('queue.batching', ['database' => 'fixture', 'table' => 'job_batches']);
}

if (getenv('FIXTURE_HORIZON') === '1') {
    // Horizon processes: Redis on FIXTURE_REDIS_PORT (a closed
    // loopback port unless a local Redis-protocol test server listens there),
    // one supervisor for the "redis" connection.
    $config = $app['config'];
    $prefix = getenv('FIXTURE_REDIS_PREFIX') ?: 'bcfixture:';
    $config->set('database.redis.client', 'phpredis');
    $config->set('database.redis.options', ['prefix' => $prefix]);
    $config->set('database.redis.default', ['host' => '127.0.0.1', 'port' => (int) (getenv('FIXTURE_REDIS_PORT') ?: 9), 'database' => 0, 'timeout' => 1.0, 'read_timeout' => 5.0]);
    $config->set('queue.connections.redis', ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default', 'retry_after' => 90, 'block_for' => null, 'after_commit' => false]);
    $config->set('horizon.prefix', $prefix . 'horizon:');
    // Horizon copied the connection when its provider registered: copy again.
    Laravel\Horizon\Horizon::use('default');
    $config->set('horizon.environments', ['production' => ['fixture-supervisor' => ['connection' => 'redis', 'queue' => ['default'], 'balance' => 'off', 'processes' => (int) (getenv('FIXTURE_HORIZON_PROCESSES') ?: 1), 'tries' => 1, 'timeout' => (int) (getenv('FIXTURE_HORIZON_TIMEOUT') ?: 30), 'sleep' => 0]]]);
    // Horizon starts `php artisan horizon:supervisor` / `horizon:work`; here
    // the "artisan" is this file (same providers and configuration).
    Laravel\Horizon\SupervisorCommandString::$command = 'exec @php ' . escapeshellarg(__FILE__) . ' artisan horizon:supervisor';
    Laravel\Horizon\WorkerCommandString::$command = 'exec @php ' . escapeshellarg(__FILE__) . ' artisan horizon:work';
}

if ($database !== null) {
    $app['config']->set('database.connections.' . DatabaseRoutes::CONNECTION_CANARY, [
        'driver' => 'sqlite',
        'database' => $database,
        'prefix' => '',
        'foreign_key_constraints' => false,
        'host' => DatabaseRoutes::HOST_CANARY,
        'username' => DatabaseRoutes::USER_CANARY,
        'password' => DatabaseRoutes::PASSWORD_CANARY,
    ]);
    $app['config']->set('database.default', DatabaseRoutes::CONNECTION_CANARY);
    $app['db']->purge(DatabaseRoutes::CONNECTION_CANARY);
}

if ($console) {
    // The framework's console kernel, as in an application's `artisan` script
    // (testbench's own kernel rethrows exceptions instead of reporting them).
    $app->singleton(ConsoleKernel::class, \Illuminate\Foundation\Console\Kernel::class);
    Artisan::clearResolvedInstance(ConsoleKernel::class);
    Artisan::command('fixture:ok', fn (): int => 0);
    Artisan::command('fixture:exit3', fn (): int => 3);
    Artisan::command('fixture:fail {--token=}', function (): never {
        throw new FixtureException('command failed ' . Routes::CANARY);
    });
    // An app command that drains the queue with horizon:work, then fails.
    Artisan::command('fixture:drain-horizon', function (): never {
        Artisan::call('horizon:work', ['connection' => 'database', '--name' => 'default', '--supervisor' => 'fixture-host:fixture-supervisor', '--stop-when-empty' => true, '--sleep' => 0]);
        throw new FixtureException('drain failed ' . Routes::CANARY);
    });
    Artisan::command('fixture:queue-migrate', function () use ($app): int {
        return Artisan::call('migrate', ['--path' => $app->basePath('migrations'), '--realpath' => true, '--force' => true]);
    });
    // Dispatches ProbeJobs; --traced inside a transaction of the package's client (a producer with an active trace).
    // --connection: another queue connection than the default, e.g. "redis".
    Artisan::command('fixture:dispatch {mode} {--count=1} {--tries=1} {--seconds=0} {--secret=} {--traced} {--connection=}', function () use ($app): int {
        $mode = (string) $this->argument('mode');
        $dispatch = function () use ($mode): void {
            for ($i = 0; $i < (int) $this->option('count'); $i++) {
                $pending = ProbeJob::dispatch($mode, (int) $this->option('tries'), (string) $this->option('secret'), null, (int) $this->option('seconds'));
                if ((string) $this->option('connection') !== '') {
                    $pending->onConnection((string) $this->option('connection'));
                }
            }
        };
        $client = $app->bound(BugCapsule\Laravel\Integration::class) ? $app->make(BugCapsule\Laravel\Integration::class)->client() : null;
        if ($this->option('traced') && $client !== null) {
            $client->startTransaction(['name' => 'fixture.produce', 'op' => 'cli'], static fn () => $dispatch());
        } else {
            $dispatch();
        }

        return 0;
    });
    if ($database !== null) {
        Artisan::command('fixture:db-reset', function (): int {
            DatabaseRoutes::createSchema();
            DatabaseRoutes::seed();

            return 0;
        });
        // A console task that opens its own transaction (as an app would):
        // N+1 queries, then an uncaught query failure (exit 1).
        Artisan::command('fixture:db {--fail}', function (): int {
            $fail = (bool) $this->option('fail');
            $counts = \BugCapsule\BugCapsule::startTransaction(['name' => 'fixture:db', 'op' => 'cli'], static function () use ($fail): array {
                $counts = [];
                foreach (\BugCapsule\Laravel\Tests\Support\Models\Author::query()->orderBy('id')->get() as $author) {
                    $counts[] = $author->posts->count();
                }
                if ($fail) {
                    \Illuminate\Support\Facades\DB::select('select * from bc_missing_table where v = ?', [DatabaseRoutes::BINDING_CANARY]);
                }

                return $counts;
            });
            $this->line(implode(',', $counts));

            return 0;
        });
    }
    // Console fixtures: nested calls, exit(), signals, fatal timeout.
    BugCapsule\Laravel\Tests\Support\ConsoleFixtures::define();
    $kernel = $app->make(ConsoleKernel::class);
    $input = new Symfony\Component\Console\Input\ArgvInput(array_merge(['artisan'], array_slice($argv, 2)));
    $status = $kernel->handle($input, new Symfony\Component\Console\Output\ConsoleOutput());
    $kernel->terminate($input, $status);
    exit($status);
}

if (getenv('FIXTURE_FLUSH_ON_TERMINATE') === '1' && $app->bound(BugCapsule\Laravel\Integration::class)) {
    // Reproduces the R1 behaviour (flush at terminate AND at shutdown).
    $app->make(BugCapsule\Laravel\Integration::class)->setFlushOnTerminate(true);
}
Routes::define($app['router']);
if ($database !== null) {
    DatabaseRoutes::define($app['router']);
}
$kernel = $app->make(HttpKernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);

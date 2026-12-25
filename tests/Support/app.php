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
 * without the package.
 */

use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Tests\Support\FixtureException;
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

$app = Testbench::create(
    null,
    null,
    [
        'load_environment_variables' => false,
        'extra' => ['providers' => getenv('FIXTURE_PROVIDER') === 'none' ? [] : [BugCapsuleServiceProvider::class]],
    ],
);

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
$kernel = $app->make(HttpKernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);

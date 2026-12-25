<?php

declare(strict_types=1);

/*
 * Child process: an app WITHOUT laravel/octane (its classes cannot be
 * autoloaded), with the package, handling requests through the HTTP kernel.
 * Prints one JSON line. argv[1]: "with-package" or "without-package".
 */

$autoload = getenv('BUGCAPSULE_LARAVEL_AUTOLOAD');
$loader = require is_string($autoload) && $autoload !== '' ? $autoload : __DIR__ . '/../../vendor/autoload.php';
// As if laravel/octane were not installed.
$loader->setPsr4('Laravel\\Octane\\', []);
\BugCapsule\Client::guardDefaultEndpoint(static function (): never {
    throw new \LogicException('no-network guard');
});

use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\Octane\OctaneWorker;
use BugCapsule\Laravel\Tests\Support\Routes;
use BugCapsule\Transport\InMemoryTransport;
use BugCapsule\Transport\TransportInterface;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;

$with = ($argv[1] ?? '') === 'with-package';
$memory = new InMemoryTransport();
$app = Application::configure(basePath: OctaneWorker::basePath())
    ->withRouting(using: static function (): void {
        Routes::define(app('router'));
    })
    ->withMiddleware(static function (): void {
    })
    ->withExceptions(static function (): void {
    })
    ->withProviders($with ? [BugCapsuleServiceProvider::class] : [], false)
    ->create();
$app->instance(TransportInterface::class, $memory);
$app->afterBootstrapping(LoadConfiguration::class, static function (Application $app): void {
    $app['config']->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));
    $app['config']->set('logging.default', 'null');
    $app['config']->set('bugcapsule', array_replace(require __DIR__ . '/../../config/bugcapsule.php', [
        'ingest_key' => 'test-ingest-key-not-real-0001',
        'service' => 'laravel-no-octane',
        'url' => 'http://127.0.0.1:9',
        'traces_sample_rate' => 1.0,
        'close_timeout' => 0.2,
    ]));
});
$kernel = $app->make(Kernel::class);
$out = ['octaneLoadable' => class_exists('Laravel\\Octane\\Events\\RequestReceived'), 'responses' => []];
foreach (['/ok', '/boom'] as $path) {
    $request = Request::create($path);
    $response = $kernel->handle($request);
    $out['responses'][] = [$response->getStatusCode(), $response->getContent()];
    $kernel->terminate($request, $response);
}
if ($with) {
    $d = $app->make(Integration::class)->diagnostics();
    $out['octane'] = $d['octane'];
    $out['events'] = count($memory->events());
}
echo json_encode($out), "\n";

<?php

declare(strict_types=1);

/*
 * Child process: an Octane worker whose laravel/octane has no
 * OperationReleased (as before Octane 2.24; composer.json conflicts with
 * those releases). The package must not handle Octane then and keep the
 * generic behaviour. Prints one JSON line.
 */

$autoload = getenv('BUGCAPSULE_LARAVEL_AUTOLOAD');
require is_string($autoload) && $autoload !== '' ? $autoload : __DIR__ . '/../../vendor/autoload.php';
// As if the class did not exist: this loader runs first and fails for it only.
spl_autoload_register(static function (string $class): void {
    if ($class === 'Laravel\\Octane\\Events\\OperationReleased') {
        throw new \RuntimeException('class not in this Octane release');
    }
}, true, true);
\BugCapsule\Client::guardDefaultEndpoint(static function (): never {
    throw new \LogicException('no-network guard');
});
$_ENV['APP_RUNNING_IN_CONSOLE'] = false;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\Octane\OctaneWorker;
use BugCapsule\Transport\InMemoryTransport;
use Laravel\Octane\RequestContext;

$memory = new InMemoryTransport();
$w = new OctaneWorker([], $memory);
$request = \Illuminate\Http\Request::create('/boom');
// What an older server loop does: handle(), no operationReleased().
$w->worker->handle($request, new RequestContext(['request' => $request]));
$d = $w->app->make(Integration::class)->diagnostics();
echo json_encode([
    'releaseLoadable' => (static function (): bool {
        try {
            return class_exists('Laravel\\Octane\\Events\\OperationReleased');
        } catch (\Throwable) {
            return false;
        }
    })(),
    'status' => $w->client->responses[0]['status'] ?? null,
    'octane' => $d['octane'],
    'flushOnTerminate' => $d['flushOnTerminate'],
    'eventsSent' => count($memory->events()),
]), "\n";

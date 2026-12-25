<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support\Octane;

use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Tests\Support\IgnoredException;
use BugCapsule\Laravel\Tests\Support\Routes;
use BugCapsule\Transport\TransportInterface;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\OctaneServiceProvider;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Worker;

/**
 * Drives the REAL Octane worker lifecycle in-process, the way
 * bin/roadrunner-worker, bin/frankenphp-worker.php and bin/swoole-server do:
 * Worker::boot() through Octane's ApplicationFactory (HTTP kernel
 * bootstrappers + SetRequestForConsole + warm list), then per operation
 * Worker::handle()/handleTask()/handleTick() followed by operationReleased(),
 * and Worker::terminate() (WorkerStopping) at the end. Octane's own
 * listeners from config/octane.php are registered by OctaneServiceProvider.
 *
 * Only the server socket is replaced (FakeOctaneClient).
 */
final class OctaneWorker
{
    public readonly FakeOctaneClient $client;
    public readonly Worker $worker;
    public readonly Application $app;

    /**
     * @param array<string, mixed> $bugcapsule config('bugcapsule') overrides
     * @param list<class-string> $providers extra providers
     * @param ?callable(Application): void $configure runs after the config is loaded
     */
    public function __construct(
        array $bugcapsule,
        ?TransportInterface $transport,
        array $providers = [],
        ?callable $configure = null,
        bool $withPackage = true,
    ) {
        $this->client = new FakeOctaneClient();
        $factory = new class (self::basePath(), $bugcapsule, $transport, $providers, $configure, $withPackage) extends ApplicationFactory {
            /**
             * @param array<string, mixed> $bugcapsule
             * @param list<class-string> $providers
             */
            public function __construct(
                string $basePath,
                private readonly array $bugcapsule,
                private readonly ?TransportInterface $transport,
                private readonly array $providers,
                private readonly mixed $configure,
                private readonly bool $withPackage,
            ) {
                parent::__construct($basePath);
            }

            public function createApplication(array $initialInstances = []): Application
            {
                return $this->warm($this->bootstrap(OctaneWorker::build($this->bugcapsule, $this->transport, $this->providers, $this->configure, $this->withPackage), $initialInstances));
            }
        };
        $this->worker = new Worker($factory, $this->client);
        $this->worker->boot();
        $this->app = $this->worker->application();
    }

    /** The testbench Laravel skeleton (config/, storage/): read-only use. */
    public static function basePath(): string
    {
        $path = \Composer\InstalledVersions::getInstallPath('orchestra/testbench-core');
        if ($path === null) {
            throw new \LogicException('orchestra/testbench-core is not installed');
        }

        return realpath($path . '/laravel') ?: $path . '/laravel';
    }

    /**
     * What a bootstrap/app.php of an Octane app returns.
     *
     * @param array<string, mixed> $bugcapsule
     * @param list<class-string> $providers
     */
    public static function build(array $bugcapsule, ?TransportInterface $transport, array $providers, mixed $configure, bool $withPackage): Application
    {
        // withProviders() adds to a static list: start from none, so a worker
        // built without the package really has no package provider.
        RegisterProviders::flushState();
        $app = Application::configure(basePath: self::basePath())
            ->withRouting(using: static function (): void {
                $router = app('router');
                Routes::define($router);
                OctaneRoutes::define($router);
            })
            ->withMiddleware(static function (Middleware $middleware): void {
            })
            ->withExceptions(static function (Exceptions $exceptions): void {
                $exceptions->dontReport(IgnoredException::class);
            })
            ->withProviders([OctaneServiceProvider::class, ...($withPackage ? [BugCapsuleServiceProvider::class] : []), ...$providers], false)
            ->create();
        if ($transport !== null) {
            $app->instance(TransportInterface::class, $transport);
        }
        $app->afterBootstrapping(LoadConfiguration::class, static function (Application $app) use ($bugcapsule, $configure): void {
            $config = $app->make('config');
            // "production": Octane's ReportException listener also prints worker
            // errors to STDERR in local/testing.
            $config->set('app.env', 'production');
            $config->set('app.debug', false);
            $config->set('app.key', 'base64:' . base64_encode(str_repeat('k', 32))); // synthetic test key
            $config->set('logging.default', 'null');
            $config->set('bugcapsule', array_replace(
                require __DIR__ . '/../../../config/bugcapsule.php',
                [
                    'enabled' => true,
                    'ingest_key' => 'test-ingest-key-not-real-0001',
                    'service' => 'laravel-octane-fixture',
                    'environment' => 'testing',
                    'url' => 'http://127.0.0.1:9',
                    'traces_sample_rate' => 1.0,
                    'close_timeout' => 0.2,
                ],
                $bugcapsule,
            ));
            if (\is_callable($configure)) {
                $configure($app);
            }
        });
        unset($providers);

        return $app;
    }

    /**
     * One request: handle() then operationReleased(), like the server loops.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $server
     * @return array{status: int, headers: array<string, list<string|null>>, body: string, at: float}|null
     */
    public function request(string $method, string $uri, array $headers = [], string $body = '', array $server = []): ?array
    {
        $before = \count($this->client->responses);
        $request = Request::create($uri, $method, [], [], [], $server, $body);
        foreach ($headers as $k => $v) {
            $request->headers->set($k, $v);
        }
        $level = ob_get_level();
        try {
            $this->worker->handle($request, new RequestContext(['request' => $request]));
        } finally {
            // Octane's Worker::handle() leaves its ob_start() buffer open when
            // the gateway throws (worker error path); the real server loops
            // never notice. Close it here so PHPUnit sees no stray buffer.
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        $this->worker->operationReleased();

        return $this->client->responses[$before] ?? null;
    }

    /** One Swoole task (Octane::concurrently in a task worker), then operationReleased(). */
    public function task(\Closure $task): mixed
    {
        $result = $this->worker->handleTask($task);
        $this->worker->operationReleased();

        return $result;
    }

    /** One Swoole tick, then operationReleased(). */
    public function tick(): void
    {
        $this->worker->handleTick();
        $this->worker->operationReleased();
    }

    /** octane:stop / octane:reload / max_requests: WorkerStopping. */
    public function stop(): void
    {
        $this->worker->terminate();
    }
}

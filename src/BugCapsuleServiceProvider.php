<?php

declare(strict_types=1);

namespace BugCapsule\Laravel;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Http\TraceRequests;
use BugCapsule\Laravel\Queue\IsolatingWorker;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Queue\Worker;
use Illuminate\Support\ServiceProvider;

/**
 * Auto-discovered (composer.json extra.laravel.providers).
 *
 * register(): config defaults and the Integration singleton.
 * boot(): creates the client once, then (only when it is active) prepends
 * the TraceRequests middleware, adds an exception-handler reportable callback,
 * per-job scopes and flushes for queue workers, and a terminating callback.
 * Registering or booting the provider again adds nothing twice.
 */
final class BugCapsuleServiceProvider extends ServiceProvider
{
    public const CONFIG_TAG = 'bugcapsule-config';

    public function register(): void
    {
        $this->mergeConfigFrom(self::configFile(), 'bugcapsule');
        if (!$this->app->bound(Integration::class)) {
            $this->app->singleton(Integration::class, static fn (Container $app): Integration => new Integration($app));
            $this->app->alias(Integration::class, 'bugcapsule');
        }
    }

    /** True when the core SDK can be loaded; never throws or warns. */
    public static function coreAvailable(): bool
    {
        if (class_exists(BugCapsule::class, false)) {
            return true;
        }
        // An autoloader may include() a file that no longer exists.
        set_error_handler(static fn (): bool => true);
        try {
            return class_exists(BugCapsule::class);
        } catch (\Throwable) {
            return false;
        } finally {
            restore_error_handler();
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([self::configFile() => $this->app->configPath('bugcapsule.php')], self::CONFIG_TAG);
        }

        if (!self::coreAvailable()) {
            // bugcapsule/sdk is gone (e.g. `composer remove` of both packages
            // boots the app once more before this one is removed): stay off.
            return;
        }
        $integration = $this->app->make(Integration::class);
        $client = $integration->init();
        if ($client === null || !$client->isEnabled()) {
            return; // off: nothing is hooked into the application
        }
        $settings = $integration->settings();

        if ($settings->reportExceptions) {
            $integration->once('exceptions', function () use ($integration): void {
                $this->callAfterResolving(ExceptionHandler::class, static function (mixed $handler) use ($integration): void {
                    // Once per handler instance: callAfterResolving() can run
                    // this twice for the same handler (console processes,
                    // where Collision rebinds the handler to its wrapper).
                    if (\is_object($handler) && method_exists($handler, 'reportable') && $integration->claimExceptionHandler($handler)) {
                        // Runs only for exceptions the handler reports (after
                        // dontReport/shouldReport); returns null, so Laravel's
                        // own logging and rendering go on unchanged.
                        $handler->reportable(static function (\Throwable $e) use ($integration): void {
                            $integration->reportException($e);
                        });
                    }
                });
            });
        }

        if ($settings->httpEnabled) {
            $integration->once('http', function () use ($integration): void {
                // Class name only: illuminate/routing is part of every Laravel app.
                $this->app->make(Dispatcher::class)->listen('Illuminate\\Routing\\Events\\RouteMatched', static function (object $event) use ($integration): void {
                    $integration->nameRequestFromRoute($event->route ?? null);
                });
                $this->callAfterResolving(HttpKernel::class, static function (mixed $kernel): void {
                    if (\is_object($kernel) && method_exists($kernel, 'prependMiddleware')) {
                        $kernel->prependMiddleware(TraceRequests::class); // no-op when already present
                    }
                });
            });
        }

        if ($settings->queueEnabled) {
            $integration->once('queue', function () use ($integration): void {
                // One isolated scope and one bounded flush per job run of
                // `queue:work`; an app's own worker class is left alone.
                $this->app->extend('queue.worker', static function (mixed $worker) use ($integration): mixed {
                    if (\is_object($worker) && $worker::class === Worker::class) {
                        $integration->queueWorkerResolved(true);

                        return IsolatingWorker::fromWorker($worker, $integration);
                    }
                    $integration->queueWorkerResolved(false, get_debug_type($worker));

                    return $worker;
                });
                $events = $this->app->make(Dispatcher::class);
                foreach (['Illuminate\\Queue\\Events\\Looping', 'Illuminate\\Queue\\Events\\WorkerStopping'] as $event) {
                    $events->listen($event, static function () use ($integration): void {
                        $integration->flushPending();
                    });
                }
            });
        }

        $app = $this->app;
        $integration->once('terminating', static function () use ($app, $integration): void {
            // Flushes only in long-lived processes (see
            // Integration::flushesOnTerminate()); otherwise the core SDK's
            // shutdown hook sends within one close_timeout.
            $app->terminating(static function () use ($integration): void {
                $integration->terminating();
            });
        });
    }

    public static function configFile(): string
    {
        return \dirname(__DIR__) . '/config/bugcapsule.php';
    }
}

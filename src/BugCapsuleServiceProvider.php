<?php

declare(strict_types=1);

namespace BugCapsule\Laravel;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Database\QueryTracer;
use BugCapsule\Laravel\Console\CommandTransactions;
use BugCapsule\Laravel\Console\DoctorCommand;
use BugCapsule\Laravel\Console\RunningCommands;
use BugCapsule\Laravel\Console\Status;
use BugCapsule\Laravel\Console\TestCommand;
use BugCapsule\Laravel\Http\TraceRequests;
use BugCapsule\Laravel\Octane\OctaneLifecycle;
use BugCapsule\Laravel\Queue\IsolatingWorker;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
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
 * per-job scopes, attempt transactions and flushes for queue workers, a
 * job-payload callback for trace propagation, database spans (when traces
 * are sampled), artisan command listeners (console only), Octane operation
 * listeners (only when laravel/octane can be loaded), and a terminating
 * callback.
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
        if ($this->app->runningInConsole()) {
            // Registered here, before the core SDK's client (and
            // its shutdown hook) exists, so a command transaction the process
            // leaves open (exit(), fatal error, signal) is ended before the
            // core's final flush. Once per process; does nothing without one.
            CommandTransactions::registerShutdown();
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
            // bugcapsule:doctor, bugcapsule:test and the `about`
            // section, also when the package is off (doctor says why).
            $this->registerConsoleTools();
        }

        if (!self::coreAvailable()) {
            // bugcapsule/sdk is gone (e.g. `composer remove` of both packages
            // boots the app once more before this one is removed): stay off.
            return;
        }
        $integration = $this->app->make(Integration::class);
        $lazy = \PHP_SAPI === 'fpm-fcgi' && $this->app->make(\Illuminate\Contracts\Config\Repository::class)->get('bugcapsule.fpm_lazy_client') === true
            && $integration->deferFpm();
        if (!$lazy && !($integration->init()?->isEnabled() ?? false)) {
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
                // The kernel resolves middleware again during termination. All request
                // state lives on the stack. Keep an application's own binding intact.
                if (!$this->app->bound(TraceRequests::class)) {
                    $this->app->singleton(TraceRequests::class, static fn (): TraceRequests => new TraceRequests($integration));
                }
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

        if ($settings->consoleEnabled && $this->app->runningInConsole()) {
            // One "cli" transaction per top-level artisan command.
            $integration->once('console', function () use ($integration): void {
                $commands = $integration->commandTransactions();
                $events = $this->app->make(Dispatcher::class);
                // Class names only: illuminate/console and the foundation are part of every Laravel app.
                $events->listen('Illuminate\\Console\\Events\\CommandStarting', static function (object $event) use ($commands): void {
                    $commands->starting($event->command ?? null);
                });
                $events->listen('Illuminate\\Console\\Events\\CommandFinished', static function (object $event) use ($commands): void {
                    $commands->finished($event->command ?? null, $event->exitCode ?? null);
                });
                $events->listen('Illuminate\\Foundation\\Events\\Terminating', static function () use ($commands): void {
                    $commands->terminating();
                });
            });
        }

        if ($settings->queueEnabled) {
            $integration->once('queue', function () use ($integration, $settings): void {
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
                $listen = static function (string $event, string $kind) use ($events, $integration): void {
                    $events->listen('Illuminate\\Queue\\Events\\' . $event, static function (object $e) use ($integration, $kind): void {
                        $integration->queueEvent($kind, $e);
                    });
                };
                if ($settings->queueTracing) {
                    // The outcome of the running attempt (see Integration::runQueueJob()).
                    $listen('JobExceptionOccurred', 'exception');
                    $listen('JobTimedOut', 'timeout');
                }
                if ($settings->queuePropagate) {
                    // Producer side: traceparent in the job payload, and the
                    // end of the short queue.publish span once the job is
                    // queued (BatchDispatched for a batch's bulk push). The
                    // payload callback is added after every provider booted,
                    // so the app's own callbacks from boot() run first and an
                    // app-written "bugcapsule" key is seen and left alone.
                    $this->app->booted(static function () use ($integration): void {
                        $integration->registerPayloadHook();
                    });
                    $listen('JobQueued', 'queued');
                    $events->listen('Illuminate\\Bus\\Events\\BatchDispatched', static function (object $e) use ($integration): void {
                        $integration->queueEvent('batch', $e);
                    });
                }
            });
        }

        if ($this->app->runningInConsole() && class_exists('Laravel\\Horizon\\Horizon')) {
            $integration->once('horizon', function () use ($integration): void {
                // Laravel Horizon: the command of the process decides its role
                // (Integration::commandStarting()). Without laravel/horizon
                // nothing is registered.
                $this->app->make(Dispatcher::class)->listen('Illuminate\\Console\\Events\\CommandStarting', static function (object $event) use ($integration): void {
                    $integration->commandStarting(property_exists($event, 'command') ? $event->command : null);
                });
            });
        }

        $this->registerDatabase($integration);

        if (\PHP_SAPI !== 'fpm-fcgi' && $settings->octaneEnabled && OctaneLifecycle::available()) {
            $integration->once('octane', function () use ($integration): void {
                // Listeners only fire inside an Octane worker; elsewhere (FPM,
                // artisan, queue:work) they are never called.
                $events = $this->app->make(Dispatcher::class);
                OctaneLifecycle::listen($events, $integration);
                // Octane's Worker::boot() binds its client before the providers run.
                $worker = $this->app->bound(OctaneLifecycle::CLIENT);
                $integration->octaneListening($worker);
                if ($worker) {
                    // No operation can run while the worker boots.
                    $integration->captureWorkerScope();
                }
                $this->app->booted(static function () use ($events, $integration): void {
                    OctaneLifecycle::listenAfterBoot($events, $integration);
                });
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

    /**
     * Database spans: listeners and beforeExecuting callbacks exist only when
     * the package is active, database.enabled is true and the client samples
     * traces (traces_sample_rate > 0). Otherwise nothing is registered and
     * diagnostics()['database']['reason'] says why.
     */
    private function registerDatabase(Integration $integration): void
    {
        $settings = $integration->settings();
        if (!$settings->databaseEnabled) {
            $integration->databaseNotRegistered('database.enabled is false');

            return;
        }
        if (!$integration->isDeferred() && ($integration->client()?->options()->tracesSampleRate ?? 0) <= 0.0) {
            $integration->databaseNotRegistered('traces_sample_rate is 0');

            return;
        }
        if (!$this->app->bound('events') || !class_exists('Illuminate\\Database\\Events\\QueryExecuted')) {
            $integration->databaseNotRegistered('illuminate/database not available');

            return;
        }
        $app = $this->app;
        $integration->once('database', static function () use ($app, $integration, $settings): void {
            $tracer = new QueryTracer($integration, $settings->databaseModels, $settings->databaseRepeatThreshold);
            $integration->setDatabase($tracer);
            $events = $app->make(Dispatcher::class);
            $events->listen('Illuminate\\Database\\Events\\ConnectionEstablished', static function (object $event) use ($tracer): void {
                $tracer->attach($event->connection ?? null);
            });
            $events->listen('Illuminate\\Database\\Events\\QueryExecuted', static function (object $event) use ($tracer): void {
                $tracer->queryExecuted($event);
            });
            $events->listen('Illuminate\\Database\\Events\\TransactionBeginning', static function (object $event) use ($tracer): void {
                $tracer->transactionBegan($event);
            });
            $events->listen('Illuminate\\Database\\Events\\TransactionCommitted', static function (object $event) use ($tracer): void {
                $tracer->transactionEnded($event, 'ok');
            });
            $events->listen('Illuminate\\Database\\Events\\TransactionRolledBack', static function (object $event) use ($tracer): void {
                $tracer->transactionEnded($event, 'aborted');
            });
            // Connections opened before the package booted.
            if ($app->resolved('db')) {
                $db = $app->make('db');
                if (\is_object($db) && method_exists($db, 'getConnections')) {
                    foreach ((array) $db->getConnections() as $connection) {
                        $tracer->attach($connection);
                    }
                }
            }
        });
    }

    /** Artisan tools, console only; never create a client or send anything. */
    private function registerConsoleTools(): void
    {
        $integration = $this->app->make(Integration::class);
        $integration->once('console-tools', function (): void {
            $this->commands([DoctorCommand::class, TestCommand::class]);
            // The commands running in this process (bugcapsule:test runs only top-level).
            $running = new RunningCommands($this->app);
            $this->app->instance(RunningCommands::class, $running);
            $events = $this->app->make(Dispatcher::class);
            $events->listen(CommandStarting::class, static function (CommandStarting $event) use ($running): void {
                $running->starting($event->input);
            });
            $events->listen(CommandFinished::class, static function (CommandFinished $event) use ($running): void {
                $running->finished($event->input);
            });
            $aboutCommand = 'Illuminate\\Foundation\\Console\\AboutCommand';
            if (class_exists($aboutCommand)) {
                $app = $this->app;
                // Lazy: computed only when `about` runs.
                $aboutCommand::add('BugCapsule', static fn (): array => Status::about($app));
            }
        });
    }

    public static function configFile(): string
    {
        return \dirname(__DIR__) . '/config/bugcapsule.php';
    }
}

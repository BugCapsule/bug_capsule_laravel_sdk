<?php

declare(strict_types=1);

namespace BugCapsule\Laravel;

use BugCapsule\BugCapsule;
use BugCapsule\Client;
use BugCapsule\Laravel\Queue\JobTracer;
use BugCapsule\Laravel\Database\QueryTracer;
use BugCapsule\Scope;
use BugCapsule\Tracing\Transaction;
use BugCapsule\Transport\TransportInterface;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;

/**
 * The package's state inside one Laravel application (a container singleton).
 *
 * It creates the BugCapsule client once from config('bugcapsule') and makes it
 * the SDK's default client (so BugCapsule\BugCapsule::captureException() in
 * app code uses it). When the application already created an active default
 * client itself (BugCapsule::init() before the package booted, or after it),
 * the package uses that client and does not replace or close it.
 *
 * Later integrations (Octane, queues, artisan commands, Eloquent) resolve
 * this class and use client(), requestTransaction(), runJob(), flush() and
 * close() instead of creating clients of their own. Octane workers use
 * beginOperation() / endOperation() / stopWorker() (see OctaneLifecycle).
 *
 * Nothing here throws into the host application: a client that cannot be
 * created leaves the package off and says why in diagnostics().
 */
final class Integration
{
    /** Seconds between retries of retained events when nothing new is captured (queue workers). */
    public const RETAINED_RETRY_INTERVAL = 10.0;

    public const FRAMEWORK_TAG = 'laravel';

    /** Tag naming the worker that runs queue jobs when it is not Laravel's own `queue:work` ("horizon"). */
    public const RUNNER_TAG = 'queue.runner';

    /**
     * Laravel Horizon's long-running commands and the role of their process:
     * the worker runs jobs; the others (master, supervisor, the development
     * file watcher) only start and watch processes.
     */
    public const HORIZON_COMMANDS = ['horizon:work' => 'worker', 'horizon' => 'master', 'horizon:supervisor' => 'supervisor', 'horizon:listen' => 'listen'];

    /** Octane operation kinds (see beginOperation()). */
    public const OPERATION_REQUEST = 'request';
    public const OPERATION_TASK = 'task';
    public const OPERATION_TICK = 'tick';

    /**
     * Clients created by this package (any application instance in the
     * process). A default client that is not in here belongs to the app.
     * @var \WeakMap<Client, true>|null
     */
    private static ?\WeakMap $owned = null;

    private ?Settings $settings = null;
    private ?Client $client = null;
    /** 'package' (created here) or 'application' (the app's own default client). */
    private string $clientSource = 'package';
    private bool $initialized = false;
    /** @var list<string> */
    private array $errors = [];
    /** @var list<string> */
    private array $notes = [];
    /** Nesting depth of TraceRequests (a sub-request handled inside a request is not a new request). */
    private int $requestDepth = 0;
    /** An HTTP request went through TraceRequests in this process. */
    private bool $httpSeen = false;
    /** Transaction of the request TraceRequests is handling (null outside requests). */
    private ?Transaction $request = null;
    private string $requestMethod = 'OTHER';
    private bool $requestNamed = false;
    /** null: decide automatically (see flushesOnTerminate()). */
    private ?bool $flushOnTerminate = null;
    /** Nesting depth of runJob(). */
    private int $jobDepth = 0;
    /** Enqueue attempts (core queued + queue_full drops) seen at the last flushPending() attempt; only grows. */
    private int $enqueuedAtFlush = 0;
    /** Monotonic time of the last flushPending() send attempt. */
    private ?float $lastFlushAt = null;
    /** True when the last attempt sent something and left events queued (keep draining). */
    private bool $draining = false;
    private float $retainedRetryInterval = self::RETAINED_RETRY_INTERVAL;
    /** @var \WeakMap<object, true>|null exception handlers that already got the reportable() callback */
    private ?\WeakMap $hookedHandlers = null;
    /** null: queue.worker not resolved yet; false: an app's own worker was left alone. */
    private ?bool $workerDecorated = null;
    /** @var array<string, true> one-time hook registrations (see once()) */
    private array $registered = [];
    /** Transactions queued (core counter + transaction_queue_full drops) at the last flushPending() attempt. */
    private int $txEnqueuedAtFlush = 0;
    /** The last flushPending() send delivered something (or there was none yet). */
    private bool $lastFlushDelivered = true;
    private ?JobTracer $tracer = null;
    /** Role of this process in Horizon (a HORIZON_COMMANDS value), null outside Horizon. */
    private ?string $horizonProcess = null;
    /** True once the process's own (first) artisan command was announced. */
    private bool $commandDecided = false;
    /** @var \WeakReference<Integration>|null the Integration whose payload hook adds the "bugcapsule" key (the last one registered in this process) */
    private static ?\WeakReference $payloadOwner = null;
    /** Database spans (null: not registered, see $databaseReason). */
    private ?QueryTracer $database = null;
    private ?string $databaseReason = null;
    /** Artisan command transactions (created on first use). */
    private ?Console\CommandTransactions $commands = null;
    /** The last flush attempt sent nothing and left events queued (see endOperation()). */
    private bool $stalled = false;
    /** The provider registered the Octane listeners (OctaneLifecycle). */
    private bool $octaneListening = false;
    /** This process is an Octane worker (Octane's client is bound, or an Octane event arrived). */
    private bool $octaneWorker = false;
    private bool $octaneStopped = false;
    /** Kind of the Octane operation running now (OPERATION_*), or null between operations. */
    private ?string $operation = null;
    private int $operations = 0;
    private int $recovered = 0;
    private int $flushesSkipped = 0;
    /** Copy of the worker's scope before its first operation; restored after each one. */
    private ?Scope $workerScope = null;
    private int $workerScopeDepth = 0;
    /** @var \WeakReference<Client>|null the client $workerScope was copied from */
    private ?\WeakReference $workerScopeOf = null;

    private bool $deferred = false;
    /** @var \WeakReference<\Closure>|null The facade owns the only strong reference. */
    private ?\WeakReference $pendingInitializer = null;
    private ?Request $deferredRequest = null;
    private bool $selected = false;
    private ?FpmTimings $timings = null;
    private int $startUs = 0;
    private int $startNs = 0;

    /** @internal For a single, immutable FPM application per PHP lifecycle. */
    public function deferFpm(): bool
    {
        if ($this->initialized || $this->deferred || !class_exists(\BugCapsule\FpmTrace::class)) {
            return false;
        }
        $settings = $this->settings();
        $rate = $settings->coreOptions['tracesSampleRate'] ?? null;
        if (!$settings->enabled || $settings->errors || !$settings->httpEnabled
            || $settings->beforeSend !== null || $settings->beforeSendTransaction !== null
            || $settings->trustedTraceRoutes !== [] || (!\is_float($rate) && !\is_int($rate))
            || !is_finite($rate) || $rate <= 0 || $rate > 1) {
            return false;
        }

        $initialize = function (): ?Client {
            $this->deferred = false;
            $client = $this->init();
            $request = $this->deferredRequest;
            if ($client !== null && $request !== null) {
                try {
                    $method = strtoupper($request->getMethod());
                    $tx = $client->openRequest([
                        'method' => $method,
                        'headers' => ['traceparent' => $request->headers->all('traceparent')],
                        'tags' => ['framework' => self::FRAMEWORK_TAG],
                    ], $this->selected);
                    $this->setRequestTransaction($tx, $method);
                    $this->nameUnmatchedRequest($request);
                } catch (\Throwable) {
                    // A host's route resolver must never replace its response or exception.
                }
            }

            return $client;
        };
        if (!BugCapsule::deferFramework($initialize)) {
            return false;
        }
        $this->pendingInitializer = \WeakReference::create($initialize);

        return $this->deferred = true;
    }

    /** @internal */
    public function isDeferred(): bool
    {
        return $this->deferred;
    }

    /** @internal */
    public function startDeferred(Request $request): void
    {
        $this->deferredRequest = $request;
        $rate = $this->settings()->coreOptions['tracesSampleRate'];
        $this->selected = \BugCapsule\Tracing\Internal\Ids::unit() < $rate;
        if ($this->selected) {
            if ($this->app->bound(FpmTimings::class) && !$this->app->bound(TransportInterface::class)) {
                try {
                    $options = \BugCapsule\Options::resolve($this->settings()->coreOptions, []);
                    if ($options->enabled && !$options->errors && $options->tracesSampleRate > 0) {
                        $this->timings = $this->app->make(FpmTimings::class);
                        $this->startUs = (int) round(microtime(true) * 1e6);
                        $this->startNs = hrtime(true);

                        return;
                    }
                } catch (\Throwable) {
                    $this->timings = null;
                }
            }
            $this->client();
        }
    }

    /** @internal */
    public function endDeferred(?int $status): void
    {
        if ($this->timings !== null && $this->deferred && $this->pendingInitializer?->get() !== null && $this->deferredRequest !== null) {
            $pending = fn (): bool => $this->deferred && $this->pendingInitializer?->get() !== null;
            if ($status === null || !$this->timings->submit($this->deferredRequest, $status, $this->startUs, $this->startNs, $pending)) {
                if ($pending()) {
                    $this->client();
                }
            }
        }
        $this->timings = null;
        $this->deferredRequest = null;
        if ($this->request !== null) {
            $this->setRequestTransaction(null);
            $this->client?->finishRequest($status);
        }
    }

    public function __construct(private readonly Container $app)
    {
    }

    /** Creates the client on first call; later calls return the same one (or null when off). */
    public function init(): ?Client
    {
        if ($this->deferred) {
            return BugCapsule::client();
        }
        if ($this->initialized) {
            return $this->client();
        }
        $this->initialized = true;
        $settings = $this->settings();
        if (!$settings->enabled) {
            return null;
        }
        if ($settings->errors !== []) {
            $this->errors = $settings->errors;

            return null;
        }
        $existing = BugCapsule::client();
        if ($existing !== null && !isset(self::owned()[$existing]) && $existing->diagnostics()['state'] !== 'closed') {
            // The app's own client, active or deliberately disabled
            // (BugCapsule::init(['enabled' => false])): respected as it is.
            return $this->adopt($existing);
        }
        try {
            $options = $settings->coreOptions;
            $options['projectRoot'] = $this->app instanceof Application ? $this->app->basePath() : null;
            if ($this->app->bound(TransportInterface::class)) {
                $options['transport'] = $this->app->make(TransportInterface::class);
            }
            foreach (['beforeSend' => $settings->beforeSend, 'beforeSendTransaction' => $settings->beforeSendTransaction] as $option => $class) {
                if ($class !== null) {
                    $options[$option] = $this->app->make($class);
                }
            }
            // The config file is the only source: an empty environment keeps the
            // core SDK from reading BUGCAPSULE_* itself (config:cache safe).
            // A previous default client of this package (an earlier application
            // instance in the same process) is replaced, as BugCapsule::init() does.
            $client = BugCapsule::init(array_filter($options, static fn (mixed $v): bool => $v !== null), []);
        } catch (\Throwable $e) {
            $this->errors[] = 'client not created (' . (new \ReflectionClass($e))->getShortName() . ')';

            return null;
        }
        self::owned()[$client] = true;
        $client->configureScope(static function (Scope $scope): void {
            $scope->setTag('framework', self::FRAMEWORK_TAG);
        });
        $this->clientSource = 'package';

        return $this->client = $client;
    }

    public function settings(): Settings
    {
        if ($this->settings === null) {
            $config = $this->app->bound('config') ? $this->app->make(ConfigRepository::class)->get('bugcapsule') : null;
            $this->settings = Settings::fromConfig($config);
        }

        return $this->settings;
    }

    /**
     * The client, or null when the package is disabled, a hook class could not
     * be loaded, or after close(). A client the core SDK rejected (missing or
     * invalid key, service or url) is returned in state "disabled": check
     * isActive(). When the app replaced the package's client with its own
     * BugCapsule::init() after boot, the app's client is used from then on.
     */
    public function client(): ?Client
    {
        if ($this->deferred) {
            return BugCapsule::client();
        }
        $c = $this->client;
        if ($c !== null && $this->clientSource === 'package' && !$c->isEnabled()) {
            $default = BugCapsule::client();
            if ($default !== null && $default !== $c && $default->isEnabled() && !isset(self::owned()[$default])) {
                return $this->adopt($default);
            }
        }

        return $c;
    }

    /** 'package' or 'application': who created the client in use. */
    public function clientSource(): string
    {
        return $this->clientSource;
    }

    /** True when events and transactions are captured and sent. */
    public function isActive(): bool
    {
        return $this->client()?->isEnabled() ?? false;
    }

    /**
     * Runs $register once per application, however often the provider is
     * registered or booted. Returns false when it already ran.
     */
    public function once(string $name, callable $register): bool
    {
        if (isset($this->registered[$name])) {
            return false;
        }
        $this->registered[$name] = true;
        $register();

        return true;
    }

    /**
     * True only the first time for this handler instance. Laravel's
     * callAfterResolving() can call the provider's hook twice for the same
     * handler: in console processes Collision rebinds the handler contract
     * to its wrapper, so the hook runs once from the afterResolving listener
     * and once directly, both with the same wrapper. The
     * package's reportable() callback is then added once, and each
     * exception is captured once.
     */
    public function claimExceptionHandler(object $handler): bool
    {
        $this->hookedHandlers ??= new \WeakMap();
        if (isset($this->hookedHandlers[$handler])) {
            return false;
        }
        $this->hookedHandlers[$handler] = true;

        return true;
    }

    /** Reports a throwable that reached Laravel's exception handler. Never throws. */
    public function reportException(\Throwable $e): void
    {
        $client = $this->client();
        if ($client === null) {
            return;
        }
        // A query that threw is no longer running: its span ends now, with
        // an error status (Laravel has no "query failed" event).
        $this->database?->settleAll();
        // The kernel's report of a command's exception fails its transaction.
        $this->commands?->exceptionReported($e);
        try {
            // Inside a queue worker's job (runJob()), the job's own scope is
            // still current here: Laravel reports the job's exception before
            // the worker's runJob() returns. The capsule contract has no
            // console mechanism type: artisan exceptions are "middleware"
            // (caught by the framework's kernel) with data.source "console".
            // Octane tasks and ticks are "job" with data.source "task"/"tick".
            $source = $this->exceptionSource();
            $client->captureException($e, [
                'mechanism' => ['type' => \in_array($source, ['queue', 'task', 'tick'], true) ? 'job' : 'middleware', 'handled' => false, 'data' => ['framework' => self::FRAMEWORK_TAG, 'source' => $source]],
            ]);
        } catch (\Throwable) {
            // Reporting must never change how the application handles the error.
        }
    }

    /**
     * Where an exception reached the handler: "http", "queue" (a worker job),
     * "task" / "tick" (an Octane Swoole task or tick) or "console". Inside an
     * Octane request (also outside the middleware, e.g. reported by Octane's
     * WorkerErrorOccurred listener) it is "http".
     */
    private function exceptionSource(): string
    {
        if ($this->requestDepth > 0) {
            return 'http';
        }
        if ($this->jobDepth > 0) {
            return 'queue';
        }
        if ($this->operation !== null) {
            return $this->operation === self::OPERATION_REQUEST ? 'http' : $this->operation;
        }

        return $this->app instanceof Application && $this->app->runningInConsole() ? 'console' : 'http';
    }

    /** Sends what is queued, within $timeout seconds (default: close_timeout). Never throws. */
    public function flush(?float $timeout = null): bool
    {
        $client = $this->client();
        if ($client === null) {
            return true;
        }
        try {
            return $client->flush($timeout ?? $client->options()->closeTimeout);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Flushes and closes the package's client; the package is off afterwards
     * (requests still work, nothing is captured). An application's own client
     * is only let go, never closed. Safe to call more than once.
     */
    public function close(?float $timeout = null): bool
    {
        if ($this->deferred) {
            if ($this->pendingInitializer?->get() !== null) {
                BugCapsule::close(0.0);
            }
            $this->deferred = false;
            $this->initialized = true;
            $this->timings = null;
            $this->deferredRequest = null;
        }
        $this->commands?->abandon(); // an open command transaction ends first
        $client = $this->client;
        $this->client = null;
        if ($client === null || $this->clientSource === 'application') {
            return true;
        }
        try {
            $ok = $client->close($timeout);
        } catch (\Throwable) {
            $ok = false;
        }
        if (BugCapsule::client() === $client) {
            BugCapsule::close(0.0);
        }

        return $ok;
    }

    // ------------------------------------------------------------ terminate

    /**
     * Extension point (Octane and other long-running servers):
     * true flushes at every terminate, false never, null decides
     * automatically (see flushesOnTerminate()).
     */
    public function setFlushOnTerminate(?bool $flush): void
    {
        $this->flushOnTerminate = $flush;
    }

    /**
     * Whether the terminating callback flushes. Automatic rule: only when
     * PHP runs from the command line AND handled HTTP requests (a long-lived
     * process such as a test runner or an app server). Under PHP-FPM, CGI,
     * php -S / artisan serve, and for artisan commands and queue workers, the
     * core SDK's shutdown hook runs right after terminate and sends what is
     * left within one close_timeout; flushing at terminate too would give a
     * failing receiver a second close_timeout per request.
     * Queue workers flush after each job (runJob()). Octane workers (with
     * the Octane integration on) never flush at terminate: they send after
     * the server released the request (endOperation()).
     */
    public function flushesOnTerminate(): bool
    {
        return $this->flushOnTerminate ?? (!$this->octaneActive() && \in_array(\PHP_SAPI, ['cli', 'phpdbg'], true) && $this->httpSeen);
    }

    /** @internal the provider's terminating callback */
    public function terminating(): void
    {
        if ($this->flushesOnTerminate()) {
            $this->flush();
        }
    }

    // ------------------------------------------------------------ queue jobs

    /**
     * Runs one queue-worker job run in its own isolated scope (core
     * isolated()): tags, user, contexts, breadcrumbs and duplicate detection
     * start fresh and are gone afterwards, also when it throws. Called by
     * IsolatingWorker around Worker::runJob(), which includes Laravel's own
     * report() of the job's exception, so that report is captured (once, by
     * the exception-handler callback) with the job's tags. Then flushes,
     * bounded by close_timeout, so events are sent per job and not at worker
     * exit. Inside an HTTP request it only runs $job.
     *
     * With queue.tracing on, IsolatingWorker calls runQueueJob() instead
     * (attempt transactions, retry metadata), which falls back to this.
     *
     * @template T
     * @param callable(): T $job
     * @return T
     */
    public function runJob(callable $job): mixed
    {
        $client = $this->client();
        if ($client === null || !$client->isEnabled() || $this->requestDepth > 0 || $this->jobDepth > 0) {
            return $job();
        }
        $this->jobDepth++;
        $this->database?->endScope();
        try {
            return $client->isolated(static fn (): mixed => $job());
        } finally {
            $this->database?->endScope();
            $this->jobDepth--;
            $this->flushPending();
        }
    }

    /**
     * Runs one delivery attempt of a queue-worker job (IsolatingWorker:
     * Worker::runJob()) like runJob(), and, with queue.tracing on, as one
     * "queue.process" transaction: name = the job's class, tags
     * queue.connection, queue.name, queue.attempt, queue.max_tries and
     * queue.outcome (ok, released, retry, dead_letter, failed, timeout;
     * cancelled when the process exits inside the job). With
     * queue.propagate on, a valid traceparent written by a producer under
     * the payload key "bugcapsule" is continued (its span is the parent);
     * anything else starts a new trace. Errors reported in the attempt carry
     * its trace and span ids, also when it is not sampled.
     *
     * @param callable(): mixed $run
     */
    public function runQueueJob(object $job, string $connectionName, int $workerMaxTries, callable $run): void
    {
        $client = $this->client();
        $settings = $this->settings();
        if ($client === null || !$client->isEnabled() || $this->requestDepth > 0 || $this->jobDepth > 0 || !$settings->queueTracing) {
            $this->runJob($run);

            return;
        }
        $tracer = $this->tracer();
        // Database scope boundaries (as in runJob()), inside the attempt's
        // transaction: open database spans end before the transaction does.
        $database = $this->database;
        $run = static function () use ($database, $run): mixed {
            $database?->endScope();
            try {
                return $run();
            } finally {
                $database?->endScope();
            }
        };
        $this->jobDepth++;
        try {
            $runner = $this->horizonProcess === 'worker' ? 'horizon' : null;
            $client->isolated(static function (Scope $scope) use ($tracer, $client, $job, $connectionName, $workerMaxTries, $settings, $run, $runner): void {
                $tracer->attempt($client, $scope, $job, $connectionName, $workerMaxTries, $settings->queuePropagate, $run, $runner);
            });
        } finally {
            $this->jobDepth--;
            $this->flushPending();
        }
    }

    /**
     * @internal The provider's queue event listeners: "exception"
     * (JobExceptionOccurred), "timeout" (JobTimedOut), "queued" (JobQueued),
     * "batch" (BatchDispatched).
     * Never throws.
     */
    public function queueEvent(string $kind, object $event): void
    {
        try {
            $tracer = $this->tracer;
            if ($tracer === null) {
                return; // no attempt ran and no payload was written yet
            }
            $job = property_exists($event, 'job') ? $event->job : null;
            match ($kind) {
                'exception' => \is_object($job) ? $tracer->exceptionOccurred($job) : null,
                'timeout' => \is_object($job) ? $tracer->timedOut($job) : null,
                'queued' => $tracer->queued(property_exists($event, 'payload') ? $event->payload : null),
                'batch' => $tracer->batchDispatched(property_exists($event, 'batch') && \is_object($event->batch) && property_exists($event->batch, 'id') ? $event->batch->id : null),
                default => null,
            };
        } catch (\Throwable) {
            // never break the worker or the dispatcher
        }
    }

    /**
     * @internal Adds the package's Queue::createPayloadUsing() callback (the
     * provider, once per application). Only the Integration registered last
     * in the process acts; earlier ones (an older application instance)
     * return nothing. The application's own callbacks are unaffected.
     */
    public function registerPayloadHook(): void
    {
        if (!class_exists(\Illuminate\Queue\Queue::class)) {
            return;
        }
        $owner = \WeakReference::create($this);
        self::$payloadOwner = $owner;
        \Illuminate\Queue\Queue::createPayloadUsing(static function (mixed $connectionName = null, mixed $queue = null, mixed $payload = null) use ($owner): array {
            $integration = $owner->get();
            if ($integration === null || self::$payloadOwner?->get() !== $integration) {
                return [];
            }

            return $integration->queuePayload($connectionName, $queue, $payload);
        });
    }

    /**
     * @internal The payload entry for a job being dispatched (see
     * JobTracer::payload()): [] when the package, queue support or
     * propagation is off, inside the sync driver, or without an active span.
     * Never throws.
     *
     * @return array<string, mixed>
     */
    public function queuePayload(mixed $connectionName, mixed $queue, mixed $payload): array
    {
        try {
            $client = $this->client();
            $settings = $this->settings();
            if ($client === null || !$client->isEnabled() || !$settings->queueEnabled || !$settings->queuePropagate || !\is_array($payload)) {
                return [];
            }

            return $this->tracer()->payload($client, \is_string($connectionName) ? $connectionName : '', \is_string($queue) ? $queue : null, $payload);
        } catch (\Throwable) {
            return [];
        }
    }

    private function tracer(): JobTracer
    {
        return $this->tracer ??= new JobTracer($this->app);
    }

    /**
     * Sends queued events, at most close_timeout per call, outside an HTTP
     * request. Never throws. Used after each job and on the worker's
     * Looping/WorkerStopping events (exceptions Laravel reports outside a
     * job, e.g. a lost queue connection).
     *
     * It sends when (1) a new event was captured since the last attempt
     * (counted from the core's enqueue attempts, including queue_full
     * drops, so a full queue still counts as new), (2) the last attempt made
     * progress and left events queued (draining after recovery), or (3)
     * events are retained and the retry interval (default 10 s) has passed.
     * Otherwise it does nothing: a failing job costs at most one
     * close_timeout in total, and an idle worker with retained events pays
     * at most one close_timeout per retry interval.
     *
     * Transactions (sampled queue attempts) count as new only while the
     * receiver delivers: after a send that delivered nothing they wait for
     * the next new event, the retry interval or the process exit, so a
     * dead receiver does not cost one close_timeout per successful job.
     */
    public function flushPending(): void
    {
        $this->flushQueued(false);
    }

    /**
     * flushPending()'s rule; with $holdAfterFailure (Octane) a failed attempt
     * (nothing sent, events left) also holds back NEW events until the
     * retry interval has passed, so a dead receiver costs a busy worker one
     * close_timeout per interval instead of one per request.
     */
    private function flushQueued(bool $holdAfterFailure): void
    {
        $client = $this->client();
        if ($client === null || $this->requestDepth > 0) {
            return;
        }
        try {
            $diagnostics = $client->diagnostics();
            $d = self::queueCounters($diagnostics);
            $tx = self::transactionsEnqueued($diagnostics);
            $now = hrtime(true) / 1e9;
            if ($d['items'] === 0) {
                $this->enqueuedAtFlush = $d['enqueued'] ?? $this->enqueuedAtFlush;
                $this->txEnqueuedAtFlush = $tx ?? $this->txEnqueuedAtFlush;
                $this->draining = false;
                $this->stalled = false;

                return;
            }
            if ($holdAfterFailure && $this->stalled && $this->lastFlushAt !== null && $now - $this->lastFlushAt < $this->retainedRetryInterval) {
                $this->flushesSkipped++;

                return;
            }
            if (!$this->flushDue($d['enqueued'], $now, $tx)) {
                return;
            }
            $client->flush($client->options()->closeTimeout);
            $after = self::queueCounters($client->diagnostics());
            $this->enqueuedAtFlush = $d['enqueued'] ?? $this->enqueuedAtFlush;
            $this->txEnqueuedAtFlush = $tx ?? $this->txEnqueuedAtFlush;
            $this->lastFlushAt = hrtime(true) / 1e9;
            $progress = $after['sent'] > $d['sent'];
            $this->lastFlushDelivered = $progress || $after['items'] === 0;
            $this->draining = $progress && $after['items'] !== 0;
            $this->stalled = !$progress && $after['items'] !== 0;
        } catch (\Throwable) {
            // never break the worker
        }
    }

    /** The send rule of flushPending() while events are queued (see there). */
    private function flushDue(?int $enqueued, float $now, ?int $txEnqueued = null): bool
    {
        return $enqueued === null
            || $enqueued > $this->enqueuedAtFlush
            || $this->draining
            || $this->lastFlushAt === null
            || $now - $this->lastFlushAt >= $this->retainedRetryInterval
            || ($txEnqueued !== null && $txEnqueued > $this->txEnqueuedAtFlush && $this->lastFlushDelivered);
    }

    /**
     * The parts of the core's diagnostics() the flush rule uses, read
     * defensively (a future core build may change the shape): "items" null
     * = unknown queue size (treated as non-empty), "enqueued" = enqueue
     * attempts so far (counters "queued" + "dropped.queue_full", minus
     * tracing "transactionsQueued" when present: events only; only grows),
     * null when "queued" is missing (then always due: flush rather than
     * stall).
     *
     * @return array{items: ?int, enqueued: ?int, sent: int}
     */
    private static function queueCounters(mixed $diagnostics): array
    {
        $d = \is_array($diagnostics) ? $diagnostics : [];
        $queue = \is_array($d['queue'] ?? null) ? $d['queue'] : [];
        $counters = \is_array($d['counters'] ?? null) ? $d['counters'] : [];
        $dropped = \is_array($counters['dropped'] ?? null) ? $counters['dropped'] : [];
        $full = \is_int($dropped['queue_full'] ?? null) ? $dropped['queue_full'] : 0;
        $tx = self::transactionsEnqueued($diagnostics);
        $txQueued = $tx === null ? 0 : $tx - (\is_int($dropped['transaction_queue_full'] ?? null) ? $dropped['transaction_queue_full'] : 0);

        return [
            'items' => \is_int($queue['items'] ?? null) ? $queue['items'] : null,
            'enqueued' => \is_int($counters['queued'] ?? null) ? max(0, $counters['queued'] - $txQueued) + $full : null,
            'sent' => \is_int($counters['sent'] ?? null) ? $counters['sent'] : 0,
        ];
    }

    /**
     * Transactions handed to the core queue so far (tracing
     * "transactionsQueued" + counters "dropped.transaction_queue_full"), or
     * null when the core does not report them (then transactions count as
     * events, as before).
     */
    private static function transactionsEnqueued(mixed $diagnostics): ?int
    {
        $d = \is_array($diagnostics) ? $diagnostics : [];
        $tracing = \is_array($d['tracing'] ?? null) ? $d['tracing'] : [];
        $tc = \is_array($tracing['counters'] ?? null) ? $tracing['counters'] : [];
        if (!\is_int($tc['transactionsQueued'] ?? null)) {
            return null;
        }
        $counters = \is_array($d['counters'] ?? null) ? $d['counters'] : [];
        $dropped = \is_array($counters['dropped'] ?? null) ? $counters['dropped'] : [];

        return $tc['transactionsQueued'] + (\is_int($dropped['transaction_queue_full'] ?? null) ? $dropped['transaction_queue_full'] : 0);
    }

    /**
     * Extension point: seconds between retries of retained events while
     * nothing new is captured (null: RETAINED_RETRY_INTERVAL). Clamped to
     * 1-3600 s.
     */
    public function setRetainedRetryInterval(?float $seconds): void
    {
        $this->retainedRetryInterval = $seconds === null ? self::RETAINED_RETRY_INTERVAL : min(3600.0, max(1.0, $seconds));
    }

    public function retainedRetryInterval(): float
    {
        return $this->retainedRetryInterval;
    }

    /**
     * Called by the provider when Laravel's "queue.worker" is resolved:
     * $decorated false means an application's own worker class was left
     * alone (no per-job scope, diagnostics()['queue'] false, with a note).
     */
    public function queueWorkerResolved(bool $decorated, string $class = ''): void
    {
        $this->workerDecorated = $decorated;
        if (!$decorated) {
            $note = 'queue.worker is the application\'s own class (' . substr($class, 0, 200) . '), not Illuminate\\Queue\\Worker: jobs get no per-job scope or per-job flush from the package (tags set in a job stay on the worker scope); exceptions are still reported and sent at the next worker loop (Looping), within one close_timeout';
            if (!\in_array($note, $this->notes, true)) {
                $this->notes[] = $note;
            }
        }
    }

    /**
     * @internal The provider's CommandStarting listener (console processes
     * with laravel/horizon installed). The first command announced outside
     * a job and a request (the process's own command, whatever its name)
     * decides the role of the process, once:
     *
     * - `horizon:work`: a worker. It keeps the queue integration (the worker
     *   is the package's IsolatingWorker, as for `queue:work`); attempts and
     *   events are tagged queue.runner=horizon.
     * - `horizon`, `horizon:supervisor`, `horizon:listen`: no jobs run there;
     *   the package lets go of its client (close(), nothing queued yet), so
     *   nothing is captured or sent from these processes.
     * - with queue.horizon off, every Horizon process, workers included.
     *
     * Any other first command (also horizon:status, horizon:terminate, ...)
     * leaves the process outside Horizon; commands it runs later through
     * Artisan::call() (even horizon:work) change nothing. Never throws.
     */
    public function commandStarting(mixed $command): void
    {
        if ($this->commandDecided || $this->jobDepth > 0 || $this->requestDepth > 0) {
            return;
        }
        $this->commandDecided = true;
        if (!\is_string($command) || !isset(self::HORIZON_COMMANDS[$command])) {
            return;
        }
        try {
            $role = self::HORIZON_COMMANDS[$command];
            $this->horizonProcess = $role;
            if ($role === 'worker' && $this->settings()->queueHorizon) {
                $client = $this->client();
                if ($client !== null && $client->isEnabled() && $this->clientSource === 'package') {
                    $client->configureScope(static function (Scope $scope): void {
                        $scope->setTag(self::RUNNER_TAG, 'horizon');
                    });
                }

                return;
            }
            $this->notes[] = $role === 'worker'
                ? 'Horizon worker (horizon:work) with queue.horizon off: the package is off in this process, nothing is captured or sent'
                : 'Horizon ' . $role . ' process (' . $command . '): no jobs run here, the package is off in this process, nothing is captured or sent';
            $this->close(0.0);
        } catch (\Throwable) {
            // never break the command
        }
    }

    /** Role of this process in Laravel Horizon ("worker", "master", "supervisor", "listen"), or null. */
    public function horizonProcess(): ?string
    {
        return $this->horizonProcess;
    }

    /** True while an HTTP request runs through TraceRequests (Artisan::call() from a request is no command transaction). */
    public function inRequest(): bool
    {
        return $this->requestDepth > 0;
    }

    /** @internal The artisan command transactions of this application. */
    public function commandTransactions(): Console\CommandTransactions
    {
        return $this->commands ??= new Console\CommandTransactions($this, $this->app);
    }

    /** True while a queue-worker job runs (inside runJob() or runQueueJob()). */
    public function inJob(): bool
    {
        return $this->jobDepth > 0;
    }

    // ------------------------------------------------------------ Octane

    /** @internal BugCapsuleServiceProvider: the Octane listeners are registered. */
    public function octaneListening(bool $worker): void
    {
        $this->octaneListening = true;
        $this->octaneWorker = $this->octaneWorker || $worker;
    }

    /** @internal OctaneLifecycle (WorkerStarting) */
    public function octaneWorkerStarted(): void
    {
        $this->octaneWorker = true;
    }

    /**
     * Copies the worker's scope, the state endOperation() restores after
     * every operation. Called while the Octane worker boots, before any
     * request, task or tick can run: by the provider when it boots inside
     * Octane's Worker::boot(), and again by a WorkerStarting listener that is
     * registered after the application booted (so it runs after the
     * WorkerStarting listeners of providers and Octane's config, and what
     * they configure counts as worker-wide). Does nothing once an operation
     * has started, so no operation's tags, user, contexts or breadcrumbs can
     * become part of the worker scope. Never throws.
     */
    public function captureWorkerScope(): void
    {
        if ($this->operation !== null || $this->operations > 0) {
            return;
        }
        $client = $this->client();
        if ($client === null || !$client->isEnabled()) {
            return;
        }
        try {
            $this->copyWorkerScope($client);
        } catch (\Throwable) {
            // never break the worker
        }
    }

    private function copyWorkerScope(Client $client): void
    {
        $this->workerScope = clone $client->currentScope();
        $this->workerScopeDepth = $client->scopeDepth();
        $this->workerScopeOf = \WeakReference::create($client);
    }

    /** True when the Octane integration handles this process (listeners registered, Octane worker). */
    public function octaneActive(): bool
    {
        return $this->octaneListening && $this->octaneWorker;
    }

    /** Kind of the Octane operation running now (OPERATION_*), or null. */
    public function currentOperation(): ?string
    {
        return $this->operation;
    }

    /**
     * Starts an Octane operation (RequestReceived, TaskReceived,
     * TickReceived). Never throws.
     *
     * Leftovers of a request that ended outside TraceRequests' finally (a
     * destroyed Fiber or coroutine) are reset first: request and job depth,
     * and the open request transaction, which ends "cancelled" (counted in
     * diagnostics()['octane']['recovered']). An operation that never ended
     * is ended. The worker's scope was copied while the worker booted
     * (captureWorkerScope()); endOperation() restores it, so tags, user, contexts and breadcrumbs set anywhere in
     * an operation (listeners, terminating callbacks, tasks, ticks) are gone
     * afterwards. Inside the HTTP middleware the request has its own isolated
     * scope (TraceRequests), as before.
     */
    public function beginOperation(string $kind): void
    {
        $this->octaneWorker = true;
        if ($this->operation !== null) {
            $this->endOperation();
        }
        $client = $this->client();
        if ($client === null || !$client->isEnabled()) {
            return;
        }
        try {
            if ($this->requestDepth > 0 || $this->jobDepth > 0 || $this->request !== null) {
                $tx = $this->request;
                $this->requestDepth = 0;
                $this->jobDepth = 0;
                $this->setRequestTransaction(null);
                if ($tx !== null) {
                    if (!$tx->isFinished()) {
                        $tx->setStatus('cancelled');
                    }
                    $client->finishRequest(null);
                }
                $this->recovered++;
            }
            if ($this->workerScope === null || $this->workerScopeOf?->get() !== $client) {
                // Last resort only: the copy is normally taken before any
                // operation (captureWorkerScope()). Here it is taken because
                // the app replaced the client after boot (BugCapsule::init())
                // or no Octane boot was seen; RequestReceived listeners that
                // ran before this one may already have changed the scope.
                $this->copyWorkerScope($client);
            }
        } catch (\Throwable) {
            // never break the worker
        }
        $this->operation = \in_array($kind, [self::OPERATION_TASK, self::OPERATION_TICK], true) ? $kind : self::OPERATION_REQUEST;
        $this->operations++;
    }

    /**
     * Ends the Octane operation (OperationReleased: the server no longer
     * holds the request, task or tick, so the response was sent). Restores
     * the worker's scope, then sends queued events within close_timeout
     * (flushPending()'s rule; after a failed attempt nothing is tried again
     * before the retained-retry interval, default 10 s). Never throws.
     */
    public function endOperation(): void
    {
        if ($this->operation === null) {
            return;
        }
        $this->operation = null;
        $client = $this->client();
        if ($client === null) {
            return;
        }
        try {
            if ($this->workerScope !== null && $this->workerScopeOf?->get() === $client && $client->scopeDepth() === $this->workerScopeDepth) {
                self::restoreScope($this->workerScope, $client->currentScope());
            }
        } catch (\Throwable) {
            // never break the worker
        }
        $this->flushQueued(true);
    }

    /**
     * Octane's WorkerStopping (octane:stop, octane:reload, max_requests, a
     * worker restart): ends an open operation, then the package's client
     * sends what is left within one close_timeout and is closed, so the
     * core's shutdown hook has nothing left (no second budget). An
     * application's own client is flushed once, not closed. Runs once.
     */
    public function stopWorker(): void
    {
        if ($this->octaneStopped) {
            return;
        }
        $this->octaneStopped = true;
        $this->operation = null;
        if ($this->client === null) {
            return;
        }
        if ($this->clientSource === 'application') {
            $this->flush();

            return;
        }
        $this->close();
    }

    /** Puts every property of $saved (a clone of the worker scope) back on the live scope. */
    private static function restoreScope(Scope $saved, Scope $live): void
    {
        \Closure::bind(static function (Scope $from, Scope $to): void {
            foreach (get_object_vars($from) as $name => $value) {
                $to->{$name} = $value;
            }
        }, null, Scope::class)($saved, $live);
    }

    // ------------------------------------------------------------ requests

    /** True when the inbound traceparent of $request may be continued (trusted_trace_routes). */
    public function trustsInboundTrace(Request $request): bool
    {
        $patterns = $this->settings()->trustedTraceRoutes;

        return $patterns !== [] && $request->is(...$patterns);
    }

    /**
     * The open request transaction (for spans of later integrations), or null
     * outside a request or when the package is off.
     */
    public function requestTransaction(): ?Transaction
    {
        if ($this->deferredRequest !== null && $this->deferred) {
            $this->client();
        }
        return $this->request;
    }

    /**
     * @internal TraceRequests: at the start (with the transaction) and the end
     * (null, before the transaction is finished) of each request. Both are
     * database scope boundaries: open database spans are closed and per-request
     * database state (repeat counts) is dropped.
     */
    public function setRequestTransaction(?Transaction $tx, string $method = 'OTHER'): void
    {
        $this->database?->endScope();
        $this->request = $tx;
        $this->requestMethod = $method;
        $this->requestNamed = false;
    }

    /**
     * Names the open request transaction after the matched route TEMPLATE
     * ("GET /orders/{id}"). Called on RouteMatched, so the name is right even
     * when the request later dies (timeout, fatal error). The first match
     * wins: a sub-request handled inside the request does not rename it.
     * Never throws.
     */
    public function nameRequestFromRoute(mixed $route): void
    {
        if ($this->request === null || $this->requestNamed || !\is_object($route) || !method_exists($route, 'uri')) {
            return;
        }
        try {
            $uri = $route->uri();
            if (!\is_string($uri)) {
                return;
            }
            $template = '/' . ltrim($uri, '/');
            $this->requestNamed = true;
            $this->request->setName($this->requestMethod . ' ' . $template);
            if ($this->request->sampled) {
                $this->request->setTag('http.route', $template);
            }
        } catch (\Throwable) {
            // naming is best effort
        }
    }

    /** @internal Avoid resolving the route a second time after RouteMatched. */
    public function nameUnmatchedRequest(Request $request): void
    {
        if ($this->request !== null && !$this->requestNamed) {
            $this->nameRequestFromRoute($request->route());
        }
    }

    /** @internal TraceRequests: true when this is the outermost request. */
    public function enterRequest(): bool
    {
        $this->httpSeen = true;

        return ++$this->requestDepth === 1;
    }

    /** @internal */
    public function leaveRequest(): void
    {
        $this->requestDepth = max(0, $this->requestDepth - 1);
    }

    // ------------------------------------------------------------ database

    /** The database span integration, or null when it is not registered (see diagnostics()['database']['reason']). */
    public function database(): ?QueryTracer
    {
        return $this->database;
    }

    /** @internal BugCapsuleServiceProvider */
    public function setDatabase(QueryTracer $tracer): void
    {
        $this->database = $tracer;
        $this->databaseReason = null;
    }

    /** @internal BugCapsuleServiceProvider: why no database listener was registered. */
    public function databaseNotRegistered(string $reason): void
    {
        if ($this->database === null) {
            $this->databaseReason = $reason;
        }
    }

    /**
     * Status for a doctor command or support: states, counters and messages
     * from the core SDK. Never contains the key, the URL or payloads.
     *
     * queueTracing / queuePropagation are the effective state (active, queue
     * support on, the switch on; tracing also needs the package's worker).
     * queueCounters: attempts traced, inbound traces continued / restarted,
     * payloads given a traceparent, payloads that already had the key,
     * payloads whose key a later callback replaced, and attempts ended by a
     * worker timeout. horizon: whether laravel/horizon is installed, the
     * queue.horizon switch (its value, also without Horizon) and the role of
     * this process in Laravel Horizon (see commandStarting()), null outside it.
     *
     * "octane": enabled (config), available (laravel/octane can be loaded),
     * active (effective: the package is active and handles Octane
     * operations), worker (this process is an Octane worker), operation
     * (kind running now), operations / recovered / flushesSkipped counters.
     *
     * @return array{enabled: bool, active: bool, clientSource: string, http: bool, reportExceptions: bool, queue: bool, queueTracing: bool, queuePropagation: bool, queueCounters: array{attempts: int, continued: int, restarted: int, propagated: int, skippedExisting: int, overwritten: int, timedOut: int}, horizon: array{installed: bool, enabled: bool, process: ?string}, console: bool, octane: array{enabled: bool, available: bool, active: bool, worker: bool, operation: ?string, operations: int, recovered: int, flushesSkipped: int}, trustedTraceRoutes: int, flushOnTerminate: bool, database: array{enabled: bool, registered: bool, active: bool, reason: ?string, models: int, repeatThreshold: int, openSpans: int, counters: array<string, int>}, warnings: list<string>, errors: list<string>, notes: list<string>, client: array<string, mixed>|null}
     */
    public function diagnostics(): array
    {
        $s = $this->settings();
        $client = $this->client();
        $active = $client?->isEnabled() ?? false;

        return [
            'enabled' => $s->enabled,
            'active' => $active,
            'clientSource' => $this->clientSource,
            // Effective state: true only while the package is active.
            'http' => $active && $s->httpEnabled,
            'reportExceptions' => $active && $s->reportExceptions,
            'queue' => $active && $s->queueEnabled && $this->workerDecorated !== false,
            'queueTracing' => $active && $s->queueEnabled && $s->queueTracing && $this->workerDecorated !== false,
            'queuePropagation' => $active && $s->queueEnabled && $s->queuePropagate,
            'queueCounters' => $this->tracer?->counters() ?? ['attempts' => 0, 'continued' => 0, 'restarted' => 0, 'propagated' => 0, 'skippedExisting' => 0, 'overwritten' => 0, 'timedOut' => 0],
            'horizon' => ['installed' => class_exists('Laravel\\Horizon\\Horizon'), 'enabled' => $s->queueHorizon, 'process' => $this->horizonProcess],
            // Artisan command transactions (only ever created in the console).
            'console' => $active && $s->consoleEnabled,
            'octane' => [
                'enabled' => $s->octaneEnabled,
                'available' => Octane\OctaneLifecycle::available(),
                'active' => $active && $this->octaneListening,
                'worker' => $this->octaneWorker,
                'operation' => $this->operation,
                'operations' => $this->operations,
                'recovered' => $this->recovered,
                'flushesSkipped' => $this->flushesSkipped,
            ],
            'trustedTraceRoutes' => \count($s->trustedTraceRoutes),
            'flushOnTerminate' => $this->flushesOnTerminate(),
            'database' => [
                'enabled' => $s->databaseEnabled,
                'registered' => $this->database !== null,
                'active' => $this->database !== null && $active,
                'reason' => $this->database !== null ? ($active ? null : 'package inactive') : ($active ? $this->databaseReason : 'package inactive'),
                'models' => \count($s->databaseModels),
                'repeatThreshold' => $s->databaseRepeatThreshold,
                'openSpans' => $this->database?->openSpans() ?? 0,
                'counters' => $this->database?->counters() ?? [],
            ],
            'warnings' => $s->warnings,
            'errors' => $this->errors,
            'notes' => $this->notes,
            'client' => $client?->diagnostics(),
        ];
    }

    private function adopt(Client $client): Client
    {
        $this->clientSource = 'application';
        $note = 'the application created its own BugCapsule client (BugCapsule::init()); the package uses it unchanged and ignores ingest_key, service, environment, release, url, sample rate, close_timeout and hooks from config/bugcapsule.php';
        if (!\in_array($note, $this->notes, true)) {
            $this->notes[] = $note;
        }

        return $this->client = $client;
    }

    /** @return \WeakMap<Client, true> */
    private static function owned(): \WeakMap
    {
        return self::$owned ??= new \WeakMap();
    }
}

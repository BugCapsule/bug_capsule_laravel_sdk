<?php

declare(strict_types=1);

namespace BugCapsule\Laravel;

use BugCapsule\BugCapsule;
use BugCapsule\Client;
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
 * close() instead of creating clients of their own.
 *
 * Nothing here throws into the host application: a client that cannot be
 * created leaves the package off and says why in diagnostics().
 */
final class Integration
{
    /** Seconds between retries of retained events when nothing new is captured (queue workers). */
    public const RETAINED_RETRY_INTERVAL = 10.0;

    public const FRAMEWORK_TAG = 'laravel';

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

    public function __construct(private readonly Container $app)
    {
    }

    /** Creates the client on first call; later calls return the same one (or null when off). */
    public function init(): ?Client
    {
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
     * and once directly, both with the same wrapper (QA-B r4 L1). The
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
        try {
            // Inside a queue worker's job (runJob()), the job's own scope is
            // still current here: Laravel reports the job's exception before
            // the worker's runJob() returns. The capsule contract has no
            // console mechanism type: artisan exceptions are "middleware"
            // (caught by the framework's kernel) with data.source "console".
            $source = $this->exceptionSource();
            $client->captureException($e, [
                'mechanism' => ['type' => $source === 'queue' ? 'job' : 'middleware', 'handled' => false, 'data' => ['framework' => self::FRAMEWORK_TAG, 'source' => $source]],
            ]);
        } catch (\Throwable) {
            // Reporting must never change how the application handles the error.
        }
    }

    /** Where an exception reached the handler: "http", "queue" (a worker job) or "console". */
    private function exceptionSource(): string
    {
        if ($this->requestDepth > 0) {
            return 'http';
        }
        if ($this->jobDepth > 0) {
            return 'queue';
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
     * Extension point (D-php-15 Octane and other long-running servers):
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
     * failing receiver a second close_timeout per request (L10-consumer R1).
     * Queue workers flush after each job (runJob()).
     */
    public function flushesOnTerminate(): bool
    {
        return $this->flushOnTerminate ?? (\in_array(\PHP_SAPI, ['cli', 'phpdbg'], true) && $this->httpSeen);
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
     * Extension point for D-php-16 (attempt transactions, retry metadata).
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
        try {
            return $client->isolated(static fn (): mixed => $job());
        } finally {
            $this->jobDepth--;
            $this->flushPending();
        }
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
     */
    public function flushPending(): void
    {
        $client = $this->client();
        if ($client === null || $this->requestDepth > 0) {
            return;
        }
        try {
            $d = self::queueCounters($client->diagnostics());
            $now = hrtime(true) / 1e9;
            if ($d['items'] === 0) {
                $this->enqueuedAtFlush = $d['enqueued'] ?? $this->enqueuedAtFlush;
                $this->draining = false;

                return;
            }
            if (!$this->flushDue($d['enqueued'], $now)) {
                return;
            }
            $client->flush($client->options()->closeTimeout);
            $after = self::queueCounters($client->diagnostics());
            $this->enqueuedAtFlush = $d['enqueued'] ?? $this->enqueuedAtFlush;
            $this->lastFlushAt = hrtime(true) / 1e9;
            $this->draining = $after['sent'] > $d['sent'] && $after['items'] !== 0;
        } catch (\Throwable) {
            // never break the worker
        }
    }

    /** The send rule of flushPending() while events are queued (see there). */
    private function flushDue(?int $enqueued, float $now): bool
    {
        return $enqueued === null
            || $enqueued > $this->enqueuedAtFlush
            || $this->draining
            || $this->lastFlushAt === null
            || $now - $this->lastFlushAt >= $this->retainedRetryInterval;
    }

    /**
     * The parts of the core's diagnostics() the flush rule uses, read
     * defensively (a future core build may change the shape): "items" null
     * = unknown queue size (treated as non-empty), "enqueued" = enqueue
     * attempts so far (counters "queued" + "dropped.queue_full"; only
     * grows), null when "queued" is missing (then always due: flush rather
     * than stall).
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

        return [
            'items' => \is_int($queue['items'] ?? null) ? $queue['items'] : null,
            'enqueued' => \is_int($counters['queued'] ?? null) ? $counters['queued'] + $full : null,
            'sent' => \is_int($counters['sent'] ?? null) ? $counters['sent'] : 0,
        ];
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

    /** True while a queue-worker job runs (inside runJob()). */
    public function inJob(): bool
    {
        return $this->jobDepth > 0;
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
        return $this->request;
    }

    /** @internal TraceRequests */
    public function setRequestTransaction(?Transaction $tx, string $method = 'OTHER'): void
    {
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
            $this->request->setTag('http.route', $template);
        } catch (\Throwable) {
            // naming is best effort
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

    /**
     * Status for a doctor command or support: states, counters and messages
     * from the core SDK. Never contains the key, the URL or payloads.
     *
     * @return array{enabled: bool, active: bool, clientSource: string, http: bool, reportExceptions: bool, trustedTraceRoutes: int, flushOnTerminate: bool, warnings: list<string>, errors: list<string>, notes: list<string>, client: array<string, mixed>|null}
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
            'trustedTraceRoutes' => \count($s->trustedTraceRoutes),
            'flushOnTerminate' => $this->flushesOnTerminate(),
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

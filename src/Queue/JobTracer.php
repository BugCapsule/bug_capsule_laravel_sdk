<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Queue;

use BugCapsule\Client;
use BugCapsule\Laravel\Integration;
use BugCapsule\Scope;
use BugCapsule\Tracing\Span;
use BugCapsule\Tracing\TraceDecision;
use BugCapsule\Tracing\Transaction;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;

/**
 * Queue tracing state of one application (owned by Integration).
 *
 * Consumer: one "queue.process" transaction per delivery attempt of
 * `queue:work` (attempt()), finished exactly once with the attempt's
 * outcome. Producer: the W3C traceparent of the active span (or of a short
 * "queue.publish" child span when the active transaction is sampled) under
 * the payload key "bugcapsule" (payload()).
 *
 * Only these values are read from a job: the payload's displayName and
 * data.commandName (used only when they look like a PHP class name), the
 * queue name, the attempt number, maxTries and this package's own payload
 * key. Job properties, arguments and the serialized command are never read.
 *
 * Memory is bounded: one current attempt, at most MAX_PENDING open publish
 * spans, a few counters.
 *
 * @internal
 */
final class JobTracer
{
    public const PAYLOAD_KEY = 'bugcapsule';
    public const PAYLOAD_VERSION = 1;
    /** Name of a job whose display name and command name are not class names. */
    public const UNKNOWN_NAME = '<queued job>';
    /** Drivers that run the job in the dispatching process without a worker. */
    public const IN_PROCESS_DRIVERS = ['sync', 'deferred', 'background'];

    private const MAX_PENDING = 64;
    private const MAX_CONNECTIONS = 32;
    /** Longest traceparent value considered (the W3C value is 55 characters; the core accepts at most 512). */
    private const MAX_TRACEPARENT = 512;
    private const CLASS_NAME = '/^\\\\?[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';
    /** A class name with at least one namespace separator ("App\\Mail\\Receipt"). */
    private const NAMESPACED_CLASS = '/^\\\\?[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)+$/D';

    /** The job of the running attempt (null between attempts). */
    private ?object $job = null;
    private ?Transaction $tx = null;
    private bool $exception = false;
    private bool $timedOut = false;
    /** @var array<string, array{span: Span, traceparent: string, batch: ?string}> publish spans waiting for JobQueued (or BatchDispatched), by payload uuid */
    private array $pending = [];
    /** @var array<string, bool> connection name => runs in process (sync driver) */
    private array $inProcess = [];
    /** @var array{attempts: int, continued: int, restarted: int, propagated: int, skippedExisting: int, overwritten: int, timedOut: int} */
    private array $counters = ['attempts' => 0, 'continued' => 0, 'restarted' => 0, 'propagated' => 0, 'skippedExisting' => 0, 'overwritten' => 0, 'timedOut' => 0];

    public function __construct(private readonly Container $app)
    {
    }

    /**
     * Runs one delivery attempt ($run: Worker::runJob()) as the active
     * "queue.process" transaction, inside the isolated scope $scope. The
     * transaction is finished exactly once: here, or earlier by timedOut().
     * $runner (a fixed word, "horizon") is added as the tag queue.runner.
     *
     * @param callable(): mixed $run
     */
    public function attempt(Client $client, Scope $scope, object $job, string $connectionName, int $workerMaxTries, bool $continue, callable $run, ?string $runner = null): void
    {
        $meta = self::describe($job, $connectionName, $workerMaxTries);
        $trace = $continue ? $this->decide($client, $meta['carrier']) : null;
        $tags = ['queue.connection' => $meta['connection'], 'queue.name' => $meta['queue'], 'queue.attempt' => (string) $meta['attempt']];
        if ($meta['maxTries'] > 0) {
            $tags['queue.max_tries'] = (string) $meta['maxTries'];
        }
        if ($runner !== null) {
            $tags[Integration::RUNNER_TAG] = $runner; // "horizon" in a horizon:work worker
        }
        // "cancelled" until the attempt ends: a process that exits inside the
        // job (exit(), a fatal error) sends it so from the shutdown hook.
        $tx = $client->startTransaction(['name' => $meta['name'], 'op' => 'queue.process', 'trace' => $trace, 'tags' => $tags + ['queue.outcome' => 'cancelled', 'framework' => Integration::FRAMEWORK_TAG]]);
        foreach (['queue.job' => $meta['name']] + $tags as $key => $value) {
            $scope->setTag($key, $value); // on events captured in the attempt
        }
        $this->job = $job;
        $this->tx = $tx;
        $this->exception = false;
        $this->timedOut = false;
        $this->counters['attempts']++;
        try {
            $client->withActiveSpan($tx, $run);
        } catch (\Throwable $e) {
            $this->exception = true;
            throw $e;
        } finally {
            $this->finish();
            $this->job = null;
            $this->tx = null;
            $this->pending = [];
        }
    }

    /** JobExceptionOccurred of the running attempt: the attempt failed (it may be retried). */
    public function exceptionOccurred(object $job): void
    {
        if ($this->job !== null && $job === $this->job) {
            $this->exception = true;
        }
    }

    /**
     * JobTimedOut of the running attempt (in the worker's SIGALRM handler):
     * finishes the attempt now, because Laravel then stops the worker
     * (WorkerStopping, where the package flushes, then SIGKILL).
     */
    public function timedOut(object $job): void
    {
        if ($this->job !== null && $job === $this->job && $this->tx !== null && !$this->tx->isFinished()) {
            $this->timedOut = true;
            $this->counters['timedOut']++;
            $this->finish();
        }
    }

    /**
     * The payload entry for a job being dispatched: [] (nothing added) unless
     * a span is active, the connection uses a worker, and the payload has no
     * "bugcapsule" key yet (an app's own key is never overwritten).
     *
     * @param array<array-key, mixed> $payload
     * @return array<string, array{v: int, traceparent: string}>
     */
    public function payload(Client $client, string $connectionName, ?string $queue, array $payload): array
    {
        if (\array_key_exists(self::PAYLOAD_KEY, $payload)) {
            $this->counters['skippedExisting']++;

            return [];
        }
        $span = $client->getActiveSpan();
        if ($span === null || !$span->clientActive() || $this->runsInProcess($connectionName)) {
            return [];
        }
        $parent = $span;
        if ($span->isRecording()) {
            // A sampled trace: a short producer span, the consumer's parent.
            $parent = $span->startChild('queue.publish', self::nameFromPayload($payload), [
                'messaging.system' => 'laravel',
                'messaging.destination.name' => (string) $queue,
                'queue.connection' => $connectionName,
            ]);
            $uuid = $payload['uuid'] ?? null;
            $data = \is_array($payload['data'] ?? null) ? $payload['data'] : [];
            $batch = $data['batchId'] ?? null;
            if (\is_string($uuid) && $uuid !== '' && \strlen($uuid) <= 64) {
                if (\count($this->pending) >= self::MAX_PENDING) {
                    $oldest = array_key_first($this->pending);
                    $this->pending[$oldest]['span']->finish();
                    unset($this->pending[$oldest]);
                }
                // Finished on JobQueued, or on BatchDispatched for a batch's
                // bulk push (which fires no JobQueued).
                $this->pending[$uuid] = ['span' => $parent, 'traceparent' => $parent->toTraceparent(), 'batch' => \is_string($batch) && $batch !== '' ? $batch : null];
            } else {
                $parent->finish();
            }
        }
        $this->counters['propagated']++;

        return [self::PAYLOAD_KEY => ['v' => self::PAYLOAD_VERSION, 'traceparent' => $parent->toTraceparent()]];
    }

    /**
     * JobQueued: finishes the publish span of that payload (matched by its
     * uuid). When a payload callback that ran after the package's replaced
     * the "bugcapsule" value, the payload is counted as "overwritten", not
     * "propagated".
     */
    public function queued(mixed $rawPayload): void
    {
        if ($this->pending === [] || !\is_string($rawPayload)) {
            return;
        }
        // Laravel's payloads start with the uuid; anything else is not ours.
        if (preg_match('/^\{"uuid":"([^"\\\\]{1,64})"/', $rawPayload, $m) !== 1 || !isset($this->pending[$m[1]])) {
            return;
        }
        $entry = $this->pending[$m[1]];
        unset($this->pending[$m[1]]);
        $ours = '"' . self::PAYLOAD_KEY . '":{"v":' . self::PAYLOAD_VERSION . ',"traceparent":"' . $entry['traceparent'] . '"}';
        if (!str_contains($rawPayload, $ours)) {
            $this->counters['propagated'] = max(0, $this->counters['propagated'] - 1);
            $this->counters['overwritten']++;
        }
        $entry['span']->finish();
    }

    /** BatchDispatched: finishes the publish spans of that batch's jobs (a bulk push fires no JobQueued). */
    public function batchDispatched(mixed $batchId): void
    {
        if ($this->pending === [] || !\is_string($batchId) || $batchId === '') {
            return;
        }
        foreach ($this->pending as $uuid => $entry) {
            if ($entry['batch'] === $batchId) {
                $entry['span']->finish();
                unset($this->pending[$uuid]);
            }
        }
    }

    /** @return array{attempts: int, continued: int, restarted: int, propagated: int, skippedExisting: int, overwritten: int, timedOut: int} */
    public function counters(): array
    {
        return $this->counters;
    }

    /** True while an attempt runs. */
    public function inAttempt(): bool
    {
        return $this->job !== null;
    }

    private function finish(): void
    {
        $tx = $this->tx;
        if ($tx === null || $tx->isFinished()) {
            return;
        }
        $outcome = $this->timedOut ? 'timeout' : self::outcome($this->job, $this->exception);
        $tx->setTag('queue.outcome', $outcome);
        $status = match ($outcome) {
            'timeout' => 'deadline_exceeded',
            'retry', 'dead_letter', 'failed' => 'internal_error',
            default => null,
        };
        if ($status !== null) {
            $tx->setStatus($status);
        }
        $tx->finish();
    }

    /**
     * ok: the job ran (it may have deleted itself); released: it released
     * itself without an exception; retry: it threw and Laravel released it
     * for another attempt; dead_letter: Laravel marked it failed (failed()
     * ran, failed_jobs row when a failer is configured); failed: it threw but
     * was neither released nor marked failed.
     */
    private static function outcome(?object $job, bool $exception): string
    {
        if ($job !== null && self::is($job, 'hasFailed')) {
            return 'dead_letter';
        }
        if ($job !== null && self::is($job, 'isReleased')) {
            return $exception ? 'retry' : 'released';
        }

        return $exception ? 'failed' : 'ok';
    }

    private static function is(object $job, string $method): bool
    {
        try {
            return method_exists($job, $method) && $job->{$method}() === true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Continues the producer's trace when the payload carries a valid traceparent of this package. */
    private function decide(Client $client, mixed $carrier): ?TraceDecision
    {
        if ($carrier === null) {
            return null; // no key: a new trace (not counted)
        }
        $value = '';
        if (\is_array($carrier) && ($carrier['v'] ?? null) === self::PAYLOAD_VERSION && \is_string($carrier['traceparent'] ?? null) && \strlen($carrier['traceparent']) <= self::MAX_TRACEPARENT) {
            $value = $carrier['traceparent'];
        }
        // An empty value is "invalid" for the core; the core applies the
        // strict W3C rules (lowercase hex, no zero ids, one value).
        $decision = $client->continueTrace($value, ['trusted' => true]);
        $this->counters[$decision->continued ? 'continued' : 'restarted']++;

        return $decision;
    }

    /**
     * @return array{name: string, connection: string, queue: string, attempt: int, maxTries: int, carrier: mixed}
     */
    private static function describe(object $job, string $connectionName, int $workerMaxTries): array
    {
        $payload = [];
        try {
            $p = method_exists($job, 'payload') ? $job->payload() : null;
            $payload = \is_array($p) ? $p : [];
        } catch (\Throwable) {
        }
        $queue = '';
        $attempt = 1;
        try {
            $q = method_exists($job, 'getQueue') ? $job->getQueue() : null;
            $queue = \is_string($q) ? $q : '';
            $a = method_exists($job, 'attempts') ? $job->attempts() : null;
            $attempt = \is_int($a) ? $a : 1;
        } catch (\Throwable) {
        }
        $maxTries = $payload['maxTries'] ?? null;
        $maxTries = \is_int($maxTries) ? $maxTries : $workerMaxTries;

        return [
            'name' => self::nameFromPayload($payload),
            'connection' => $connectionName,
            'queue' => $queue,
            'attempt' => $attempt,
            'maxTries' => max(0, $maxTries),
            'carrier' => $payload[self::PAYLOAD_KEY] ?? null,
        ];
    }

    /**
     * The job's class name, never free text: the payload's displayName when
     * it is a namespaced class name (for mail, notifications and queued
     * listeners it names the mailable, notification or listener), else
     * data.commandName (the class Laravel serialized; the job object while
     * the payload is being created), else "<queued job>". A displayName
     * without a namespace separator ("alice42", "Order_123456") may be an id
     * or a person's name chosen by the app's displayName(), so it is not
     * used; nothing is autoloaded to check it.
     *
     * @param array<array-key, mixed> $payload
     */
    private static function nameFromPayload(array $payload): string
    {
        $display = $payload['displayName'] ?? null;
        if (\is_string($display) && \strlen($display) <= 200 && preg_match(self::NAMESPACED_CLASS, $display) === 1) {
            return ltrim($display, '\\');
        }
        $data = \is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $command = $data['commandName'] ?? null;
        $command = \is_object($command) ? $command::class : $command;
        if (\is_string($command) && \strlen($command) <= 200 && preg_match(self::CLASS_NAME, $command) === 1) {
            return ltrim($command, '\\');
        }

        return self::UNKNOWN_NAME;
    }

    private function runsInProcess(string $connectionName): bool
    {
        if (!isset($this->inProcess[$connectionName])) {
            if (\count($this->inProcess) >= self::MAX_CONNECTIONS) {
                $this->inProcess = [];
            }
            $driver = null;
            try {
                $config = $this->app->make(ConfigRepository::class);
                $driver = $config->get('queue.connections.' . $connectionName . '.driver');
            } catch (\Throwable) {
            }
            $this->inProcess[$connectionName] = \is_string($driver) && \in_array($driver, self::IN_PROCESS_DRIVERS, true);
        }

        return $this->inProcess[$connectionName];
    }
}

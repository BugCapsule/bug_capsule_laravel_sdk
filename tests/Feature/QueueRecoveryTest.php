<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\ManyReportsJob;
use BugCapsule\Laravel\Tests\Support\Processes;
use BugCapsule\Laravel\Tests\Support\QueueTestCase;
use BugCapsule\Laravel\Tests\Support\TagJob;

/**
 * QA-A r3 R3-1 (adapted from R3RecoveryProbeTest): real HttpTransport to a
 * loopback port that accepts TCP but never answers (receiver down), then
 * the suite's receiver on the same port (receiver back).
 *
 * The outage is a hanging socket, not a refused port (QA-A r4 R4-1): each
 * flush then makes exactly one attempt and uses its whole budget, so the
 * core's attempt count per event stays below its limit (5) and nothing is
 * given up during the outage, whatever the backoff jitter and the load. The worker sends again after
 * recovery, also when the core queue reached its 500-item cap, and
 * retained events are retried on an idle worker every retry interval.
 */
final class QueueRecoveryTest extends QueueTestCase
{
    /** Shortened from the default for the test (the minimum allowed). */
    private const RETRY_INTERVAL = 1.0;

    protected bool $bindMemoryTransport = false;
    private Processes $p;
    private int $port = 0;
    /** @var resource|null the hanging "receiver down" socket (never accepts) */
    private $down = null;

    protected function setUp(): void
    {
        $this->p = new Processes();
        $down = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($down, $errstr);
        $this->down = $down;
        $name = (string) stream_socket_get_name($down, false);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->bugcapsule = ['url' => 'http://127.0.0.1:' . $this->port, 'close_timeout' => 0.5, 'traces_sample_rate' => 0];
        parent::setUp();
        $integration = $this->app->make(Integration::class);
        if (method_exists($integration, 'setRetainedRetryInterval')) { // absent before R5 (fail-first run)
            $integration->setRetainedRetryInterval(self::RETRY_INTERVAL);
        }
    }

    /** Receiver back: the suite's receiver on the same port (answers after $delayMs). */
    private function recover(int $delayMs = 0): void
    {
        if (\is_resource($this->down)) {
            fclose($this->down);
            $this->down = null;
        }
        $this->p->receiver($this->port, $delayMs);
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->down)) {
            fclose($this->down);
        }
        $this->p->cleanup();
        parent::tearDown();
    }

    /** @return list<array<string, mixed>> event payloads the receiver stored */
    private function received(): array
    {
        $events = [];
        foreach ($this->p->received(0, 0.0) as $envelope) {
            foreach ($envelope['items'] as $item) {
                if ($item['type'] === 'event') {
                    $events[] = $item['payload'];
                }
            }
        }

        return $events;
    }

    /** @return list<string> */
    private function receivedTags(): array
    {
        $tags = array_values(array_filter(array_map(static fn (array $e): ?string => $e['tags']['job.tag'] ?? null, $this->received())));
        sort($tags);

        return $tags;
    }

    /** @return array<string, mixed> */
    private function state(string $at): array
    {
        $d = $this->app->make(Integration::class)->client()?->diagnostics() ?? [];
        $events = $this->received();
        $state = ['at' => $at, 'queued' => $d['queue']['items'] ?? null, 'sent' => $d['counters']['sent'] ?? null, 'dropped' => $d['counters']['dropped'] ?? null, 'received' => \count($events), 'uniqueIds' => \count(array_unique(array_column($events, 'eventId')))];
        fwrite(STDERR, '[' . $this->name() . '] ' . json_encode($state) . "\n");

        return $state;
    }

    /**
     * Runs worker passes (`queue:work --stop-when-empty`: Looping and
     * WorkerStopping flushes, no explicit flush) until $done or the deadline.
     * Deterministic: it does not depend on when the core's retry backoff
     * (random) lets a retained event go.
     *
     * @param callable(): bool $done
     * @param (callable(): void)|null $before runs before each pass
     */
    private function workUntil(callable $done, float $seconds = 20.0, ?callable $before = null): bool
    {
        $deadline = microtime(true) + $seconds;
        while (!$done()) {
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(100_000);
            if ($before !== null) {
                $before();
            }
            self::assertSame(0, $this->work());
        }

        return true;
    }

    /** @return array<string, int> */
    private function coreDrops(): array
    {
        $dropped = $this->app->make(Integration::class)->client()?->diagnostics()['counters']['dropped'] ?? [];
        unset($dropped['queue_full'], $dropped['duplicate']);

        return $dropped;
    }

    private function queued(): int
    {
        return $this->app->make(Integration::class)->client()?->diagnostics()['queue']['items'] ?? -1;
    }

    public function testRetainedEventsAreSentAfterRecoveryWithoutANewEvent(): void
    {
        foreach (['d1', 'd2', 'd3'] as $t) {
            TagJob::dispatch($t, true, 1);
        }
        self::assertSame(0, $this->work());
        $down = $this->state('down: 3 failing jobs');
        self::assertGreaterThan(0, $down['queued'], 'retained for retry');

        $this->recover();
        TagJob::dispatch('ok', false, 1);
        self::assertSame(0, $this->work());
        // Successful jobs and idle passes only: the retry interval (1 s here) sends them.
        self::assertTrue($this->workUntil(fn (): bool => $this->queued() === 0), 'retained events left the queue');
        $up = $this->state('up: retained events sent by the worker');
        self::assertSame([], $this->coreDrops(), 'none given up by the core');
        self::assertSame(['d1', 'd2', 'd3'], $this->receivedTags(), 'the retry interval sent the retained events, with no new event');

        foreach (['u1', 'u2'] as $t) {
            TagJob::dispatch($t, true, 1);
        }
        self::assertSame(0, $this->work());
        self::assertTrue($this->workUntil(fn (): bool => $this->queued() === 0));
        $end = $this->state('up: 2 failing jobs');
        self::assertSame(['d1', 'd2', 'd3', 'u1', 'u2'], $this->receivedTags(), 'every event once');
        self::assertSame($end['received'], $end['uniqueIds'], 'no duplicate eventIds');
    }

    public function testWorkerSendsAgainAfterTheQueueReachedItsCap(): void
    {
        ManyReportsJob::dispatch(520);
        self::assertSame(0, $this->work());
        $down = $this->state('down: queue filled');
        self::assertSame(500, $down['queued']);
        self::assertSame(20, $down['dropped']['queue_full'] ?? 0);

        $this->recover();
        // Idle passes until the backlog is gone (retry interval, then draining).
        self::assertTrue($this->workUntil(fn (): bool => $this->queued() === 0), 'the worker drained the backlog');
        $drained = $this->state('up: backlog drained by the worker');
        self::assertSame([], $this->coreDrops(), 'none given up by the core');
        self::assertSame(500, $drained['uniqueIds']);

        foreach (['c1', 'c2', 'c3'] as $t) {
            TagJob::dispatch($t, true, 1);
        }
        self::assertSame(0, $this->work());
        self::assertTrue($this->workUntil(fn (): bool => $this->queued() === 0));
        $up = $this->state('up: 3 failing jobs');
        self::assertSame(20, $up['dropped']['queue_full'] ?? 0, 'no new event lost to queue_full after recovery');
        self::assertSame(['c1', 'c2', 'c3'], $this->receivedTags());
        self::assertSame(503, $up['uniqueIds'], '500 retained + 3 new, all delivered by the worker, each once');
    }

    /**
     * QA-A r4 R4-2: with the retry interval at 3600 s, only the counter rule
     * can start sending again: each new event is refused (queue_full) while
     * the queue is at its cap, and that refusal alone must trigger the flush.
     */
    public function testARefusedEventAloneTriggersTheNextFlushAtTheCap(): void
    {
        $this->app->make(Integration::class)->setRetainedRetryInterval(3600.0);
        ManyReportsJob::dispatch(520);
        self::assertSame(0, $this->work());
        self::assertSame(500, $this->state('down: queue filled')['queued']);

        $this->recover();
        $n = 0;
        $sent = $this->workUntil(fn (): bool => $this->received() !== [], 15.0, static function () use (&$n): void {
            TagJob::dispatch('k' . ++$n, true, 1); // refused: the queue is full
        });
        $s = $this->state('up: after refused job events');
        self::assertTrue($sent, 'a queue_full refusal counts as a new event and starts the flush');
        self::assertGreaterThan(20, $s['dropped']['queue_full'] ?? 0, 'the trigger events were refused at the cap');
    }

    /**
     * QA-A r4 R4-2: with the retry interval at 3600 s and no new events,
     * only draining keeps sending after a flush that made progress. A slow
     * receiver (200 ms per envelope of 20 events) keeps one flush (0.5 s)
     * from sending the whole backlog.
     */
    public function testDrainingContinuesWithoutNewEvents(): void
    {
        $this->app->make(Integration::class)->setRetainedRetryInterval(3600.0);
        ManyReportsJob::dispatch(520);
        self::assertSame(0, $this->work());

        $this->recover(200);
        $n = 0;
        self::assertTrue($this->workUntil(fn (): bool => $this->received() !== [], 15.0, static function () use (&$n): void {
            TagJob::dispatch('t' . ++$n, true, 1);
        }), 'started (counter rule)');
        $first = $this->state('up: first flush');
        self::assertGreaterThan(0, $first['queued'], 'one flush could not send everything');

        // Idle worker: no job, no new event, retry interval 3600 s.
        self::assertSame(0, $this->artisan('queue:work', ['connection' => 'database', '--max-time' => 3, '--sleep' => 0.1, '--timeout' => 0])->run());
        $idle = $this->state('up: after 3 s idle');
        self::assertGreaterThan($first['uniqueIds'], $idle['uniqueIds'], 'draining sent more without a new event');
        self::assertLessThan($first['queued'], $idle['queued']);
    }

    public function testRetryIntervalIsBounded(): void
    {
        $integration = $this->app->make(Integration::class);
        $integration->setRetainedRetryInterval(0.0);
        self::assertSame(1.0, $integration->retainedRetryInterval());
        $integration->setRetainedRetryInterval(1e9);
        self::assertSame(3600.0, $integration->retainedRetryInterval());
        $integration->setRetainedRetryInterval(null);
        self::assertSame(Integration::RETAINED_RETRY_INTERVAL, $integration->retainedRetryInterval());
        self::assertSame(10.0, Integration::RETAINED_RETRY_INTERVAL);
    }
}

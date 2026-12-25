<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature\Octane;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Tests\Support\Octane\OctaneTestCase;
use BugCapsule\Laravel\Tests\Support\Octane\FlakyTransport;

/**
 * What sending costs an Octane worker, measured on the worker's own clock
 * (time from handle() to the end of operationReleased()): with a receiver
 * that accepts TCP and never answers, a dead receiver costs one
 * close_timeout per retry interval, not per request; the response itself is
 * never delayed. WorkerStopping sends once within one close_timeout and the
 * core's shutdown hook has nothing left to do.
 */
final class OctaneFlushTest extends OctaneTestCase
{
    private const CLOSE_TIMEOUT = 0.3;

    /** @var resource|null */
    private static $hanging = null;

    public static function tearDownAfterClass(): void
    {
        if (\is_resource(self::$hanging)) {
            fclose(self::$hanging);
        }
        self::$hanging = null;
    }

    private static function hangingUrl(): string
    {
        if (self::$hanging === null) {
            $s = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
            self::assertIsResource($s, $errstr);
            self::$hanging = $s;
        }

        return 'http://' . stream_socket_get_name(self::$hanging, false);
    }

    /** @return array{0: float, 1: float} [worker seconds for the operation, seconds until the response] */
    private static function timed(callable $op, ?callable $respondedAt = null): array
    {
        $t0 = hrtime(true) / 1e9;
        $op();
        $t1 = hrtime(true) / 1e9;

        return [$t1 - $t0, $respondedAt === null ? 0.0 : $respondedAt() - $t0];
    }

    public function testDeadReceiverCostsOneCloseTimeoutPerRetryIntervalNotPerRequest(): void
    {
        $w = $this->worker(['url' => self::hangingUrl(), 'close_timeout' => self::CLOSE_TIMEOUT], memory: false);
        $costs = [];
        $responses = [];
        for ($i = 0; $i < 10; $i++) {
            [$cost, $responded] = self::timed(
                static fn () => $w->request('GET', '/boom'),
                static fn (): float => $w->client->responses[array_key_last($w->client->responses)]['at'],
            );
            $costs[] = $cost;
            $responses[] = $responded;
        }

        self::assertGreaterThan(self::CLOSE_TIMEOUT * 0.7, $costs[0], 'the first failing send waits (proves the receiver hangs)');
        self::assertLessThan(self::CLOSE_TIMEOUT + 0.35, $costs[0]);
        self::assertLessThan(1.2, array_sum($costs), 'ten requests: ' . json_encode($costs));
        foreach (\array_slice($costs, 1) as $k => $c) {
            self::assertLessThan(0.15, $c, 'request ' . ($k + 1) . ' pays nothing within the retry interval');
        }
        foreach ($responses as $k => $r) {
            self::assertLessThan(0.25, $r, 'response ' . $k . ' is handed to the server before any send');
        }
        $d = self::integration($w)->diagnostics()['octane'];
        self::assertSame(9, $d['flushesSkipped']);
        self::assertGreaterThan(0, self::queuedItems($w), 'kept in memory for a later retry');
    }

    public function testRetainedEventsAreRetriedAfterTheIntervalAndDrainedWhenTheReceiverIsBack(): void
    {
        $flaky = new FlakyTransport($this->memory);
        $w = $this->worker([], $flaky);
        self::integration($w)->setRetainedRetryInterval(1.0);
        $flaky->down = true;

        $w->request('GET', '/boom');
        $attempts = $flaky->attempts;
        self::assertGreaterThan(0, $attempts);
        $w->request('GET', '/boom');
        self::assertSame($attempts, $flaky->attempts, 'after a failed attempt, nothing until the interval passed');
        $flaky->down = false;
        $w->request('GET', '/ok');
        self::assertSame([], $this->events(), 'still within the interval');

        usleep(1_100_000);
        $w->request('GET', '/ok');

        self::assertCount(2, $this->events(), 'retried after the interval: both events, same ids');
        self::assertSame(0, self::queuedItems($w));
    }

    public function testWorkerStoppingSendsOnceAndLeavesNothingForTheShutdownHook(): void
    {
        $w = $this->worker(['url' => self::hangingUrl(), 'close_timeout' => self::CLOSE_TIMEOUT], memory: false);
        $w->request('GET', '/boom'); // first failing send
        $w->request('GET', '/boom'); // retained (within the retry interval)
        $client = self::integration($w)->client();
        self::assertNotNull($client);

        [$stop] = self::timed(static fn () => $w->stop());
        [$again] = self::timed(static fn () => $w->stop());
        [$hook] = self::timed(static fn () => $client->shutdownFlush());

        self::assertLessThan(self::CLOSE_TIMEOUT + 0.35, $stop, 'one close_timeout at WorkerStopping');
        self::assertLessThan(0.05, $again, 'a second WorkerStopping does nothing');
        self::assertLessThan(0.05, $hook, 'the core shutdown hook gets no second budget');
        self::assertSame('closed', $client->diagnostics()['state']);
    }

    /**
     * An application's own client (BugCapsule::init() before the package
     * boots) is flushed at WorkerStopping and never closed (it is not the
     * package's). With a receiver that never answers, what is left stays
     * queued for the core's shutdown hook, which spends 0 to 1 close_timeout
     * on it (0 while the core's retry backoff for those events has not
     * expired): at most two close_timeouts at worker stop in total, each
     * bounded. Only upper bounds are timed; the rest is queue state.
     */
    public function testApplicationOwnedClientAtWorkerStoppingIsFlushedNotClosed(): void
    {
        $url = self::hangingUrl();
        $w = $this->worker(configure: static function () use ($url): void {
            BugCapsule::init(['ingestKey' => 'test-ingest-key-not-real-0002', 'service' => 'app-owned', 'url' => $url, 'tracesSampleRate' => 0.0, 'closeTimeout' => self::CLOSE_TIMEOUT], []);
        }, memory: false);
        $integration = self::integration($w);
        self::assertSame('application', $integration->clientSource());
        $w->request('GET', '/boom'); // the send fails (the receiver never answers)
        $w->request('GET', '/boom'); // held back by the package (retry interval)
        $client = $integration->client();
        self::assertNotNull($client);
        self::assertSame(2, $client->diagnostics()['queue']['items'], 'both events queued before the stop');

        [$stop] = self::timed(static fn () => $w->stop());
        $afterStop = $client->diagnostics();
        [$hook] = self::timed(static fn () => $client->shutdownFlush());
        $afterHook = $client->diagnostics();

        self::assertSame('active', $afterStop['state'], 'not closed by the package');
        self::assertSame($client, BugCapsule::client(), 'still the default client');
        self::assertSame(2, $afterStop['queue']['items'], 'nothing could be sent: left for the core\'s shutdown hook');
        self::assertSame(0, $afterHook['counters']['sent'] ?? 0, 'the receiver never answered');
        self::assertLessThan(self::CLOSE_TIMEOUT + 0.35, $stop, 'the package flushes the app\'s client once, bounded');
        self::assertLessThan(self::CLOSE_TIMEOUT + 0.35, $hook, 'the core hook: 0 to 1 close_timeout');
        self::assertLessThan(2 * self::CLOSE_TIMEOUT + 0.5, $stop + $hook, 'at most two bounded budgets at worker stop');
    }

    /**
     * Companion of the test above, with a receiver that accepts: what an
     * application's own client still has queued at WorkerStopping is sent
     * by the package's flush (the queue is empty afterwards), and the client
     * stays open and the default.
     */
    public function testApplicationOwnedClientIsFlushedAtWorkerStopping(): void
    {
        $memory = $this->memory;
        $w = $this->worker(configure: static function () use ($memory): void {
            BugCapsule::init(['ingestKey' => 'test-ingest-key-not-real-0002', 'service' => 'app-owned', 'url' => 'http://127.0.0.1:9', 'transport' => $memory, 'tracesSampleRate' => 0.0, 'closeTimeout' => self::CLOSE_TIMEOUT], []);
        });
        $integration = self::integration($w);
        self::assertSame('application', $integration->clientSource());
        $w->request('GET', '/ok');
        $client = $integration->client();
        self::assertNotNull($client);
        // Captured between operations: no operation ends after it, so only
        // WorkerStopping can send it.
        $client->captureMessage('queued before the stop');
        $client->captureMessage('queued before the stop, second');
        self::assertSame(2, $client->diagnostics()['queue']['items']);
        self::assertSame(0, $memory->sendCount());

        $w->stop();

        $d = $client->diagnostics();
        self::assertSame(0, $d['queue']['items'], 'sent at WorkerStopping');
        self::assertGreaterThan(0, $d['counters']['sent'] ?? 0);
        self::assertCount(2, $this->events());
        self::assertSame('active', $d['state'], 'not closed by the package');
        self::assertSame($client, BugCapsule::client(), 'still the default client');
    }

    public function testWorkerStoppingSendsWhatTasksLeftQueued(): void
    {
        $w = $this->worker();
        self::integration($w)->setFlushOnTerminate(false);
        $w->task(static function (): int {
            BugCapsule::captureMessage('from a task');

            return 1;
        });
        $w->stop();

        self::assertCount(1, $this->events());
        self::assertSame('closed', self::integration($w)->diagnostics()['client']['state'] ?? 'closed');
    }

    public function testHealthyReceiverSendsEveryRequest(): void
    {
        $w = $this->worker();
        for ($i = 0; $i < 20; $i++) {
            $w->request('GET', $i % 2 === 0 ? '/boom' : '/ok');
        }

        self::assertCount(10, $this->events());
        self::assertCount(20, $this->transactions());
        self::assertSame(20, $this->memory->sendCount(), 'one send per request, never two');
        self::assertSame(0, self::integration($w)->diagnostics()['octane']['flushesSkipped']);
    }
}

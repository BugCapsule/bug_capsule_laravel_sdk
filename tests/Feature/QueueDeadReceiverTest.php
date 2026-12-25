<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\QueueTestCase;
use BugCapsule\Laravel\Tests\Support\TagJob;
use Illuminate\Support\Facades\Event;

/**
 * QA-A r2 R2-1 (adapted from R2DeadReceiverProbe): `queue:work` with a
 * loopback receiver that accepts TCP but never answers, close_timeout 0.5.
 * A failing job costs at most one close_timeout in total (job flush and the
 * following Looping/WorkerStopping flushes share it), and an idle worker
 * does not pay for retained events on every loop.
 */
class QueueDeadReceiverTest extends QueueTestCase
{
    protected const CLOSE_TIMEOUT = 0.5;

    protected bool $bindMemoryTransport = false;
    /** @var resource|null never accepted: connects, then no answer */
    private static $server = null;
    private static string $url = '';

    protected function defineEnvironment($app): void
    {
        if (self::$server === null) {
            $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
            self::assertIsResource($server, $errstr);
            self::$server = $server;
            self::$url = 'http://' . stream_socket_get_name($server, false);
        }
        $this->bugcapsule = ['url' => self::$url, 'close_timeout' => self::CLOSE_TIMEOUT];
        parent::defineEnvironment($app);
    }

    /** @return array<string, list<float>> seconds since $t0 per worker event */
    private function marks(int $t0): \ArrayObject
    {
        /** @var \ArrayObject<string, list<float>> $marks */
        $marks = new \ArrayObject();
        foreach (['JobProcessing', 'JobFailed', 'Looping', 'WorkerStopping'] as $ev) {
            Event::listen('Illuminate\\Queue\\Events\\' . $ev, static function () use ($marks, $ev, $t0): void {
                $list = $marks[$ev] ?? [];
                $list[] = (hrtime(true) - $t0) / 1e9;
                $marks[$ev] = $list;
            });
        }

        return $marks;
    }

    public function testThreeFailingJobsCostAtMostOneCloseTimeoutEach(): void
    {
        foreach (['a', 'b', 'c'] as $t) {
            TagJob::dispatch($t, true, 1);
        }
        $t0 = hrtime(true);
        $marks = $this->marks($t0);
        self::assertSame(0, $this->work());
        $seconds = (hrtime(true) - $t0) / 1e9;
        fwrite(STDERR, \sprintf("[%s] 3 failing jobs: %.3f s; WorkerStopping@%.3f\n", static::class, $seconds, $marks['WorkerStopping'][0] ?? -1));

        self::assertCount(3, $marks['JobFailed'] ?? []);
        if (!$this->withProvider) {
            self::assertLessThan(0.5, $seconds);

            return;
        }
        // 3 × 0.5 s + 0.5 s scheduling margin (machine load 6-11); R3 measured 3.02 s.
        self::assertLessThan(3 * self::CLOSE_TIMEOUT + 0.5, $seconds, 'at most one close_timeout per failing job, stop included');
        self::assertGreaterThan(3 * self::CLOSE_TIMEOUT * 0.7, $seconds, 'each job\'s flush really waited for the receiver');
    }

    public function testAnIdleWorkerDoesNotPayPerLoop(): void
    {
        TagJob::dispatch('idle', true, 1);
        $t0 = hrtime(true);
        $marks = $this->marks($t0);
        self::assertSame(0, $this->artisan('queue:work', ['connection' => 'database', '--max-time' => 2, '--sleep' => 0.1, '--timeout' => 0])->run());
        $seconds = (hrtime(true) - $t0) / 1e9;
        $failedAt = $marks['JobFailed'][0] ?? 0.0;
        $idleLoops = \count(array_filter($marks['Looping'] ?? [], static fn (float $t): bool => $t > $failedAt));
        fwrite(STDERR, \sprintf("[%s] idle worker: %d loops after the failed job, %.3f s total\n", static::class, $idleLoops, $seconds));

        // 2 s of 0.1 s sleeps is ~15-20 loops; paying 0.5 s per loop gives ~3.
        self::assertGreaterThanOrEqual(8, $idleLoops, 'idle loops do not re-send retained events with a fresh budget');
        self::assertLessThan(2.0 + self::CLOSE_TIMEOUT + 0.6, $seconds, 'max-time plus at most one close_timeout');
    }

    /** QA-A r3 R3-1: retained events are retried on an idle worker, at most one close_timeout per retry interval. */
    public function testIdleRetriesOfRetainedEventsAreSpacedByTheRetryInterval(): void
    {
        if (!$this->withProvider) {
            self::assertTrue(true);

            return;
        }
        $this->app->make(\BugCapsule\Laravel\Integration::class)->setRetainedRetryInterval(1.0);
        TagJob::dispatch('idle-retry', true, 1);
        $t0 = hrtime(true);
        $marks = $this->marks($t0);
        self::assertSame(0, $this->artisan('queue:work', ['connection' => 'database', '--max-time' => 3, '--sleep' => 0.1, '--timeout' => 0])->run());
        $seconds = (hrtime(true) - $t0) / 1e9;
        $failedAt = $marks['JobFailed'][0] ?? 0.0;
        $loops = array_values(array_filter($marks['Looping'] ?? [], static fn (float $t): bool => $t > $failedAt));
        $slow = 0;
        for ($i = 1, $n = \count($loops); $i < $n; $i++) {
            if ($loops[$i] - $loops[$i - 1] > 0.1 + self::CLOSE_TIMEOUT * 0.7) {
                $slow++; // a loop that waited for a retry
            }
        }
        fwrite(STDERR, \sprintf("[%s] idle retries, interval 1 s: %d loops, %d slow (retries), %.3f s total\n", static::class, \count($loops), $slow, $seconds));

        self::assertGreaterThanOrEqual(1, $slow, 'retained events are retried while idle');
        self::assertLessThanOrEqual(3, $slow, 'at most one retry per interval (1 s) in ~2.5 s idle');
        self::assertGreaterThanOrEqual(8, \count($loops), 'the other idle loops pay nothing');
        self::assertLessThan(3.0 + self::CLOSE_TIMEOUT + 0.6, $seconds);
    }
}

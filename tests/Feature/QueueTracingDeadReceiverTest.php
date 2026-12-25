<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\ProbeJob;
use BugCapsule\Laravel\Tests\Support\QueueTracingTestCase;

/**
 * Sampled attempt transactions with a receiver that accepts TCP and never
 * answers (close_timeout 0.5): successful jobs do not pay one
 * close_timeout each. Transactions alone are sent per job only while the
 * receiver answers; after a failed attempt they wait for the next error
 * event, the retry interval or the worker's exit.
 */
final class QueueTracingDeadReceiverTest extends QueueTracingTestCase
{
    private const CLOSE_TIMEOUT = 0.5;

    protected bool $bindMemoryTransport = false;
    /** @var resource|null */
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
        $this->bugcapsule = ['url' => self::$url, 'close_timeout' => self::CLOSE_TIMEOUT, 'traces_sample_rate' => 1.0];
        parent::defineEnvironment($app);
    }

    public function testTenSuccessfulJobsCostAtMostOneCloseTimeout(): void
    {
        for ($i = 0; $i < 10; $i++) {
            ProbeJob::dispatch('ok');
        }
        $t0 = hrtime(true);
        self::assertSame(0, $this->work());
        $seconds = (hrtime(true) - $t0) / 1e9;
        fwrite(STDERR, \sprintf("[%s] 10 sampled successful jobs, dead receiver: %.3f s\n", static::class, $seconds));
        self::assertLessThan(2 * self::CLOSE_TIMEOUT + 0.5, $seconds, 'not one close_timeout per job (10 × 0.5 s)');
        $d = $this->integration()->client()?->diagnostics();
        self::assertSame(10, $d['tracing']['counters']['transactionsQueued'] ?? null);
        self::assertSame(10, $this->integration()->diagnostics()['queueCounters']['attempts']);
    }

    public function testAFailingJobStillCostsOneCloseTimeout(): void
    {
        ProbeJob::dispatch('ok');
        ProbeJob::dispatch('fail');
        ProbeJob::dispatch('ok');
        $t0 = hrtime(true);
        self::assertSame(0, $this->work());
        $seconds = (hrtime(true) - $t0) / 1e9;
        fwrite(STDERR, \sprintf("[%s] ok, fail, ok, dead receiver: %.3f s\n", static::class, $seconds));
        self::assertLessThan(2 * self::CLOSE_TIMEOUT + 0.5, $seconds);
        self::assertGreaterThan(self::CLOSE_TIMEOUT * 0.7, $seconds, 'the failing job\'s event was really attempted');
    }
}

<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\CountingTransport;
use BugCapsule\Laravel\Tests\Support\QueueTestCase;
use BugCapsule\Laravel\Tests\Support\TagJob;

/** 600 jobs through one worker process (every fifth fails): bounded memory. */
final class QueueLongRunTest extends QueueTestCase
{
    protected function setUp(): void
    {
        $this->counting = new CountingTransport(); // keeps no envelopes
        parent::setUp();
    }

    public function testSixHundredJobsKeepMemoryBounded(): void
    {
        $client = $this->app->make(Integration::class)->client();
        self::assertNotNull($client);
        $counting = $this->counting;
        self::assertNotNull($counting);

        $run = function (int $from, int $n): void {
            for ($i = $from; $i < $from + $n; $i++) {
                TagJob::dispatch('job-' . $i, $i % 5 === 0);
            }
            self::assertSame(0, $this->work());
        };
        $run(0, 100); // warm-up
        gc_collect_cycles();
        $m1 = memory_get_usage();
        $run(100, 250);
        gc_collect_cycles();
        $m2 = memory_get_usage();
        $run(350, 250);
        gc_collect_cycles();
        $m3 = memory_get_usage();

        self::assertSame(120, $counting->events, 'every failed job sent');
        self::assertSame(0, $client->diagnostics()['queue']['items'], 'nothing left queued in the SDK');
        self::assertSame(1, $client->scopeDepth(), 'scope stack back to base');
        fwrite(STDERR, \sprintf("[queue 600 jobs] memory after 100/350/600 jobs: %d / %d / %d bytes\n", $m1, $m2, $m3));
        // Laravel keeps a little per job (failed_jobs rows in SQLite memory):
        // the second 250 jobs may not grow more than the first 250 plus 512 KiB.
        self::assertLessThan(4 * 1024 * 1024, $m3 - $m2);
        self::assertLessThan(($m2 - $m1) + 512 * 1024, $m3 - $m2);
    }
}

<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\QueueTestCase;
use BugCapsule\Laravel\Tests\Support\TagJob;

/** QueueLongRunTest without the package: Laravel's own memory growth per job, for comparison. */
final class QueueLongRunBaselineTest extends QueueTestCase
{
    protected bool $withProvider = false;

    public function testSixHundredJobsWithoutThePackage(): void
    {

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

        fwrite(STDERR, \sprintf("[queue 600 jobs, no package] memory after 100/350/600 jobs: %d / %d / %d bytes\n", $m1, $m2, $m3));
        // Laravel keeps a little per job (failed_jobs rows in SQLite memory):
        // the second 250 jobs may not grow more than the first 250 plus 512 KiB.
        self::assertLessThan(4 * 1024 * 1024, $m3 - $m2);
        self::assertLessThan(($m2 - $m1) + 512 * 1024, $m3 - $m2);
    }
}

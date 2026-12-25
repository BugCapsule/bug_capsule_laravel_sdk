<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Fixture job: report()s $n distinct exceptions (e.g. a batch import), then succeeds. */
final class ManyReportsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public int $n)
    {
    }

    public function handle(): void
    {
        for ($i = 0; $i < $this->n; $i++) {
            report(new FixtureException('bulk ' . $i));
        }
    }
}

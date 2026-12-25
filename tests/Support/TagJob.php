<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use BugCapsule\BugCapsule;
use BugCapsule\Scope;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Fixture job: sets a scope tag (unless empty), optionally throws. */
final class TagJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $backoff = 0;

    public function __construct(public string $tag, public bool $fail = false, public int $tries = 1)
    {
    }

    public function handle(): void
    {
        if ($this->tag !== '') {
            BugCapsule::configureScope(function (Scope $scope): void {
                $scope->setTag('job.tag', $this->tag);
            });
        }
        if ($this->fail) {
            throw new FixtureException('job failed ' . Routes::CANARY);
        }
    }
}

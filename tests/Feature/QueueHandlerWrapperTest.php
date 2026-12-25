<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\CollisionLikeServiceProvider;
use BugCapsule\Laravel\Tests\Support\CountsPackageCallbacks;
use BugCapsule\Laravel\Tests\Support\QueueTestCase;
use BugCapsule\Laravel\Tests\Support\TagJob;
use Illuminate\Contracts\Debug\ExceptionHandler;

/** QA-B r4 L1 on `queue:work`: one event per failing job, dropped.duplicate stays 0. */
final class QueueHandlerWrapperTest extends QueueTestCase
{
    use CountsPackageCallbacks;

    protected function getPackageProviders($app): array
    {
        return [CollisionLikeServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    public function testFailingJobsAreCapturedOnceBehindCollision(): void
    {
        self::assertSame(1, $this->packageCallbacks($this->app->make(ExceptionHandler::class)));
        foreach (['w1', 'w2', 'w3'] as $t) {
            TagJob::dispatch($t, true, 1);
        }
        self::assertSame(0, $this->work());
        self::assertSame(['w1', 'w2', 'w3'], array_map(static fn (array $e): string => $e['tags']['job.tag'], $this->events()));
        self::assertSame(0, $this->app->make(Integration::class)->client()?->diagnostics()['counters']['dropped']['duplicate'] ?? 0);
    }
}

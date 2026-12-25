<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Queue\IsolatingWorker;
use BugCapsule\Laravel\Tests\Support\QueueTestCase;

/** queue.enabled = false: Laravel's own queue worker, no per-job flush. */
final class QueueDisabledTest extends QueueTestCase
{
    protected array $bugcapsule = ['queue' => ['enabled' => false]];

    public function testQueueSupportCanBeTurnedOff(): void
    {
        self::assertNotInstanceOf(IsolatingWorker::class, $this->app->make('queue.worker'));
        self::assertSame(self::RETRY_EXPECTED, $this->retryScenario());
        self::assertSame(0, $this->memory->sendCount(), 'no per-job flush (sent at process exit)');
    }
}

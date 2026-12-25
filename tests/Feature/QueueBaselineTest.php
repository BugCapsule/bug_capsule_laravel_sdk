<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Queue\IsolatingWorker;
use BugCapsule\Laravel\Tests\Support\QueueTestCase;

/** The same worker scenarios without the package (baseline). */
final class QueueBaselineTest extends QueueTestCase
{
    protected bool $withProvider = false;

    public function testRetrySemanticsWithoutThePackage(): void
    {
        self::assertNotInstanceOf(IsolatingWorker::class, $this->app->make('queue.worker'));
        self::assertSame(self::RETRY_EXPECTED, $this->retryScenario());
        self::assertSame(0, $this->memory->sendCount());
    }
}

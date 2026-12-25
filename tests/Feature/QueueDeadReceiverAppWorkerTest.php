<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\AppOwnWorker;

/**
 * QueueDeadReceiverTest with an app's own worker class (QA-B r2): no
 * per-job flush, the Looping flush sends before the next job, bounded the
 * same way (one close_timeout per failing job, none per idle loop).
 */
final class QueueDeadReceiverAppWorkerTest extends QueueDeadReceiverTest
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        AppOwnWorker::bindIn($app);
    }
}

<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

/** QueueDeadReceiverTest without the package. */
final class QueueDeadReceiverBaselineTest extends QueueDeadReceiverTest
{
    protected bool $withProvider = false;
}

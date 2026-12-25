<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

/** QueueReportingTest without the package: Laravel's own behaviour. */
final class QueueReportingBaselineTest extends QueueReportingTest
{
    protected bool $withProvider = false;
}

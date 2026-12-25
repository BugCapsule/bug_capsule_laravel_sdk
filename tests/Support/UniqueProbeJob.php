<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use Illuminate\Contracts\Queue\ShouldBeUnique;

/** A unique ProbeJob (Laravel's unique lock in the cache store). */
final class UniqueProbeJob extends ProbeJob implements ShouldBeUnique
{
    public function uniqueId(): string
    {
        return 'probe-unique';
    }
}

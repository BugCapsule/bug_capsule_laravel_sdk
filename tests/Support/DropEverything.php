<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

/** before_send hook that drops every event. */
final class DropEverything
{
    /** @param array<string, mixed> $event */
    public function __invoke(array $event): ?array
    {
        return null;
    }
}

<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Console;

/** The synthetic error sent by `php artisan bugcapsule:test` (fixed type and message). */
final class TestEvent extends \RuntimeException
{
    public const MESSAGE = 'BugCapsule test event (bugcapsule:test)';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}

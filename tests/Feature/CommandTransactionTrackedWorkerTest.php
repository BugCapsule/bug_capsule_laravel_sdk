<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

/** Same as CommandTransactionQueueTest with nothing excluded: only queue:work itself is a transaction. */
final class CommandTransactionTrackedWorkerTest extends CommandTransactionQueueTest
{
    /** @var array<string, mixed> */
    protected array $bugcapsule = ['console' => ['enabled' => true, 'exclude' => []]];

    protected function expectedNames(): array
    {
        return ['queue:work'];
    }
}

<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support\Octane;

use BugCapsule\Transport\Envelope;
use BugCapsule\Transport\InMemoryTransport;
use BugCapsule\Transport\TransportInterface;
use BugCapsule\Transport\TransportResult;

/** Answers "retry every item later" while $down (a receiver that is temporarily away). */
final class FlakyTransport implements TransportInterface
{
    public bool $down = false;
    public int $attempts = 0;

    public function __construct(public readonly InMemoryTransport $inner)
    {
    }

    public function send(Envelope $envelope, float $timeout): TransportResult
    {
        $this->attempts++;
        if ($this->down) {
            return TransportResult::outcome(0, [], range(0, $envelope->count() - 1), 0.0, 1, null, 'network');
        }

        return $this->inner->send($envelope, $timeout);
    }

    public function close(float $timeout): void
    {
        $this->inner->close($timeout);
    }
}

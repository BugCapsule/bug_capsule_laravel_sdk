<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use BugCapsule\Transport\Envelope;
use BugCapsule\Transport\TransportInterface;
use BugCapsule\Transport\TransportResult;

/** Keeps only counts (for memory measurements over long runs). */
final class CountingTransport implements TransportInterface
{
    public int $sends = 0;
    public int $events = 0;

    public function send(Envelope $envelope, float $timeout): TransportResult
    {
        $this->sends++;
        foreach ($envelope->toArray()['items'] as $item) {
            $this->events += $item['type'] === 'event' ? 1 : 0;
        }

        return TransportResult::delivered();
    }

    public function close(float $timeout): void
    {
    }
}

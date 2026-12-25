<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\TestCase;

/**
 * QA-A r4 R4-4: the queue-worker flush rule fails safe when the core's
 * diagnostics lack the counter keys (a future core build): it flushes
 * rather than stalls.
 */
final class FlushRuleTest extends TestCase
{
    private function invokePrivate(object|string $target, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod(Integration::class, $method);

        return $m->invoke(\is_object($target) ? $target : null, ...$args);
    }

    /** @param array<string, mixed> $counters */
    private function enqueued(mixed $counters): ?int
    {
        return $this->invokePrivate(Integration::class, 'queueCounters', ['queue' => ['items' => 1], 'counters' => $counters])['enqueued'];
    }

    public function testEnqueueAttemptsCountQueuedAndQueueFull(): void
    {
        self::assertSame(7, $this->enqueued(['queued' => 5, 'dropped' => ['queue_full' => 2, 'duplicate' => 9]]));
        self::assertSame(5, $this->enqueued(['queued' => 5, 'dropped' => []]));
        self::assertSame(5, $this->enqueued(['queued' => 5]));
        self::assertSame(5, $this->enqueued(['queued' => 5, 'dropped' => ['queue_full' => 'x']]));
        $real = $this->invokePrivate(Integration::class, 'queueCounters', $this->app->make(Integration::class)->client()?->diagnostics());
        self::assertSame(['items' => 0, 'enqueued' => 0, 'sent' => 0], $real, 'the pinned core\'s shape is read as is');
        self::assertSame(['items' => null, 'enqueued' => null, 'sent' => 0], $this->invokePrivate(Integration::class, 'queueCounters', 'not an array'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function missingCounters(): iterable
    {
        yield 'no counters' => [null];
        yield 'counters not an array' => ['x'];
        yield 'no queued key' => [['sent' => 1, 'dropped' => ['queue_full' => 3]]];
        yield 'queued not an int' => [['queued' => '5']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('missingCounters')]
    public function testMissingCountersMeanAlwaysDue(mixed $counters): void
    {
        self::assertNull($this->enqueued($counters));

        $integration = $this->app->make(Integration::class);
        $integration->setRetainedRetryInterval(3600.0);
        $now = hrtime(true) / 1e9;
        // A recent attempt, nothing new, not draining, interval not passed:
        (new \ReflectionProperty(Integration::class, 'lastFlushAt'))->setValue($integration, $now);
        (new \ReflectionProperty(Integration::class, 'enqueuedAtFlush'))->setValue($integration, 10);
        self::assertFalse($this->invokePrivate($integration, 'flushDue', 10, $now), 'known counters, nothing new: not due');
        self::assertTrue($this->invokePrivate($integration, 'flushDue', 11, $now), 'a new enqueue attempt: due');
        self::assertTrue($this->invokePrivate($integration, 'flushDue', null, $now), 'unknown counters: due (fail safe, no stall)');
    }
}

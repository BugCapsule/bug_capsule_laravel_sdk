<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\ProbeJob;
use BugCapsule\Laravel\Tests\Support\QueueTracingTestCase;
use Illuminate\Support\Facades\Queue;

/** An application that already writes a "bugcapsule" payload key: the package leaves it alone. */
final class QueuePayloadKeyOwnedByAppTest extends QueueTracingTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        // Registered before the package boots.
        Queue::createPayloadUsing(static fn (): array => ['bugcapsule' => 'the app\'s own', 'app_meta' => 'kept']);
    }

    public function testForeignKeyIsKeptAndIgnoredOnConsume(): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $client->startTransaction(['name' => 'p', 'op' => 'test.producer'], static function (): void {
            ProbeJob::dispatch('ok');
        });
        $payload = $this->queuedPayloads()[0];
        self::assertSame('the app\'s own', $payload['bugcapsule']);
        self::assertSame('kept', $payload['app_meta']);
        self::assertSame(0, $this->work());
        $tx = $this->attempts()[0];
        self::assertNull($tx['parentSpanId'] ?? null, 'a value the package did not write starts a new trace');
        self::assertSame('ok', $tx['tags']['queue.outcome']);
        self::assertSame(1, $this->integration()->diagnostics()['queueCounters']['skippedExisting']);
    }
}

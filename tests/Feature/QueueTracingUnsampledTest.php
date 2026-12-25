<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\ProbeJob;
use BugCapsule\Laravel\Tests\Support\QueueTracingTestCase;

/** traces_sample_rate 0 (the default): no transaction is sent, errors keep the attempt's ids. */
final class QueueTracingUnsampledTest extends QueueTracingTestCase
{
    protected array $bugcapsule = ['traces_sample_rate' => 0];

    public function testUnsampledAttemptsStillLinkErrors(): void
    {
        ProbeJob::dispatch('fail');
        self::assertSame(0, $this->work());

        self::assertSame([], $this->transactions(), 'rate 0: no transaction sent');
        $events = $this->events();
        self::assertCount(1, $events);
        $trace = $events[0]['contexts']['trace'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $trace['traceId']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $trace['spanId']);
        self::assertSame('00-' . $trace['traceId'] . '-' . $trace['spanId'] . '-00', ProbeJob::$seen[0], 'the attempt (unsampled) was the active span');
        self::assertSame(1, $this->integration()->diagnostics()['queueCounters']['attempts']);
    }

    public function testUnsampledProducerStillPropagatesWithoutAPublishSpan(): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $tp = $client->startTransaction(['name' => 'p', 'op' => 'test.producer'], static function () use ($client): ?string {
            ProbeJob::dispatch('ok');

            return $client->getTraceparent();
        });
        self::assertSame($tp, $this->queuedPayloads()[0]['bugcapsule']['traceparent'], 'unsampled: the active span itself is the parent (flag 00)');
        self::assertStringEndsWith('-00', (string) $tp);
    }
}

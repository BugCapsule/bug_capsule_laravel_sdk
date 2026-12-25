<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\FixtureException;
use BugCapsule\Laravel\Tests\Support\ProbeJob;
use BugCapsule\Laravel\Tests\Support\QueueTracingTestCase;
use BugCapsule\Laravel\Tests\Support\UniqueProbeJob;
use BugCapsule\Tracing\Transaction;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * One queue.process transaction per delivery attempt of
 * `queue:work`, with job name, connection, queue, attempt, max tries and
 * outcome; W3C traceparent from producer to consumer through the
 * "bugcapsule" payload key. Laravel's retries, releases and failed jobs
 * are unchanged (QueueTracingBaselineTest runs the same scenarios
 * without the package).
 */
final class QueueTracingTest extends QueueTracingTestCase
{
    private const TP = '/^00-[0-9a-f]{32}-[0-9a-f]{16}-0[01]$/D';

    public function testOneTransactionPerSuccessfulAttempt(): void
    {
        ProbeJob::dispatch('ok');
        ProbeJob::dispatch('ok');
        self::assertSame(0, $this->work());

        $txs = $this->attempts();
        self::assertCount(2, $txs);
        foreach ($txs as $tx) {
            self::assertSame(ProbeJob::class, $tx['name']);
            self::assertSame('ok', $tx['status']);
            self::assertSame('database', $tx['tags']['queue.connection']);
            self::assertSame('default', $tx['tags']['queue.name']);
            self::assertSame('1', $tx['tags']['queue.attempt']);
            self::assertSame('ok', $tx['tags']['queue.outcome']);
            self::assertSame('laravel', $tx['tags']['framework'] ?? null, 'like HTTP transactions (R1)');
            self::assertArrayNotHasKey('parentSpanId', array_filter($tx, static fn ($v): bool => $v !== null), 'dispatched outside a trace: a new trace');
        }
        self::assertNotSame($txs[0]['traceId'], $txs[1]['traceId'], 'each job its own trace');
        // Inside the job the attempt transaction was the active span.
        self::assertCount(2, ProbeJob::$seen);
        foreach ($txs as $i => $tx) {
            self::assertSame('00-' . $tx['traceId'] . '-' . $tx['spanId'] . '-01', ProbeJob::$seen[$i]);
        }
        $client = $this->integration()->client();
        self::assertNotNull($client);
        self::assertNull($client->getActiveSpan(), 'nothing active after the worker');
        self::assertSame(1, $client->scopeDepth());
        self::assertSame(0, $client->diagnostics()['tracing']['counters']['duplicateFinish']);
        self::assertSame(0, $client->diagnostics()['tracing']['counters']['unfinishedSpans']);
    }

    public function testFailureWithRetryThenDeadLetter(): void
    {
        self::assertSame(self::RETRY_EXPECTED, $this->retryScenario(), 'Laravel\'s retry semantics unchanged');

        $txs = $this->attempts();
        self::assertCount(2, $txs);
        self::assertSame(['1', '2'], [$txs[0]['tags']['queue.attempt'], $txs[1]['tags']['queue.attempt']]);
        self::assertSame(['retry', 'dead_letter'], [$txs[0]['tags']['queue.outcome'], $txs[1]['tags']['queue.outcome']]);
        self::assertSame(['internal_error', 'internal_error'], [$txs[0]['status'], $txs[1]['status']]);
        self::assertSame(['2', '2'], [$txs[0]['tags']['queue.max_tries'], $txs[1]['tags']['queue.max_tries']]);
        self::assertNotSame($txs[0]['spanId'], $txs[1]['spanId'], 'each attempt is independent');

        // Each error carries its own attempt's trace and span.
        $events = $this->events();
        self::assertCount(2, $events);
        foreach ([0, 1] as $i) {
            self::assertSame($txs[$i]['traceId'], $events[$i]['contexts']['trace']['traceId']);
            self::assertSame($txs[$i]['spanId'], $events[$i]['contexts']['trace']['spanId']);
            self::assertSame((string) ($i + 1), $events[$i]['tags']['queue.attempt']);
            self::assertSame('job', $events[$i]['exception']['values'][0]['mechanism']['type']);
        }
        self::assertSame(1, DB::table('failed_jobs')->count());
    }

    public function testReleasedAttemptIsNotAnError(): void
    {
        ProbeJob::dispatch('release-once', 3);
        self::assertSame(0, $this->work());

        $txs = $this->attempts();
        self::assertSame(['released', 'ok'], array_map(static fn (array $t): string => $t['tags']['queue.outcome'], $txs));
        self::assertSame(['ok', 'ok'], array_column($txs, 'status'));
        self::assertSame([], $this->events());
        self::assertSame(0, DB::table('failed_jobs')->count());
        self::assertSame(0, DB::table('jobs')->count());
    }

    public function testFailOnceThenSucceed(): void
    {
        ProbeJob::dispatch('fail-once', 2);
        self::assertSame(0, $this->work());

        $txs = $this->attempts();
        self::assertSame(['retry', 'ok'], array_map(static fn (array $t): string => $t['tags']['queue.outcome'], $txs));
        self::assertCount(1, $this->events());
        self::assertSame(0, DB::table('failed_jobs')->count());
    }

    public function testProducerToConsumerPropagation(): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $client->startTransaction(['name' => 'checkout', 'op' => 'test.producer'], static function (Transaction $tx): void {
            ProbeJob::dispatch('ok');
        });
        $payload = $this->queuedPayloads()[0];
        self::assertSame(['v', 'traceparent'], array_keys($payload['bugcapsule']), 'only a version and the traceparent');
        self::assertSame(1, $payload['bugcapsule']['v']);
        self::assertMatchesRegularExpression(self::TP, $payload['bugcapsule']['traceparent']);

        self::assertSame(0, $this->work());

        $producer = array_values(array_filter($this->transactions(), static fn (array $t): bool => $t['name'] === 'checkout'))[0];
        $publish = self::spansOf($producer, 'queue.publish');
        self::assertCount(1, $publish, 'one producer span');
        self::assertSame('ok', $publish[0]['status']);
        self::assertSame(ProbeJob::class, $publish[0]['description']);
        self::assertSame('00-' . $producer['traceId'] . '-' . $publish[0]['spanId'] . '-01', $payload['bugcapsule']['traceparent']);

        $consumer = $this->attempts()[0];
        self::assertSame($producer['traceId'], $consumer['traceId'], 'the consumer continues the producer\'s trace');
        self::assertSame($publish[0]['spanId'], $consumer['parentSpanId'], 'parent: the producer span');
        self::assertSame(1, $client->diagnostics()['tracing']['counters']['continued']);
    }

    public function testEveryAttemptContinuesTheSameProducerSpan(): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $client->startTransaction(['name' => 'producer', 'op' => 'test.producer'], static function (): void {
            ProbeJob::dispatch('fail', 2);
        });
        self::assertSame(0, $this->work());
        $txs = $this->attempts();
        self::assertCount(2, $txs);
        self::assertSame($txs[0]['traceId'], $txs[1]['traceId']);
        self::assertSame($txs[0]['parentSpanId'], $txs[1]['parentSpanId']);
        self::assertNotNull($txs[0]['parentSpanId']);
    }

    public function testNoActiveTraceMeansNoPayloadKey(): void
    {
        ProbeJob::dispatch('ok');
        self::assertArrayNotHasKey('bugcapsule', $this->queuedPayloads()[0]);
    }

    public function testAppPayloadCallbacksStillRun(): void
    {
        Queue::createPayloadUsing(static fn (string $connection, ?string $queue, array $payload): array => ['app_meta' => 'kept']);
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $client->startTransaction(['name' => 'p', 'op' => 'test.producer'], static function (): void {
            ProbeJob::dispatch('ok');
        });
        $payload = $this->queuedPayloads()[0];
        self::assertSame('kept', $payload['app_meta']);
        self::assertArrayHasKey('bugcapsule', $payload);
    }

    /** @return iterable<string, array{mixed}> */
    public static function badMetadata(): iterable
    {
        yield 'zero trace id' => [['v' => 1, 'traceparent' => '00-00000000000000000000000000000000-00f067aa0ba902b7-01']];
        yield 'zero span id' => [['v' => 1, 'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01']];
        yield 'malformed' => [['v' => 1, 'traceparent' => 'not-a-traceparent']];
        yield 'uppercase' => [['v' => 1, 'traceparent' => '00-4BF92F3577B34DA6A3CE929D0E0E4736-00F067AA0BA902B7-01']];
        yield 'comma joined' => [['v' => 1, 'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01,00-4bf92f3577b34da6a3ce929d0e0e4737-00f067aa0ba902b7-01']];
        yield 'list of values' => [['v' => 1, 'traceparent' => ['00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01']]];
        yield 'unknown version' => [['v' => 2, 'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01']];
        yield 'not an array' => ['00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'];
        yield 'huge' => [['v' => 1, 'traceparent' => str_repeat('a', 100000)]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badMetadata')]
    public function testInvalidInboundMetadataStartsANewTrace(mixed $meta): void
    {
        $this->insertRawJob(['bugcapsule' => $meta]);
        self::assertSame(0, $this->work());
        $tx = $this->attempts()[0];
        self::assertNull($tx['parentSpanId'] ?? null);
        self::assertNotSame('4bf92f3577b34da6a3ce929d0e0e4736', $tx['traceId']);
        self::assertSame('ok', $tx['tags']['queue.outcome'], 'the job ran normally');
        $counters = $this->integration()->client()?->diagnostics()['tracing']['counters'];
        self::assertSame(0, $counters['continued'] ?? null);
        self::assertSame(1, array_sum($counters['restarted'] ?? []), 'counted as a restart');
    }

    public function testValidInboundMetadataFromAnotherProducerIsContinued(): void
    {
        $this->insertRawJob(['bugcapsule' => ['v' => 1, 'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01']]);
        self::assertSame(0, $this->work());
        $tx = $this->attempts()[0];
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $tx['traceId']);
        self::assertSame('00f067aa0ba902b7', $tx['parentSpanId']);
    }

    public function testChainBatchAndUniqueJobsKeepWorking(): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $client->startTransaction(['name' => 'p', 'op' => 'test.producer'], static function (): void {
            Bus::chain([new ProbeJob('ok'), new ProbeJob('ok')])->dispatch();
            Bus::batch([new ProbeJob('ok'), new ProbeJob('ok')])->dispatch();
            UniqueProbeJob::dispatch('ok');
            UniqueProbeJob::dispatch('ok'); // skipped by Laravel's unique lock
        });
        self::assertCount(4, $this->queuedPayloads(), 'chain head, 2 batch jobs, 1 unique job');
        self::assertSame(0, $this->work());
        $txs = $this->attempts();
        self::assertCount(5, $txs, 'chain (2), batch (2), unique (1)');
        self::assertSame(array_fill(0, 5, 'ok'), array_map(static fn (array $t): string => $t['tags']['queue.outcome'], $txs));
        self::assertSame(1, DB::table('job_batches')->whereNotNull('finished_at')->count());
        $producerTrace = array_values(array_filter($this->transactions(), static fn (array $t): bool => $t['name'] === 'p'))[0]['traceId'];
        foreach ($txs as $tx) {
            self::assertSame($producerTrace, $tx['traceId'], 'chained job continues through the first job\'s attempt');
        }
        self::assertSame(0, DB::table('failed_jobs')->count());
    }

    public function testBatchPublishSpansEndOk(): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $client->startTransaction(['name' => 'batch-producer', 'op' => 'test.producer'], static function (): void {
            Bus::batch([new ProbeJob('ok'), new ProbeJob('ok')])->dispatch(); // bulk push: no JobQueued (QA F3)
        });
        $client->flush(0.2);
        $producer = array_values(array_filter($this->transactions(), static fn (array $t): bool => $t['name'] === 'batch-producer'))[0];
        $publish = self::spansOf($producer, 'queue.publish');
        self::assertCount(2, $publish);
        self::assertSame(['ok', 'ok'], array_column($publish, 'status'));
        self::assertSame(0, $this->work());
        foreach ($this->attempts() as $tx) {
            self::assertContains($tx['parentSpanId'], array_column($publish, 'spanId'));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function freeTextNames(): iterable
    {
        yield 'single word' => ['alice42'];
        yield 'underscore id' => ['Order_123456'];
        yield 'sentence' => ['Send receipt to a@b.test'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('freeTextNames')]
    public function testFreeTextDisplayNamesAreNotUsed(string $label): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $client->startTransaction(['name' => 'p', 'op' => 'test.producer'], static function () use ($label): void {
            ProbeJob::dispatch('ok', 1, '', $label);
        });
        self::assertSame(0, $this->work());
        self::assertSame(ProbeJob::class, $this->attempts()[0]['name'], 'QA F6: the job class, not the display name');
        $producer = array_values(array_filter($this->transactions(), static fn (array $t): bool => $t['name'] === 'p'))[0];
        self::assertSame(ProbeJob::class, self::spansOf($producer, 'queue.publish')[0]['description']);
    }

    public function testNamespacedDisplayNameIsUsed(): void
    {
        ProbeJob::dispatch('ok', 1, '', 'App\\Mail\\ReceiptMail');
        self::assertSame(0, $this->work());
        self::assertSame('App\\Mail\\ReceiptMail', $this->attempts()[0]['name'], 'mail, notifications, listeners: the display name is the class that matters');
    }

    public function testJobDispatchedFromAJobIsAChildOfTheAttempt(): void
    {
        ProbeJob::dispatch('dispatch');
        self::assertSame(0, $this->work());
        $txs = $this->attempts();
        self::assertCount(2, $txs);
        self::assertSame($txs[0]['traceId'], $txs[1]['traceId']);
        $publish = self::spansOf($txs[0], 'queue.publish');
        self::assertCount(1, $publish);
        self::assertSame($publish[0]['spanId'], $txs[1]['parentSpanId']);
    }

    public function testSyncDriverAddsNoKeyAndNoAttemptTransaction(): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $seen = null;
        Queue::createPayloadUsing(static function (string $c, ?string $q, array $payload) use (&$seen): array {
            $seen = $payload;

            return [];
        });
        $client->startTransaction(['name' => 'sync-producer', 'op' => 'test.producer'], static function (): void {
            Queue::connection('sync')->push(new ProbeJob('ok'));
        });
        $this->integration()->flush(0.2);
        self::assertIsArray($seen);
        self::assertArrayNotHasKey('bugcapsule', $seen);
        self::assertSame([], $this->attempts(), 'the sync job is part of the caller\'s transaction');
        $tx = $this->onlyTransaction();
        self::assertSame([], self::spansOf($tx, 'queue.publish'));
        self::assertSame('00-' . $tx['traceId'] . '-' . $tx['spanId'] . '-01', ProbeJob::$seen[0], 'the job ran under the caller\'s span');
    }

    public function testReportedExceptionInsideASuccessfulJob(): void
    {
        ProbeJob::dispatch('report');
        self::assertSame(0, $this->work());
        $tx = $this->attempts()[0];
        self::assertSame('ok', $tx['tags']['queue.outcome'], 'a handled, reported exception does not fail the attempt');
        $events = $this->events();
        self::assertCount(1, $events);
        self::assertSame($tx['spanId'], $events[0]['contexts']['trace']['spanId']);
        self::assertSame(FixtureException::class, $events[0]['exception']['values'][0]['type']);
    }

    public function testDiagnosticsReportQueueTracingState(): void
    {
        $d = $this->integration()->diagnostics();
        self::assertTrue($d['queueTracing']);
        self::assertTrue($d['queuePropagation']);
        ProbeJob::dispatch('ok');
        self::assertSame(0, $this->work());
        $d = $this->integration()->diagnostics();
        self::assertSame(1, $d['queueCounters']['attempts']);
        self::assertSame(0, $d['queueCounters']['propagated']);
    }
}

<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Queue\IsolatingWorker;
use BugCapsule\Laravel\Tests\Support\FixtureException;
use BugCapsule\Laravel\Tests\Support\HorizonTestCase;
use BugCapsule\Laravel\Tests\Support\ProbeJob;
use BugCapsule\Laravel\Tests\Support\Routes;
use BugCapsule\Laravel\Tests\Support\TagJob;
use BugCapsule\Tracing\Transaction;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Horizon\Console\WorkCommand as HorizonWorkCommand;
use Laravel\Horizon\JobPayload;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Laravel Horizon with the package: `horizon:work` workers get the queue
 * integration (per-job scope, attempt transactions, bounded flush) plus the
 * tag queue.runner=horizon; the "bugcapsule" payload key survives Horizon's
 * RedisQueue and JobPayload::prepare(); the Horizon master, supervisor and
 * listen processes (no jobs run there) capture and send nothing; the switch
 * queue.horizon=false leaves every Horizon process without the package.
 * Results Laravel and Horizon produce are those of HorizonBaselineTest.
 */
final class HorizonTest extends HorizonTestCase
{
    private const TP = '/^00-[0-9a-f]{32}-[0-9a-f]{16}-0[01]$/D';
    private const SECRET = 'HZN-ARG-CANARY-4c1d77-SECRET';

    public function testHorizonWorkCommandRunsThePackagesWorker(): void
    {
        $command = $this->app->make(HorizonWorkCommand::class);
        $worker = (fn (): object => $this->worker)->call($command);
        self::assertInstanceOf(IsolatingWorker::class, $worker);
        self::assertTrue($this->integration()->diagnostics()['queueTracing']);
    }

    public function testHorizonWorkerAttemptsAreTaggedHorizon(): void
    {
        ProbeJob::dispatch('ok');
        ProbeJob::dispatch('fail', 2);
        ProbeJob::dispatch('release-once', 3);
        self::assertSame(0, $this->horizonWork());

        $txs = $this->attempts();
        self::assertSame(['ok', 'retry', 'released', 'dead_letter', 'ok'], array_map(static fn (array $t): string => $t['tags']['queue.outcome'], $txs));
        foreach ($txs as $tx) {
            self::assertSame('horizon', $tx['tags']['queue.runner'] ?? null, 'attempt transactions name the runner');
            self::assertSame('laravel', $tx['tags']['framework']);
            self::assertSame('database', $tx['tags']['queue.connection']);
        }
        $events = $this->events();
        self::assertCount(2, $events, 'one event per failing attempt, as with queue:work');
        foreach ($events as $i => $event) {
            self::assertSame('horizon', $event['tags']['queue.runner'] ?? null, 'events in a Horizon worker name the runner');
            self::assertSame('laravel', $event['tags']['framework']);
            self::assertSame(ProbeJob::class, $event['tags']['queue.job']);
            self::assertSame('job', $event['exception']['values'][0]['mechanism']['type']);
            self::assertSame('queue', $event['exception']['values'][0]['mechanism']['data']['source']);
        }
        self::assertSame(1, DB::table('failed_jobs')->count());
        self::assertSame('worker', $this->integration()->diagnostics()['horizon']['process'] ?? null);
        self::assertTrue($this->integration()->diagnostics()['horizon']['enabled'] ?? null);
    }

    public function testHostResultsAreThoseWithoutThePackage(): void
    {
        $r = QueueTracingBaselineTest::scenario($this, fn (): int => $this->horizonWork());
        self::assertSame(QueueTracingBaselineTest::EXPECTED, array_diff_key($r, ['payloadKeys' => 1]));
        // 12 attempts, one transaction each, no duplicates.
        $txs = $this->attempts();
        self::assertCount(12, $txs);
        self::assertCount(12, array_unique(array_column($txs, 'spanId')));
        // fail ×2, fail-once ×1, batch fail ×1.
        self::assertCount(4, $this->events());
    }

    public function testQueueWorkIsNotTaggedHorizon(): void
    {
        ProbeJob::dispatch('fail');
        self::assertSame(0, $this->work());
        self::assertArrayNotHasKey('queue.runner', $this->attempts()[0]['tags']);
        self::assertArrayNotHasKey('queue.runner', $this->events()[0]['tags']);
        self::assertSame(['installed' => true, 'enabled' => true, 'process' => null], $this->integration()->diagnostics()['horizon']);
    }

    public function testPayloadKeySurvivesHorizonPushAndLater(): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $payloads = [];
        $queued = [];
        $r = [];
        $client->startTransaction(['name' => 'checkout', 'op' => 'test.producer'], function () use (&$r, &$payloads, &$queued): void {
            $r = HorizonBaselineTest::producerScenario($this, $payloads, $queued);
        });
        $this->integration()->flush();

        self::assertCount(2, $payloads);
        $expected = [...HorizonBaselineTest::expectedKeys(), 'bugcapsule'];
        sort($expected);
        foreach ($r['keys'] as $keys) {
            self::assertSame($expected, $keys, 'Horizon\'s keys unchanged, plus "bugcapsule"');
        }
        self::assertSame([true, true], $r['ids']);
        self::assertSame(['job', 'job'], $r['types']);
        self::assertSame([false, false], $r['silenced']);

        $producer = array_values(array_filter($this->transactions(), static fn (array $t): bool => $t['name'] === 'checkout'));
        self::assertCount(1, $producer);
        $spans = self::spansOf($producer[0], 'queue.publish');
        self::assertCount(2, $spans);
        foreach ($payloads as $i => $p) {
            self::assertSame(['v', 'traceparent'], array_keys($p['bugcapsule']));
            self::assertMatchesRegularExpression(self::TP, $p['bugcapsule']['traceparent']);
            self::assertSame('00-' . $producer[0]['traceId'] . '-' . $spans[$i]['spanId'] . '-01', $p['bugcapsule']['traceparent']);
            self::assertSame('ok', $spans[$i]['status'], 'publish span ended at JobQueued, not cancelled');
        }
        self::assertSame(['attempts' => 0, 'continued' => 0, 'restarted' => 0, 'propagated' => 2, 'skippedExisting' => 0, 'overwritten' => 0, 'timedOut' => 0], $this->integration()->diagnostics()['queueCounters']);
    }

    public function testHorizonPreparedPayloadIsContinuedByAHorizonWorker(): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $client->startTransaction(['name' => 'checkout', 'op' => 'test.producer'], static function (Transaction $tx): void {
            ProbeJob::dispatch('ok')->onConnection('redis');
        });
        $raw = $this->redis->payloads()[0];
        // The payload exactly as Horizon wrote it to Redis, consumed by a
        // Horizon worker (database driver: no Redis server here).
        $this->insertPreparedPayload($raw);
        self::assertSame(0, $this->horizonWork());

        $producer = array_values(array_filter($this->transactions(), static fn (array $t): bool => $t['name'] === 'checkout'))[0];
        $publish = self::spansOf($producer, 'queue.publish')[0];
        $attempt = $this->attempts()[0];
        self::assertSame($producer['traceId'], $attempt['traceId']);
        self::assertSame($publish['spanId'], $attempt['parentSpanId']);
        self::assertSame('horizon', $attempt['tags']['queue.runner']);
        self::assertSame(1, $this->integration()->diagnostics()['queueCounters']['continued']);
    }

    /** @return iterable<string, array{string}> */
    public static function preparePayloads(): iterable
    {
        yield 'plain' => ['{"uuid":"00000000-0000-4000-8000-000000000001","displayName":"App\\\\Jobs\\\\Ship","data":{"commandName":"App\\\\Jobs\\\\Ship"},"bugcapsule":{"v":1,"traceparent":"00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01"}}'];
        yield 'unicode and slashes around it' => ['{"uuid":"00000000-0000-4000-8000-000000000002","displayName":"App\\\\Jobs\\\\Ship","note":"طلب/42","bugcapsule":{"v":1,"traceparent":"00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-00"},"tags":["order:1"]}'];
    }

    #[DataProvider('preparePayloads')]
    public function testJobPayloadPrepareKeepsTheKey(string $raw): void
    {
        $before = json_decode($raw, true, 512, JSON_THROW_ON_ERROR)['bugcapsule'];
        $prepared = (new JobPayload($raw))->prepare(new ProbeJob('ok'));
        $after = json_decode($prepared->value, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($before, $after['bugcapsule']);
        self::assertStringStartsWith('{"uuid":"', $prepared->value);
    }

    /** @return iterable<string, array{string, string}> */
    public static function nonWorkerProcesses(): iterable
    {
        yield 'master (php artisan horizon)' => ['horizon', 'master'];
        yield 'supervisor (horizon:supervisor)' => ['horizon:supervisor', 'supervisor'];
        yield 'file watcher (horizon:listen)' => ['horizon:listen', 'listen'];
    }

    #[DataProvider('nonWorkerProcesses')]
    public function testMasterAndSupervisorProcessesSendNothing(string $command, string $process): void
    {
        self::assertTrue($this->integration()->isActive());
        $this->startCommand($command);

        // What Horizon's loops do with an exception (MasterSupervisor::loop(),
        // Supervisor::loop()), and an app's manual capture.
        $this->app->make(ExceptionHandler::class)->report(new FixtureException('master loop ' . Routes::CANARY));
        \BugCapsule\BugCapsule::captureMessage('manual in master');
        $this->integration()->flushPending();
        $this->integration()->flush();

        self::assertSame(0, $this->memory->sendCount(), 'nothing sent from a ' . $process . ' process');
        $d = $this->integration()->diagnostics();
        self::assertFalse($d['active']);
        self::assertSame($process, $d['horizon']['process'] ?? null);
        self::assertNotSame([], array_filter($d['notes'], static fn (string $n): bool => str_contains($n, 'Horizon')));
    }

    public function testOtherHorizonCommandsAreOrdinaryArtisanCommands(): void
    {
        $this->startCommand('horizon:status');
        $this->app->make(ExceptionHandler::class)->report(new FixtureException('status failed'));
        $this->integration()->flush();
        self::assertCount(1, $this->events());
        self::assertSame('console', $this->events()[0]['exception']['values'][0]['mechanism']['data']['source']);
        self::assertNull($this->integration()->diagnostics()['horizon']['process']);
    }

    public function testTheFirstHorizonCommandDecidesAndJobsCannotChangeIt(): void
    {
        // A job that runs `Artisan::call('horizon')` (or anything announcing a
        // Horizon command) inside a worker does not switch the worker off.
        Event::listen(JobProcessing::class, function (): void {
            $this->startCommand('horizon');
        });
        ProbeJob::dispatch('fail');
        self::assertSame(0, $this->horizonWork());
        $this->startCommand('horizon:supervisor');
        self::assertTrue($this->integration()->isActive());
        self::assertSame('worker', $this->integration()->diagnostics()['horizon']['process']);
        self::assertCount(1, $this->events());
    }

    public function testANonHorizonCommandThatRunsHorizonWorkKeepsItsRole(): void
    {
        // An app command that drains the queue with Artisan::call('horizon:work', ...):
        // the process's own (first) command decides, the nested one changes nothing.
        $this->startCommand('app:drain');
        ProbeJob::dispatch('fail');
        self::assertSame(0, $this->horizonWork());
        report(new FixtureException('after draining'));
        $this->integration()->flush();

        self::assertTrue($this->integration()->isActive());
        self::assertSame(['installed' => true, 'enabled' => true, 'process' => null], $this->integration()->diagnostics()['horizon']);
        $events = $this->events();
        self::assertCount(2, $events);
        foreach ($events as $e) {
            self::assertArrayNotHasKey('queue.runner', $e['tags']);
        }
        self::assertSame('console', $events[1]['exception']['values'][0]['mechanism']['data']['source']);
        self::assertArrayNotHasKey('queue.runner', $this->attempts()[0]['tags']);
    }

    public function testANonHorizonCommandThatRunsTheMasterKeepsSending(): void
    {
        $this->startCommand('app:outer');
        $this->startCommand('horizon');
        report(new FixtureException('outer failed'));
        $this->integration()->flush();
        self::assertTrue($this->integration()->isActive());
        self::assertCount(1, $this->events());
        self::assertNull($this->integration()->diagnostics()['horizon']['process']);
    }

    public function testAHorizonCommandAnnouncedInsideAQueueWorkJobIsIgnored(): void
    {
        Event::listen(JobProcessing::class, function (): void {
            $this->startCommand('horizon');
        });
        ProbeJob::dispatch('fail');
        ProbeJob::dispatch('fail');
        self::assertSame(0, $this->work());
        self::assertTrue($this->integration()->isActive());
        self::assertNull($this->integration()->diagnostics()['horizon']['process']);
        self::assertCount(2, $this->events());
        self::assertCount(2, $this->attempts());
    }

    public function testPerJobScopeIsolationInALongRunningHorizonWorker(): void
    {
        TagJob::dispatch('first', true);
        TagJob::dispatch('', true);
        TagJob::dispatch('third', true);
        self::assertSame(0, $this->horizonWork());
        $events = $this->events();
        self::assertCount(3, $events);
        self::assertSame(['first', null, 'third'], array_map(static fn (array $e): ?string => $e['tags']['job.tag'] ?? null, $events));
        foreach ($events as $e) {
            self::assertSame('horizon', $e['tags']['queue.runner']);
        }
        $client = $this->integration()->client();
        self::assertNotNull($client);
        self::assertSame(1, $client->scopeDepth());
        self::assertNull($client->getActiveSpan());
        // One send per failing job, nothing at the end.
        self::assertSame(3, $this->memory->sendCount());
    }

    public function testMalformedInboundKeyInAHorizonPayloadStartsANewTrace(): void
    {
        foreach (['00-zz-yy-01', ['v' => 1, 'traceparent' => '00-00000000000000000000000000000000-b7ad6b7169203331-01'], ['v' => 2, 'traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'], ['v' => 1, 'traceparent' => str_repeat('a', 600)]] as $value) {
            $this->insertRawJob(['id' => 'x', 'type' => 'job', 'tags' => [], 'silenced' => false, 'pushedAt' => '1.0', 'bugcapsule' => $value]);
        }
        self::assertSame(0, $this->horizonWork());
        $txs = $this->attempts();
        self::assertCount(4, $txs);
        foreach ($txs as $tx) {
            self::assertNull($tx['parentSpanId'] ?? null);
        }
        self::assertSame(4, $this->integration()->diagnostics()['queueCounters']['restarted']);
        self::assertSame(0, DB::table('failed_jobs')->count());
    }

    public function testSecretsInJobArgumentsAndLabelsAreNotSent(): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $client->startTransaction(['name' => 'checkout', 'op' => 'test.producer'], static function (): void {
            ProbeJob::dispatch('fail', 1, self::SECRET, 'customer horizon-user@example.test')->onConnection('redis');
        });
        $this->insertPreparedPayload($this->redis->payloads()[0]);
        self::assertSame(0, $this->horizonWork());

        $sinks = json_encode([$this->memory->envelopes(), $this->integration()->diagnostics(), $this->redisPayloads()[0]['bugcapsule']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach ([self::SECRET, '4c1d77', 'horizon-user@example.test', Routes::CANARY, self::KEY] as $needle) {
            self::assertStringNotContainsString($needle, $sinks);
        }
        self::assertCount(1, $this->events());
    }

    public function testRepeatedBootAddsOneCommandListener(): void
    {
        $count = \count(Event::getListeners(CommandStarting::class));
        $this->app->register(BugCapsuleServiceProvider::class, true);
        (new BugCapsuleServiceProvider($this->app))->boot();
        self::assertSame($count, \count(Event::getListeners(CommandStarting::class)));
        ProbeJob::dispatch('fail');
        self::assertSame(0, $this->horizonWork());
        self::assertCount(1, $this->attempts());
        self::assertCount(1, $this->events());
    }

    private function insertPreparedPayload(string $raw): void
    {
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => $raw, 'attempts' => 0, 'reserved_at' => null, 'available_at' => time(), 'created_at' => time()]);
    }
}

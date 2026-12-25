<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\CountingTransport;
use BugCapsule\Laravel\Tests\Support\DatabaseRoutes;
use BugCapsule\Laravel\Tests\Support\DbJob;
use BugCapsule\Laravel\Tests\Support\QueueTestCase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;

/**
 * Database spans in a real `queue:work` (database driver): per-job state,
 * bounded over 1000 jobs. These run with `queue.tracing` off, so a job has
 * no attempt transaction and only transactions the job opens itself record
 * queries. With attempt transactions on (the default), see
 * DatabaseQueueAttemptTest.
 */
final class DatabaseQueueTest extends QueueTestCase
{
    protected function defineEnvironment($app): void
    {
        $this->bugcapsule = ['queue' => ['enabled' => true, 'tracing' => false, 'propagate' => true, 'horizon' => true]];
        parent::defineEnvironment($app);
    }

    protected function setUp(): void
    {
        if ($this->name() === 'testThousandJobsKeepDatabaseStateAndMemoryBounded') {
            $this->counting = new CountingTransport();
        }
        parent::setUp();
        DatabaseRoutes::createSchema();
        DatabaseRoutes::seed();
    }

    /** @return array<string, array<string, mixed>> */
    private function byName(): array
    {
        return array_column($this->transactions(), null, 'name');
    }

    public function testConsecutiveJobsDoNotShareSpansOrRepeatCounts(): void
    {
        $tracer = $this->app->make(Integration::class)->database();
        self::assertNotNull($tracer);
        $open = [];
        Event::listen(JobProcessing::class, static function () use ($tracer, &$open): void {
            $open[] = $tracer->openSpans();
        });
        DbJob::dispatch('a', 4, true);
        DbJob::dispatch('last', 1, false, true, true);
        DbJob::dispatch('b', 4);
        DbJob::dispatch('plain', 6, true, false);
        self::assertSame(0, $this->work());

        self::assertSame([0, 0, 0, 0], $open, 'nothing open when a job starts');
        $txs = $this->byName();
        self::assertSame(['job a', 'job last', 'job b'], array_keys($txs));
        // Last query of an app-owned transaction failed: the core closed it with the transaction.
        self::assertSame(['ok', 'cancelled'], array_column($txs['job last']['spans'], 'status'));
        $a = array_column($txs['job a']['spans'], 'status');
        self::assertSame(['internal_error', 'ok', 'ok', 'ok', 'ok'], $a, 'caught failure closed when the next query started');
        self::assertSame(['ok', 'ok', 'ok', 'ok'], array_column($txs['job b']['spans'], 'status'));
        foreach ($txs as $tx) {
            foreach ($tx['spans'] as $s) {
                self::assertArrayNotHasKey('db.repeat_count', $s['data'], '4 per job < 5; counts do not carry over');
            }
        }
        $counters = $this->app->make(Integration::class)->diagnostics()['database']['counters'];
        self::assertSame(11, $counters['spans'], 'the job without a transaction records nothing');
        self::assertSame(1, $counters['failed']);
        self::assertSame(0, $tracer->openSpans());
        self::assertSame(0, $tracer->trackedRoots());
        self::assertStringNotContainsString(DatabaseRoutes::BINDING_CANARY, json_encode($this->memory->envelopes(), JSON_THROW_ON_ERROR));
    }

    public function testNPlusOneInsideAJobTransaction(): void
    {
        DbJob::dispatch('n1', 7);
        self::assertSame(0, $this->work());
        $tx = $this->byName()['job n1'];
        self::assertSame([null, null, null, null, 5, 6, 7], array_map(static fn (array $s): ?int => $s['data']['db.repeat_count'] ?? null, $tx['spans']));
        self::assertSame('7', $tx['tags']['db.repeated_query_max']);
    }

    public function testThousandJobsKeepDatabaseStateAndMemoryBounded(): void
    {
        $integration = $this->app->make(Integration::class);
        $tracer = $integration->database();
        self::assertNotNull($tracer);
        $counting = $this->counting;
        self::assertNotNull($counting);
        $run = function (int $from, int $n): void {
            for ($i = $from; $i < $from + $n; $i++) {
                DbJob::dispatch('j' . $i, 3, $i % 4 === 0);
            }
            self::assertSame(0, $this->work());
        };
        $run(0, 100); // warm-up
        gc_collect_cycles();
        $m1 = memory_get_usage();
        $run(100, 450);
        gc_collect_cycles();
        $m2 = memory_get_usage();
        $run(550, 450);
        gc_collect_cycles();
        $m3 = memory_get_usage();

        $c = $integration->diagnostics()['database']['counters'];
        self::assertSame(1000 * 3 + 250, $c['spans']);
        self::assertSame(250, $c['failed']);
        self::assertSame(0, $tracer->openSpans());
        self::assertSame(0, $tracer->trackedRoots());
        self::assertSame(1000, $counting->sends, 'one transaction envelope per job');
        fwrite(STDERR, \sprintf("[db queue 1000 jobs] memory after 100/550/1000 jobs: %d / %d / %d bytes\n", $m1, $m2, $m3));
        self::assertLessThan(2 * 1024 * 1024, $m3 - $m2);
        self::assertLessThan(($m2 - $m1) + 512 * 1024, $m3 - $m2);
    }
}

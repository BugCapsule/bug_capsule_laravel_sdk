<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\DatabaseRoutes;
use BugCapsule\Laravel\Tests\Support\DbJob;
use BugCapsule\Laravel\Tests\Support\Models\Author;
use BugCapsule\Laravel\Tests\Support\QueueTestCase;
use BugCapsule\Laravel\Tests\Support\SharedTransaction;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * With queue.tracing off (runJob(), no attempt transaction), the per-job
 * boundary reset (start and end of each job in `queue:work`) is the only
 * cleanup when an app-owned transaction stays open across jobs and a job
 * leaves a DB transaction open: each job starts and ends clean.
 */
final class DatabaseScopeResetQueueTracingOffTest extends QueueTestCase
{
    protected function defineEnvironment($app): void
    {
        $this->bugcapsule = ['queue' => ['enabled' => true, 'tracing' => false, 'propagate' => true, 'horizon' => true]];
        parent::defineEnvironment($app);
    }

    protected function setUp(): void
    {
        parent::setUp();
        DatabaseRoutes::createSchema();
        DatabaseRoutes::seed();
    }

    protected function tearDown(): void
    {
        if ($this->app !== null && DB::transactionLevel() > 0) {
            DB::rollBack(0);
        }
        SharedTransaction::$tx = null;
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function sharedPayload(): array
    {
        if (DB::transactionLevel() > 0) {
            DB::rollBack(0);
        }
        SharedTransaction::finish();
        $this->app->make(Integration::class)->flush();
        $txs = array_column($this->transactions(), null, 'name');
        self::assertArrayHasKey('shared batch', $txs);

        return $txs['shared batch'];
    }

    /**
     * @param array<string, mixed> $tx
     * @return list<array<string, mixed>>
     */
    private static function spans(array $tx, string $op = 'db.sql.query'): array
    {
        return array_values(array_filter($tx['spans'] ?? [], static fn (array $s): bool => ($s['op'] ?? null) === $op));
    }

    /** @param list<array<string, mixed>> $spans @return list<int> */
    private static function repeats(array $spans): array
    {
        return array_values(array_filter(array_map(static fn (array $s): ?int => $s['data']['db.repeat_count'] ?? null, $spans)));
    }

    public function testConsecutiveJobsDoNotInheritOpenSpansCountsOrTags(): void
    {
        $tracer = $this->app->make(Integration::class)->database();
        self::assertNotNull($tracer);
        $seen = [];
        Event::listen(JobProcessing::class, static function () use ($tracer, &$seen): void {
            $seen[] = [$tracer->openSpans(), $tracer->trackedRoots()];
        });
        DbJob::dispatch('leaves', 3, false, false, true, true, true);
        DbJob::dispatch('next', 3, false, false, false, true);
        self::assertSame(0, $this->work());

        self::assertSame([[0, 0], [0, 0]], $seen, 'each job starts with nothing open and no counts');
        $shared = $this->sharedPayload();
        self::assertSame(['cancelled'], array_column(self::spans($shared, 'db.sql.transaction'), 'status'), 'closed at the end of the job that left it open');
        self::assertSame(['ok', 'ok', 'ok', 'internal_error', 'ok', 'ok', 'ok'], array_column(self::spans($shared), 'status'));
        self::assertSame([], self::repeats(self::spans($shared)), '3 + 3 of one shape, counted per job');
        self::assertArrayNotHasKey('db.repeated_query_max', $shared['tags']);
    }

    public function testTheJobStartResetDropsStateFromBeforeTheJob(): void
    {
        // Work in the shared transaction outside any job (e.g. before the worker loop).
        SharedTransaction::run(static function (): void {
            for ($i = 0; $i < 4; $i++) {
                Author::query()->whereKey(1)->first();
            }
        });
        DbJob::dispatch('after', 4, false, false, false, true);
        self::assertSame(0, $this->work());

        $spans = self::spans($this->sharedPayload());
        self::assertCount(8, $spans);
        self::assertSame([], self::repeats($spans), 'the job starts with fresh counts (4 + 4 would give 5..8)');
    }

    public function testTheJobEndResetLeavesNothingAfterTheLastJob(): void
    {
        $tracer = $this->app->make(Integration::class)->database();
        self::assertNotNull($tracer);
        DbJob::dispatch('last', 2, false, false, true, true, true);
        self::assertSame(0, $this->work());

        self::assertSame(1, DB::transactionLevel(), 'the job left its DB transaction open');
        self::assertSame(0, $tracer->openSpans(), 'closed at the end of the job, not left for a next job');
        self::assertSame(0, $tracer->trackedRoots());
        $shared = $this->sharedPayload();
        self::assertSame(['cancelled'], array_column(self::spans($shared, 'db.sql.transaction'), 'status'));
        self::assertSame(['ok', 'ok', 'internal_error'], array_column(self::spans($shared), 'status'));
        self::assertSame(1, $this->app->make(Integration::class)->diagnostics()['database']['counters']['abandoned']);
    }
}

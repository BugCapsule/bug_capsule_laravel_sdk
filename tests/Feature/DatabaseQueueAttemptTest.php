<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\DatabaseRoutes;
use BugCapsule\Laravel\Tests\Support\DbJob;
use BugCapsule\Laravel\Tests\Support\QueueTestCase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;

/**
 * Database spans together with queue attempt transactions (`queue.tracing`
 * on, the default): the queries of a job that opens no transaction of its
 * own are recorded in its `queue.process` attempt transaction, together
 * with the database driver's own bookkeeping inside the attempt (deleting
 * the job row), and each attempt is a database scope: nothing open or
 * counted carries over to the next attempt. DatabaseScopeResetQueueTest
 * covers the boundary reset itself with attempt transactions on.
 */
final class DatabaseQueueAttemptTest extends QueueTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DatabaseRoutes::createSchema();
        DatabaseRoutes::seed();
    }

    /** @return list<array<string, mixed>> the DbJob attempt transactions, in send order */
    private function attempts(): array
    {
        return array_values(array_filter($this->transactions(), static fn (array $tx): bool => ($tx['op'] ?? null) === 'queue.process' && $tx['name'] === DbJob::class));
    }

    /**
     * @param array<string, mixed> $tx
     * @return list<array<string, mixed>>
     */
    private static function queries(array $tx): array
    {
        return array_values(array_filter($tx['spans'] ?? [], static fn (array $s): bool => ($s['op'] ?? null) === 'db.sql.query'));
    }

    /** Query spans the database queue driver itself adds to an attempt (a job with no queries). */
    private function driverQueries(): int
    {
        DbJob::dispatch('empty', 0, false, false);
        self::assertSame(0, $this->work());
        $attempts = $this->attempts();
        self::assertCount(1, $attempts);
        $ops = array_map(static fn (array $s): string => $s['data']['db.operation'] ?? '', self::queries($attempts[0]));
        self::assertContains('DELETE', $ops, 'the driver deletes the job row inside the attempt');
        $this->memory->reset();

        return \count($ops);
    }

    public function testAJobWithoutItsOwnTransactionIsRecordedInItsAttempt(): void
    {
        $driver = $this->driverQueries();
        $tracer = $this->app->make(Integration::class)->database();
        self::assertNotNull($tracer);
        DbJob::dispatch('plain', 3, true, false);
        self::assertSame(0, $this->work());

        $attempts = $this->attempts();
        self::assertCount(1, $attempts, 'one attempt transaction, no other transaction');
        self::assertCount(1, $this->transactions());
        $tx = $attempts[0];
        self::assertSame('ok', $tx['tags']['queue.outcome']);
        $queries = self::queries($tx);
        self::assertCount(1 + 3 + $driver, $queries, 'caught failure + 3 job queries + driver bookkeeping');
        self::assertSame(['internal_error', 'ok', 'ok', 'ok'], array_column(\array_slice($queries, 0, 4), 'status'));
        foreach ($tx['spans'] as $s) {
            self::assertSame($tx['spanId'], $s['parentSpanId'], 'children of the attempt');
            self::assertSame('sqlite', $s['data']['db.system']);
        }
        self::assertSame(0, $tracer->openSpans());
        self::assertSame(0, $tracer->trackedRoots());
        self::assertStringNotContainsString(DatabaseRoutes::BINDING_CANARY, json_encode($this->memory->envelopes(), JSON_THROW_ON_ERROR));
    }

    public function testConsecutiveAttemptsDoNotShareOpenSpansOrRepeatCounts(): void
    {
        $tracer = $this->app->make(Integration::class)->database();
        self::assertNotNull($tracer);
        $seen = [];
        Event::listen(JobProcessing::class, static function () use ($tracer, &$seen): void {
            $seen[] = [$tracer->openSpans(), $tracer->trackedRoots()];
        });
        DbJob::dispatch('a', 4, false, false);
        DbJob::dispatch('b', 4, false, false);
        DbJob::dispatch('n1', 7, false, false);
        self::assertSame(0, $this->work());

        self::assertSame([[0, 0], [0, 0], [0, 0]], $seen, 'each attempt starts with nothing open and no counts');
        $attempts = $this->attempts();
        self::assertCount(3, $attempts);
        foreach ([0, 1] as $i) {
            self::assertSame([], array_values(array_filter(array_map(static fn (array $s): ?int => $s['data']['db.repeat_count'] ?? null, self::queries($attempts[$i])))), '4 per attempt < 5: counts do not carry over');
            self::assertArrayNotHasKey('db.repeated_query_max', $attempts[$i]['tags']);
        }
        $n1 = array_values(array_filter(array_map(static fn (array $s): ?int => $s['data']['db.repeat_count'] ?? null, self::queries($attempts[2]))));
        self::assertSame([5, 6, 7], $n1);
        self::assertSame('7', $attempts[2]['tags']['db.repeated_query_max']);
        self::assertSame(0, $tracer->openSpans());
        self::assertSame(0, $tracer->trackedRoots());
    }

    public function testAJobsOwnTransactionKeepsItsQueries(): void
    {
        $driver = $this->driverQueries();
        DbJob::dispatch('own', 3);
        self::assertSame(0, $this->work());

        $byName = array_column($this->transactions(), null, 'name');
        self::assertSame(['job own', DbJob::class], array_keys($byName));
        self::assertCount(3, self::queries($byName['job own']), "the job's queries stay in the job's transaction");
        self::assertCount($driver, self::queries($byName[DbJob::class]), 'the attempt has only the driver bookkeeping');
    }

    public function testManyAttemptsLeaveNoDatabaseState(): void
    {
        $driver = $this->driverQueries();
        $integration = $this->app->make(Integration::class);
        $before = $integration->diagnostics()['database']['counters']['spans'];
        for ($i = 0; $i < 200; $i++) {
            DbJob::dispatch('j' . $i, 3, $i % 4 === 0, false);
        }
        self::assertSame(0, $this->work());

        self::assertCount(200, $this->attempts());
        $c = $integration->diagnostics()['database']['counters'];
        self::assertSame(200 * (3 + $driver) + 50, $c['spans'] - $before);
        self::assertSame(0, $integration->database()?->openSpans());
        self::assertSame(0, $integration->database()?->trackedRoots());
    }
}

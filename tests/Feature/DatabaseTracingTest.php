<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Database\QueryTracer;
use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\DatabaseTestCase;
use BugCapsule\Laravel\Tests\Support\Models\Author;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/** Spans, failures, cancellation, DB transactions and scopes of the database integration. */
final class DatabaseTracingTest extends DatabaseTestCase
{
    private static function micros(string $iso): float
    {
        $d = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.u\Z', $iso, new \DateTimeZone('UTC'));
        self::assertNotFalse($d, $iso);

        return (float) $d->format('U.u') * 1e6;
    }

    /** @param array<string, mixed> $span */
    private static function ms(array $span): float
    {
        return (self::micros($span['timestamp']) - self::micros($span['startTimestamp'])) / 1000;
    }

    /** @return array<string, int> */
    private function counters(): array
    {
        return $this->app->make(Integration::class)->diagnostics()['database']['counters'];
    }

    /** @return array<string, mixed> */
    private function coreTracing(): array
    {
        return $this->app->make(Integration::class)->client()?->diagnostics()['tracing']['counters'] ?? [];
    }

    public function testQueriesOutsideAnyTransactionRecordNothing(): void
    {
        // setUp created the schema and seeded 18 rows: no active span then.
        Author::query()->count();
        self::assertSame(0, $this->counters()['spans']);
        self::assertSame([], $this->transactions());
    }

    public function testWritesAndReadsGiveOneSpanEachWithOperationAndTiming(): void
    {
        $this->get('/db/write')->assertOk();
        $tx = $this->onlyTransaction();
        $db = self::spans($tx);
        self::assertSame(['INSERT', 'UPDATE', 'INSERT', 'DELETE', 'SELECT'], array_column($db, 'description'));
        $txStart = self::micros($tx['startTimestamp']);
        $txEnd = self::micros($tx['timestamp']);
        $previousEnd = $txStart;
        foreach ($db as $span) {
            self::assertSame('ok', $span['status']);
            self::assertSame($span['description'], $span['data']['db.operation']);
            self::assertSame('sqlite', $span['data']['db.system']);
            self::assertSame($tx['spanId'], $span['parentSpanId']);
            $start = self::micros($span['startTimestamp']);
            $end = self::micros($span['timestamp']);
            self::assertGreaterThanOrEqual($previousEnd, $start, 'sequential queries do not overlap');
            self::assertGreaterThanOrEqual($start, $end);
            self::assertLessThanOrEqual($txEnd, $end);
            $previousEnd = $end;
        }
        self::assertSame(5, $this->counters()['spans']);
        self::assertSame(0, $this->coreTracing()['duplicateFinish'] ?? 0);
    }

    public function testSpanDurationCoversTheQueryTimeLaravelMeasured(): void
    {
        $laravelMs = null;
        Event::listen(QueryExecuted::class, static function (QueryExecuted $e) use (&$laravelMs): void {
            $laravelMs = $e->time;
        });
        $this->get('/db/slow')->assertOk()->assertJson(['n' => 400000]);
        $db = self::spans($this->onlyTransaction());
        self::assertCount(1, $db);
        self::assertIsFloat($laravelMs);
        $spanMs = self::ms($db[0]);
        self::assertGreaterThan(1.0, $laravelMs, 'the query is measurable');
        // Starts before Laravel's own clock (beforeExecuting) and ends after it (QueryExecuted).
        self::assertGreaterThanOrEqual($laravelMs - 0.02, $spanMs);
        self::assertLessThan($laravelMs + 50.0, $spanMs, 'overhead on a loaded machine');
    }

    public function testUncaughtQueryExceptionEndsItsSpanOnceWithAnErrorAndIsReportedOnce(): void
    {
        $response = $this->get('/db/fail');
        $response->assertStatus(500);
        self::assertInstanceOf(\Illuminate\Database\QueryException::class, $response->exception);

        $tx = $this->onlyTransaction();
        self::assertSame('internal_error', $tx['status']);
        $db = self::spans($tx);
        self::assertCount(1, $db);
        self::assertSame('internal_error', $db[0]['status']);
        self::assertSame(['db.system' => 'sqlite', 'db.operation' => 'SELECT'], $db[0]['data']);

        $events = $this->events();
        self::assertCount(1, $events, 'the existing reportable() path reports it once');
        self::assertSame('QueryException', substr($events[0]['exception']['values'][array_key_last($events[0]['exception']['values'])]['type'], -14));
        self::assertSame(1, $this->counters()['failed']);
        self::assertSame(0, $this->coreTracing()['duplicateFinish'] ?? 0);
        self::assertSame(0, $this->coreTracing()['unfinishedSpans'] ?? 0, 'closed by the package, not left to the transaction end');
    }

    public function testCaughtFailureWithoutAnotherQueryIsClosedAtTheEndOfTheRequest(): void
    {
        $this->get('/db/fail-caught')->assertOk()->assertSee('caught QueryException');
        $tx = $this->onlyTransaction();
        self::assertSame('ok', $tx['status']);
        $db = self::spans($tx);
        self::assertCount(1, $db);
        self::assertSame('internal_error', $db[0]['status']);
        self::assertSame([], $this->events(), 'a caught exception is not an event');
        self::assertSame(0, $this->coreTracing()['unfinishedSpans'] ?? 0);
        self::assertSame(0, $this->app->make(Integration::class)->database()?->openSpans());
    }

    public function testCaughtFailureIsClosedWhenTheNextQueryStarts(): void
    {
        $this->get('/db/fail-then-query')->assertOk()->assertJson(['authors' => 6]);
        $db = self::spans($this->onlyTransaction());
        self::assertSame(['internal_error', 'ok'], array_column($db, 'status'));
        self::assertLessThanOrEqual(self::micros($db[1]['startTimestamp']), self::micros($db[0]['timestamp']));
    }

    public function testCommittedTransactionIsASpanAroundItsQueries(): void
    {
        $this->get('/db/tx-commit')->assertOk();
        $tx = $this->onlyTransaction();
        $t = self::spans($tx, QueryTracer::OP_TRANSACTION);
        self::assertCount(1, $t);
        self::assertSame('TRANSACTION', $t[0]['description']);
        self::assertSame('ok', $t[0]['status']);
        self::assertSame(['db.system' => 'sqlite'], $t[0]['data']);
        $q = self::spans($tx);
        self::assertSame(['INSERT'], array_column($q, 'description'));
        self::assertSame($tx['spanId'], $q[0]['parentSpanId'], 'query spans are siblings of the transaction span');
        self::assertGreaterThanOrEqual(self::micros($t[0]['startTimestamp']), self::micros($q[0]['startTimestamp']));
        self::assertLessThanOrEqual(self::micros($t[0]['timestamp']), self::micros($q[0]['timestamp']));
    }

    public function testRolledBackTransactionIsAbortedAndTheExceptionIsUnchanged(): void
    {
        $response = $this->get('/db/tx-rollback');
        $response->assertStatus(500);
        self::assertInstanceOf(\BugCapsule\Laravel\Tests\Support\FixtureException::class, $response->exception);
        self::assertSame(6, Author::query()->count(), 'rolled back');
        $tx = $this->onlyTransaction();
        self::assertSame(['aborted'], array_column(self::spans($tx, QueryTracer::OP_TRANSACTION), 'status'));
        self::assertSame(['ok'], array_column(self::spans($tx), 'status'));
        self::assertCount(1, $this->events());
    }

    public function testSavepointRollbackInsideACommittedTransaction(): void
    {
        $this->get('/db/tx-nested')->assertOk()->assertJson(['authors' => 7]);
        $tx = $this->onlyTransaction();
        $t = self::spans($tx, QueryTracer::OP_TRANSACTION);
        self::assertSame(['TRANSACTION', 'SAVEPOINT'], array_column($t, 'description'));
        self::assertSame(['ok', 'aborted'], array_column($t, 'status'));
        $q = self::spans($tx);
        self::assertSame(['INSERT', 'INSERT', 'SELECT'], array_column($q, 'description'));
        self::assertSame(['ok', 'internal_error', 'ok'], array_column($q, 'status'));
        self::assertSame(0, $this->counters()['abandoned']);
    }

    public function testAbandonedTransactionIsCancelledAndDoesNotReachTheNextRequest(): void
    {
        $this->get('/db/tx-abandoned')->assertOk();
        self::assertSame(1, DB::transactionLevel(), 'the app left it open');
        DB::rollBack();
        $this->get('/db/eager')->assertOk();

        [$first, $second] = $this->transactions();
        self::assertSame(['cancelled'], array_column(self::spans($first, QueryTracer::OP_TRANSACTION), 'status'));
        self::assertSame(['ok'], array_column(self::spans($first), 'status'));
        self::assertSame([], self::spans($second, QueryTracer::OP_TRANSACTION));
        self::assertCount(2, self::spans($second));
        self::assertSame(1, $this->counters()['abandoned']);
    }

    public function testQueriesInsideAnAppSpanAreItsChildren(): void
    {
        $this->get('/db/in-span')->assertOk()->assertJson(['n' => 6]);
        $tx = $this->onlyTransaction();
        $app = self::spans($tx, 'app.work');
        self::assertCount(1, $app);
        $db = self::spans($tx);
        self::assertCount(1, $db);
        self::assertSame($app[0]['spanId'], $db[0]['parentSpanId']);
    }

    public function testAppTransactionInsideARequestOwnsItsQueriesAndCounts(): void
    {
        $this->bugcapsule = [];
        $this->get('/db/nested-tx')->assertOk()->assertJson(['inner' => 6]);
        $txs = $this->transactions();
        self::assertCount(2, $txs);
        $byName = array_column($txs, null, 'name');
        $request = $byName['GET /db/nested-tx'];
        $inner = $byName['report build'];
        self::assertCount(1, self::spans($request));
        self::assertCount(6, self::spans($inner));
        self::assertSame([5, 6], array_values(array_filter(array_map(static fn (array $s): ?int => $s['data']['db.repeat_count'] ?? null, self::spans($inner)))));
        self::assertSame('6', $inner['tags']['db.repeated_query_max'] ?? null);
        self::assertArrayNotHasKey('db.repeated_query_max', $request['tags']);
    }

    public function testAppTransactionOutsideARequest(): void
    {
        BugCapsule::startTransaction(['name' => 'nightly import', 'op' => 'task'], static function (): void {
            Author::query()->count();
            DB::transaction(static fn () => Author::query()->create(['name' => 'imported']));
        });
        $this->app->make(Integration::class)->flush();
        $tx = $this->onlyTransaction();
        self::assertSame(['SELECT', 'INSERT'], array_column(self::spans($tx), 'description'));
        self::assertSame(['ok'], array_column(self::spans($tx, QueryTracer::OP_TRANSACTION), 'status'));
    }

    public function testInterleavedTransactionsKeepTheirOwnSpansAndCounts(): void
    {
        $client = $this->app->make(Integration::class)->client();
        self::assertNotNull($client);
        $a = $client->startTransaction(['name' => 'job a', 'op' => 'task']);
        $b = $client->startTransaction(['name' => 'job b', 'op' => 'task']);
        for ($i = 0; $i < 4; $i++) {
            $client->withActiveSpan($a, static fn () => Author::query()->whereKey(1)->first());
            $client->withActiveSpan($b, static fn () => Author::query()->whereKey(2)->first());
        }
        $a->finish();
        $b->finish();
        $this->app->make(Integration::class)->flush();
        $txs = array_column($this->transactions(), null, 'name');
        foreach (['job a', 'job b'] as $name) {
            $spans = self::spans($txs[$name]);
            self::assertCount(4, $spans);
            foreach ($spans as $s) {
                self::assertSame($txs[$name]['spanId'], $s['parentSpanId']);
                self::assertArrayNotHasKey('db.repeat_count', $s['data'], 'counted per transaction: 4 < 5');
            }
        }
    }

    public function testTwoRequestsDoNotShareRepeatCounts(): void
    {
        $this->get('/db/n-plus-one')->assertOk();
        $this->get('/db/n-plus-one')->assertOk();
        foreach ($this->transactions() as $tx) {
            self::assertSame('6', $tx['tags']['db.repeated_query_max']);
            self::assertSame('1', $tx['tags']['db.repeated_query_shapes']);
        }
        self::assertSame(0, $this->app->make(Integration::class)->database()?->trackedRoots());
    }

    public function testNPlusOneIsFlaggedOnceTheThresholdIsReached(): void
    {
        $this->get('/db/n-plus-one')->assertOk()->assertJson(['counts' => [2, 2, 2, 2, 2, 2]]);
        $tx = $this->onlyTransaction();
        $db = self::spans($tx);
        self::assertCount(7, $db, '1 + N');
        $repeat = array_map(static fn (array $s): ?int => $s['data']['db.repeat_count'] ?? null, $db);
        self::assertSame([null, null, null, null, null, 5, 6], $repeat);
        self::assertSame('6', $tx['tags']['db.repeated_query_max']);
        self::assertSame('1', $tx['tags']['db.repeated_query_shapes']);
        self::assertSame(1, $this->counters()['repeatedShapes']);
    }

    public function testEagerLoadingAndDistinctQueriesAreNotFlagged(): void
    {
        $this->get('/db/eager')->assertOk();
        $this->get('/db/distinct/12')->assertOk();
        foreach ($this->transactions() as $tx) {
            foreach (self::spans($tx) as $s) {
                self::assertArrayNotHasKey('db.repeat_count', $s['data']);
            }
            self::assertArrayNotHasKey('db.repeated_query_max', $tx['tags']);
        }
        self::assertSame(0, $this->counters()['repeatedShapes']);
    }

    public function testSpanLimitDropsExtraSpansButKeepsCounting(): void
    {
        $this->get('/db/repeat/150')->assertOk()->assertJson(['found' => 150]);
        $tx = $this->onlyTransaction();
        self::assertCount(100, $tx['spans'], 'core limit');
        self::assertSame(50, $tx['contexts']['bugcapsule']['truncated']['spans']);
        self::assertSame('150', $tx['tags']['db.repeated_query_max']);
        self::assertSame(100, $this->counters()['spans']);
        self::assertSame(0, $this->app->make(Integration::class)->database()?->openSpans());
    }

    public function testCursorAndPretend(): void
    {
        $this->get('/db/cursor')->assertOk()->assertJson(['n' => 6]);
        $this->get('/db/pretend')->assertOk()->assertJson(['pretended' => 1]);
        [$cursor, $pretend] = $this->transactions();
        self::assertSame(['ok'], array_column(self::spans($cursor), 'status'));
        self::assertSame([], self::spans($pretend), 'a dry run executes nothing');
    }

    public function testUnsampledRequestRecordsNothing(): void
    {
        $this->app->make(Integration::class)->close();
        BugCapsule::close(0.0);
        $this->bugcapsule = ['traces_sample_rate' => 0.000000001, 'database' => ['enabled' => true, 'models' => [Author::class], 'repeat_threshold' => 5]];
        $this->refreshApplication();
        \BugCapsule\Laravel\Tests\Support\DatabaseRoutes::createSchema();
        \BugCapsule\Laravel\Tests\Support\DatabaseRoutes::seed();
        self::assertTrue($this->app->make(Integration::class)->diagnostics()['database']['registered']);
        $this->get('/db/n-plus-one')->assertOk();
        self::assertSame([], $this->transactions());
        self::assertSame(0, $this->counters()['spans']);
        self::assertSame(0, $this->counters()['modelLookups'], 'cheap early return: no stack inspection, no counting');
        self::assertSame(0, $this->app->make(Integration::class)->database()?->trackedRoots());
    }

    public function testConnectionWithoutEventDispatcherIsSkipped(): void
    {
        DB::connection()->unsetEventDispatcher();
        $this->get('/db/eager')->assertOk();
        self::assertSame([], self::spans($this->onlyTransaction()));
        self::assertSame(0, $this->counters()['failed'], 'not mistaken for failures');
    }
}

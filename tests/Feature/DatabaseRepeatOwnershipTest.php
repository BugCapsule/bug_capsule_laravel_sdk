<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Database\QueryTracer;
use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\DatabaseTestCase;
use BugCapsule\Laravel\Tests\Support\Models\Author;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\DB;

/**
 * QA r1 F-1, F-3 to F-6: N+1 counts belong to the transaction that owns
 * the query, whatever child span is active; bounded maps evict without
 * losing the request's counts; shape keys include the connection; failed
 * spans end when the handler sees the exception; stale DB-transaction
 * levels are closed.
 */
final class DatabaseRepeatOwnershipTest extends DatabaseTestCase
{
    /** @param list<array<string, mixed>> $spans @return list<?int> */
    private static function repeats(array $spans): array
    {
        return array_map(static fn (array $s): ?int => $s['data']['db.repeat_count'] ?? null, $spans);
    }

    /** @return array<string, int> */
    private function counters(): array
    {
        return $this->app->make(Integration::class)->diagnostics()['database']['counters'];
    }

    private static function micros(string $iso): float
    {
        $d = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.u\Z', $iso, new \DateTimeZone('UTC'));
        self::assertNotFalse($d);

        return (float) $d->format('U.u') * 1e6;
    }

    /** QA-A QaAEdgeProbeTest case 1. */
    public function testCountsSpanAnAppTransactionAndItsChildSpans(): void
    {
        BugCapsule::startTransaction(['name' => 'batch', 'op' => 'task'], static function (): void {
            Author::query()->whereKey(1)->first();
            Author::query()->whereKey(2)->first();
            BugCapsule::startSpan(['op' => 'step', 'description' => 'loop'], static function (): void {
                for ($i = 3; $i <= 6; $i++) {
                    Author::query()->whereKey($i)->first();
                }
            });
        });
        $this->app->make(Integration::class)->flush();
        $tx = $this->onlyTransaction();
        self::assertSame([null, null, null, null, 5, 6], self::repeats(self::spans($tx)));
        self::assertSame('6', $tx['tags'][QueryTracer::TAG_REPEAT_MAX] ?? null);
        self::assertSame('1', $tx['tags'][QueryTracer::TAG_REPEAT_SHAPES] ?? null);
    }

    /** QA-A QaAEdgeProbeTest case 2. */
    public function testAppTransactionInsideARequestOwnsTheCountsOfItsStepSpan(): void
    {
        $this->get('/db/app-tx-step')->assertOk()->assertJson(['inner' => 6]);
        $byName = array_column($this->transactions(), null, 'name');
        $inner = $byName['report build'];
        $request = $byName['GET /db/app-tx-step'];
        self::assertSame([null, null, null, null, 5, 6], self::repeats(self::spans($inner)));
        self::assertSame('6', $inner['tags'][QueryTracer::TAG_REPEAT_MAX] ?? null);
        self::assertArrayNotHasKey(QueryTracer::TAG_REPEAT_MAX, $request['tags']);
        self::assertCount(1, self::spans($request));
    }

    public function testNestedSpansOfTheRequestCountForTheRequest(): void
    {
        $this->get('/db/request-steps')->assertOk();
        $tx = $this->onlyTransaction();
        self::assertSame([null, null, null, null, 5, 6], self::repeats(self::spans($tx)));
        self::assertSame('6', $tx['tags'][QueryTracer::TAG_REPEAT_MAX] ?? null);
    }

    /** F-4 / Q6: bounded, and the request's counts survive the overflow. */
    public function testRootOverflowEvictsOneEntryAndKeepsTheRequestCounts(): void
    {
        $this->get('/db/many-roots/20')->assertOk()->assertJson(['maxTracked' => QueryTracer::MAX_ROOTS]);
        $request = array_column($this->transactions(), null, 'name')['GET /db/many-roots/{k}'];
        self::assertSame('7', $request['tags'][QueryTracer::TAG_REPEAT_MAX] ?? null, 'counted across the overflow');
        self::assertSame([null, null, null, null, 5, 6], \array_slice(self::repeats(self::spans($request)), 0, 6));
        self::assertSame(7, self::repeats(self::spans($request))[6]);
        // 1 request + 20 app transactions, at most 16 at a time: 5 evictions, never the request.
        self::assertSame(5, $this->counters()['rootEvictions']);
    }

    /** F-3 / Q2: the shape map per transaction is capped. */
    public function testShapeMapIsCappedPerTransaction(): void
    {
        BugCapsule::startTransaction(['name' => 'many shapes', 'op' => 'task'], static function (): void {
            for ($i = 0; $i < QueryTracer::MAX_SHAPES + 100; $i++) {
                DB::select('select ' . $i . ' + 1');
            }
        });
        self::assertSame(100, $this->counters()['shapeOverflow']);
    }

    /** F-6 / Q5: the same SQL on two connections is two shapes. */
    public function testShapesAreCountedPerConnection(): void
    {
        $this->app['config']->set('database.connections.side', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        BugCapsule::startTransaction(['name' => 'two connections', 'op' => 'task'], static function (): void {
            for ($i = 0; $i < 3; $i++) {
                DB::select('select 1');
                DB::connection('side')->select('select 1');
            }
        });
        $this->app->make(Integration::class)->flush();
        $tx = $this->onlyTransaction();
        self::assertCount(6, self::spans($tx));
        self::assertSame(array_fill(0, 6, null), self::repeats(self::spans($tx)), '3 + 3, not 6 of one shape');
        self::assertArrayNotHasKey(QueryTracer::TAG_REPEAT_MAX, $tx['tags']);
    }

    /** F-5 / Q8: an uncaught failed query span ends when the exception reaches the handler. */
    public function testUncaughtFailureEndsWhenTheHandlerSeesIt(): void
    {
        // Runs after the package's callback: the request ends at least 80 ms later.
        $this->app->make(ExceptionHandler::class)->reportable(static function (\Throwable $e): void {
            usleep(80_000);
        });
        $this->get('/db/fail')->assertStatus(500);
        $tx = $this->onlyTransaction();
        $failed = self::spans($tx)[0];
        self::assertSame('internal_error', $failed['status']);
        $gapMs = (self::micros($tx['timestamp']) - self::micros($failed['timestamp'])) / 1000;
        self::assertGreaterThan(70.0, $gapMs, 'closed by settleAll() in reportException, not at the end of the request');
    }

    /** F-6 / Q9: a level that ended without an event is closed as cancelled when the next one begins. */
    public function testDbTransactionEndedWithoutAnEventIsClosedAtTheNextBegin(): void
    {
        $this->get('/db/commit-fails')->assertOk()->assertJson(['failed' => 'PDOException', 'n' => 6, 'level' => 0]);
        $t = self::spans($this->onlyTransaction(), QueryTracer::OP_TRANSACTION);
        self::assertSame(['cancelled', 'ok'], array_column($t, 'status'));
        self::assertSame(1, $this->counters()['abandoned']);
    }
}

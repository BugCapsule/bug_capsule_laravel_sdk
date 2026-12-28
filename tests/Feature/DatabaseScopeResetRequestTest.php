<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\DatabaseTestCase;
use BugCapsule\Laravel\Tests\Support\Models\Author;
use BugCapsule\Laravel\Tests\Support\SharedTransaction;
use Illuminate\Support\Facades\DB;

/**
 * The request boundary reset is the only cleanup when an app-owned
 * transaction stays open across requests: request N+1 must not inherit
 * open spans, query-shape counts or repeat tags from request N (or from
 * work done before it).
 */
final class DatabaseScopeResetRequestTest extends DatabaseTestCase
{
    public function testUnusedQueryTracerNeedsNoMapsAcrossScopeChanges(): void
    {
        $tracer = new \BugCapsule\Laravel\Database\QueryTracer(
            $this->app->make(Integration::class), [], 5
        );
        for ($i = 0; $i < 3; ++$i) {
            $tracer->settleAll();
            $tracer->endScope();
            self::assertSame(0, $tracer->openSpans());
            self::assertSame(0, $tracer->trackedRoots());
            foreach (['connections', 'repeats', 'roots', 'hooked'] as $field) {
                self::assertFalse((new \ReflectionProperty($tracer, $field))->isInitialized($tracer));
            }
        }
    }

    protected function tearDown(): void
    {
        if (DB::transactionLevel() > 0) {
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

    public function testConsecutiveRequestsDoNotInheritOpenSpansCountsOrTags(): void
    {
        $tracer = $this->app->make(Integration::class)->database();
        self::assertNotNull($tracer);

        $this->get('/db/shared-leave/3')->assertOk();
        self::assertSame(1, DB::transactionLevel(), 'the app left its DB transaction open');
        self::assertSame(0, $tracer->openSpans(), 'request end closed the open DB transaction span and the failed query span');
        self::assertSame(0, $tracer->trackedRoots(), 'request end dropped the shape counts');

        $this->get('/db/shared/3')->assertOk();
        self::assertSame(0, $tracer->openSpans());

        $shared = $this->sharedPayload();
        self::assertSame(['cancelled'], array_column(self::spans($shared, 'db.sql.transaction'), 'status'));
        self::assertSame(['ok', 'ok', 'ok', 'internal_error', 'ok', 'ok', 'ok'], array_column(self::spans($shared), 'status'));
        foreach (self::spans($shared) as $s) {
            self::assertArrayNotHasKey('db.repeat_count', $s['data'], '3 + 3 queries of one shape, but counted per request (< 5)');
        }
        self::assertArrayNotHasKey('db.repeated_query_max', $shared['tags']);
        $c = $this->app->make(Integration::class)->diagnostics()['database']['counters'];
        self::assertSame(1, $c['abandoned']);
        self::assertSame(1, $c['failed']);
    }

    public function testStateFromBeforeARequestIsNotInherited(): void
    {
        SharedTransaction::run(static function (): void {
            for ($i = 0; $i < 4; $i++) {
                Author::query()->whereKey(1)->first();
            }
        });
        $this->get('/db/shared/4')->assertOk();

        $spans = self::spans($this->sharedPayload());
        self::assertCount(8, $spans);
        self::assertSame([], array_values(array_filter(array_map(static fn (array $s): ?int => $s['data']['db.repeat_count'] ?? null, $spans))), 'the request starts with fresh counts');
    }
}

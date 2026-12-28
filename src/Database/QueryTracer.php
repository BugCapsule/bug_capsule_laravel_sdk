<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Database;

use BugCapsule\Laravel\Integration;
use BugCapsule\Tracing\Span;
use BugCapsule\Tracing\Transaction;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;

/**
 * Database spans for Laravel's query builder and Eloquent (optional,
 * config bugcapsule.database).
 *
 * One "db.sql.query" span per query that runs through
 * Illuminate\Database\Connection::run(): started by a beforeExecuting
 * callback, finished on QueryExecuted. It is a child of the ACTIVE span
 * (the request transaction, a span or transaction the application opened);
 * without an active recording span nothing is done. DB transactions
 * (begin/commit/rollback, savepoints) are "db.sql.transaction" spans.
 *
 * Exported: the driver family (db.system), the first SQL keyword from a
 * fixed list (db.operation), the label of an allow-listed model (db.model)
 * and a repeat count for the N+1 indicator. Never: SQL text, bindings,
 * table or column names, connection names, DSNs, hosts, users, passwords,
 * database names or paths, model attributes. The query shape used for the
 * repeat count is a hash kept in memory only, per transaction, bounded.
 *
 * Laravel has no "query failed" event: a QueryException leaves run()
 * without QueryExecuted. Such a span is finished with "internal_error" at
 * the first point the package can prove the query is no longer running:
 * the next query or transaction event on that connection, the exception
 * reaching Laravel's handler, or the end of the request or queue job.
 *
 * Nothing here throws into the application or changes a query, its result
 * or its exception.
 *
 * @internal Created and wired by BugCapsuleServiceProvider; read its state
 * through Integration::diagnostics()['database'].
 */
final class QueryTracer
{
    public const OP_QUERY = 'db.sql.query';
    public const OP_TRANSACTION = 'db.sql.transaction';
    /** Open queries tracked per connection (nesting through listeners), and open DB transaction levels. */
    public const MAX_PENDING = 32;
    /** Distinct query shapes counted per transaction for the repeat indicator. */
    public const MAX_SHAPES = 500;
    /**
     * Transactions with repeat counts kept at the same time (reset per
     * request and job anyway). Beyond it the oldest entry that is not the
     * open request transaction is evicted (counter rootEvictions).
     */
    public const MAX_ROOTS = 16;
    /** Child span => owning transaction lookups cached at the same time. */
    public const MAX_ROOT_CACHE = 256;
    /** Parent links followed to find a span's transaction. */
    private const MAX_DEPTH = 64;
    /** Stack frames inspected to find the Eloquent model of a query (allow-list only). */
    public const MODEL_FRAMES = 40;
    /** Transaction tags of the N+1 indicator. */
    public const TAG_REPEAT_MAX = 'db.repeated_query_max';
    public const TAG_REPEAT_SHAPES = 'db.repeated_query_shapes';

    /** Laravel driver name => db.system (anything else: other_sql). */
    private const SYSTEMS = ['sqlite' => 'sqlite', 'mysql' => 'mysql', 'mariadb' => 'mariadb', 'pgsql' => 'postgresql', 'sqlsrv' => 'mssql'];
    /** First SQL keywords exported as db.operation (anything else: OTHER). */
    private const OPERATIONS = [
        'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'WITH', 'MERGE', 'UPSERT', 'CREATE', 'ALTER', 'DROP', 'TRUNCATE',
        'PRAGMA', 'SHOW', 'EXPLAIN', 'CALL', 'EXEC', 'SET', 'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RELEASE',
    ];
    private const CONNECTION = 'Illuminate\\Database\\Connection';

    /** @var \WeakMap<object, ConnectionState> per Connection object */
    private \WeakMap $connections;
    /** @var \WeakMap<object, true> connections that have the beforeExecuting callback */
    private \WeakMap $hooked;
    /** @var \WeakMap<Span, RepeatCounts> per owning transaction (or active span, see rootOf()) */
    private \WeakMap $repeats;
    /** @var \WeakMap<Span, Span> child span => its owning transaction */
    private \WeakMap $roots;
    /** Reads Span::$parent (core internal); false when this core build has no such property. */
    private static \ReflectionProperty|false|null $parentProperty = null;
    /** @var array{spans: int, failed: int, abandoned: int, transactions: int, repeatedShapes: int, shapeOverflow: int, modelLookups: int, connections: int, rootEvictions: int} */
    private array $counters = ['spans' => 0, 'failed' => 0, 'abandoned' => 0, 'transactions' => 0, 'repeatedShapes' => 0, 'shapeOverflow' => 0, 'modelLookups' => 0, 'connections' => 0, 'rootEvictions' => 0];

    /**
     * @param array<string, string> $models model class => label (allow-list)
     */
    public function __construct(
        private readonly Integration $integration,
        private readonly array $models,
        private readonly int $repeatThreshold,
    ) {
        // Allocate weak maps only when a connection or query actually uses them.
    }

    /** Adds the beforeExecuting callback to a connection, once per connection object. */
    public function attach(mixed $connection): void
    {
        $class = self::CONNECTION;
        if (!$connection instanceof $class || isset($this->hooked[$connection])) {
            return;
        }
        try {
            $this->hooked ??= new \WeakMap();
            $this->hooked[$connection] = true;
            $this->counters['connections']++;
            $tracer = $this;
            $connection->beforeExecuting(static function (mixed $query, mixed $bindings, mixed $connection) use ($tracer): void {
                $tracer->queryStarting($query, $connection);
            });
        } catch (\Throwable) {
            // never break the application
        }
    }

    /** @internal beforeExecuting callback: starts the query span. */
    public function queryStarting(mixed $sql, mixed $connection): void
    {
        try {
            $client = $this->integration->client();
            $active = $client?->getActiveSpan();
            if ($client === null || $active === null || !$active->isRecording() || !$client->isEnabled() || !\is_string($sql)) {
                return;
            }
            $class = self::CONNECTION;
            if (!$connection instanceof $class || $connection->pretending() || $connection->getEventDispatcher() === null) {
                return; // a dry run, or no QueryExecuted would ever end the span
            }
            $state = $this->state($connection);
            if ($state->queries !== []) {
                // Our own run() frame is on the stack: one alive query more than the open ones.
                $this->settle($connection, $state, 1);
            }
            if (\count($state->queries) >= self::MAX_PENDING) {
                return;
            }
            $key = self::shape($sql, $connection);
            $operation = self::operation($sql);
            $model = $this->models !== [] ? $this->model() : null;
            $repeat = $this->countShape($active, $key);
            $data = ['db.system' => $state->system, 'db.operation' => $operation];
            if ($model !== null) {
                $data['db.model'] = $model;
            }
            if ($repeat >= $this->repeatThreshold) {
                $data['db.repeat_count'] = $repeat;
            }
            $span = $active->startChild(self::OP_QUERY, $model === null ? $operation : $operation . ' ' . $model, $data);
            if (!$span->isRecording()) {
                return; // over the span limit: counted by the core as dropped
            }
            $this->counters['spans']++;
            $state->queries[] = [$span, $key];
        } catch (\Throwable) {
            // never break the query
        }
    }

    /** @internal QueryExecuted listener: finishes the span of that query. */
    public function queryExecuted(object $event): void
    {
        try {
            $connection = $event->connection ?? null;
            if (!\is_object($connection)) {
                return;
            }
            $state = $this->connections[$connection] ?? null;
            if ($state === null || $state->queries === []) {
                return;
            }
            $sql = $event->sql ?? null;
            if (!\is_string($sql)) {
                return;
            }
            $key = self::shape($sql, $connection);
            for ($i = \count($state->queries) - 1; $i >= 0; $i--) {
                if ($state->queries[$i][1] === $key) {
                    break;
                }
            }
            if ($i < 0) {
                return; // a logQuery() call that did not come from run(), not ours
            }
            // Started after this query and still open: they ran inside it and threw.
            for ($j = \count($state->queries) - 1; $j > $i; $j--) {
                $this->fail($state->queries[$j][0]);
            }
            $state->queries[$i][0]->finish();
            array_splice($state->queries, $i);
        } catch (\Throwable) {
            // never break the application
        }
    }

    /** @internal TransactionBeginning listener */
    public function transactionBegan(object $event): void
    {
        try {
            $connection = $event->connection ?? null;
            $class = self::CONNECTION;
            if (!$connection instanceof $class) {
                return;
            }
            $level = $connection->transactionLevel();
            $state = $this->connections[$connection] ?? null;
            if ($state !== null) {
                // Levels at or above the new one ended without an event we saw.
                $this->endTransactions($state, $level - 1, 'cancelled', true);
            }
            $client = $this->integration->client();
            $active = $client?->getActiveSpan();
            if ($client === null || $active === null || !$active->isRecording() || !$client->isEnabled() || $connection->pretending()) {
                return;
            }
            $state ??= $this->state($connection);
            if (\count($state->transactions) >= self::MAX_PENDING) {
                return;
            }
            $span = $active->startChild(self::OP_TRANSACTION, $level > 1 ? 'SAVEPOINT' : 'TRANSACTION', ['db.system' => $state->system]);
            if ($span->isRecording()) {
                $this->counters['transactions']++;
                $state->transactions[] = [$span, $level];
            }
        } catch (\Throwable) {
            // never break the application
        }
    }

    /** @internal TransactionCommitted ("ok") and TransactionRolledBack ("aborted") listener */
    public function transactionEnded(object $event, string $status): void
    {
        try {
            $connection = $event->connection ?? null;
            $class = self::CONNECTION;
            if (!$connection instanceof $class) {
                return;
            }
            $state = $this->connections[$connection] ?? null;
            if ($state === null) {
                return;
            }
            if ($state->queries !== []) {
                $this->settle($connection, $state, 0);
            }
            $this->endTransactions($state, $connection->transactionLevel(), $status, false);
        } catch (\Throwable) {
            // never break the application
        }
    }

    /**
     * Finishes query spans whose query is no longer running (it threw) as
     * "internal_error". Called when an exception reaches Laravel's handler.
     */
    public function settleAll(): void
    {
        try {
            foreach ($this->connections ?? [] as $connection => $state) {
                if ($state->queries !== []) {
                    $this->settle($connection, $state, 0);
                }
            }
        } catch (\Throwable) {
            // never break the application
        }
    }

    /**
     * End of a request or queue job (and its start): open query spans are
     * closed as "internal_error" (a query that never logged threw), open DB
     * transaction spans as "cancelled"; all per-scope state is dropped, so
     * nothing reaches the next request or job.
     */
    public function endScope(): void
    {
        // No database work in this scope. Preserve all three empty maps.
        if (\count($this->connections ?? []) === 0 && \count($this->repeats ?? []) === 0 && \count($this->roots ?? []) === 0) {
            return;
        }

        try {
            $this->writeRepeatTags();
            foreach ($this->connections ?? [] as $state) {
                foreach (array_reverse($state->queries) as [$span]) {
                    $this->fail($span);
                }
                $state->queries = [];
                $this->endTransactions($state, 0, 'cancelled', true);
            }
        } catch (\Throwable) {
            // never break the application
        } finally {
            unset($this->connections);
            unset($this->repeats);
            unset($this->roots);
        }
    }

    /** @return array{spans: int, failed: int, abandoned: int, transactions: int, repeatedShapes: int, shapeOverflow: int, modelLookups: int, connections: int, rootEvictions: int} */
    public function counters(): array
    {
        return $this->counters;
    }

    /** Open query and transaction spans (tests and diagnostics). */
    public function openSpans(): int
    {
        $n = 0;
        foreach ($this->connections ?? [] as $state) {
            $n += \count($state->queries) + \count($state->transactions);
        }

        return $n;
    }

    /** Transactions that currently have repeat counts (tests: bounded memory). */
    public function trackedRoots(): int
    {
        return \count($this->repeats ?? []);
    }

    // ------------------------------------------------------------ internals

    private function state(object $connection): ConnectionState
    {
        $state = $this->connections[$connection] ?? null;
        if ($state === null) {
            $driver = method_exists($connection, 'getDriverName') ? $connection->getDriverName() : null;
            $state = new ConnectionState(\is_string($driver) ? (self::SYSTEMS[$driver] ?? 'other_sql') : 'other_sql');
            $this->connections ??= new \WeakMap();
            $this->connections[$connection] = $state;
        }

        return $state;
    }

    /**
     * Finishes open query spans that no longer have a Connection::run()
     * frame on the call stack. $own: run() frames that belong to a query not
     * opened yet (1 inside beforeExecuting). Open queries are always the
     * outermost-first chain of running run() calls (each start settles first),
     * so the alive ones are the oldest entries.
     */
    private function settle(object $connection, ConnectionState $state, int $own): void
    {
        $state->queries = array_values(array_filter($state->queries, static fn (array $q): bool => !$q[0]->isFinished()));
        if ($state->queries === []) {
            return;
        }
        $alive = -$own;
        foreach (debug_backtrace(\DEBUG_BACKTRACE_PROVIDE_OBJECT | \DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ($frame['function'] === 'run' && ($frame['object'] ?? null) === $connection) {
                $alive++;
            }
        }
        $alive = max(0, $alive);
        for ($j = \count($state->queries) - 1; $j >= $alive; $j--) {
            $this->fail($state->queries[$j][0]);
        }
        array_splice($state->queries, min($alive, \count($state->queries)));
    }

    /** Ends the DB transaction spans of levels above $level (innermost first) with $status. */
    private function endTransactions(ConnectionState $state, int $level, string $status, bool $abandoned): void
    {
        for ($i = \count($state->transactions) - 1; $i >= 0; $i--) {
            [$span, $spanLevel] = $state->transactions[$i];
            if ($spanLevel <= $level) {
                break;
            }
            if (!$span->isFinished()) {
                $span->setStatus($status);
                $span->finish();
                if ($abandoned) {
                    $this->counters['abandoned']++;
                }
            }
            array_pop($state->transactions);
        }
    }

    private function fail(Span $span): void
    {
        if ($span->isFinished()) {
            return;
        }
        $span->setStatus('internal_error');
        $span->finish();
        $this->counters['failed']++;
    }

    /**
     * Counts this query shape in its transaction and returns the count
     * (1 when the shape cannot be tracked). Sets the transaction tags once
     * the threshold is reached.
     */
    private function countShape(Span $active, string $key): int
    {
        $root = $this->rootOf($active);
        $r = $this->repeats[$root] ?? null;
        if ($r === null) {
            $this->repeats ??= new \WeakMap();
            if (\count($this->repeats) >= self::MAX_ROOTS) {
                $this->evictRoot();
            }
            $r = new RepeatCounts();
            $this->repeats[$root] = $r;
        }
        if (!isset($r->counts[$key])) {
            if (\count($r->counts) >= self::MAX_SHAPES) {
                $this->counters['shapeOverflow']++;

                return 1;
            }
            $r->counts[$key] = 0;
        }
        $n = ++$r->counts[$key];
        if ($n < $this->repeatThreshold) {
            return $n;
        }
        if ($n === $this->repeatThreshold) {
            $r->shapes++;
            $this->counters['repeatedShapes']++;
        }
        $r->max = max($r->max, $n);
        $r->dirty = true;
        // The request transaction gets its tags at the end of the request
        // (endScope(), before it is finished): one write instead of one per
        // query. Other transactions can end at any time: written now.
        if ($root instanceof Transaction && $root !== $this->integration->requestTransaction()) {
            self::writeTags($root, $r, $n === $this->repeatThreshold);
        }

        return $n;
    }

    /**
     * The transaction that owns $span: the span itself when it is a
     * transaction, otherwise the root of its parent chain (an app's step
     * span inside its own transaction, or a span inside the request). Falls
     * back to the open request transaction of the same trace, then to the
     * span itself, if the parent chain cannot be read.
     */
    private function rootOf(Span $span): Span
    {
        if ($span instanceof Transaction) {
            return $span;
        }
        $cached = $this->roots[$span] ?? null;
        if ($cached !== null) {
            return $cached;
        }
        $root = self::transactionOf($span);
        if ($root === null) {
            $request = $this->integration->requestTransaction();
            $root = $request !== null && $request->traceId === $span->traceId && !$request->isFinished() ? $request : $span;
        }
        $this->roots ??= new \WeakMap();
        if (\count($this->roots) >= self::MAX_ROOT_CACHE) {
            $this->roots = new \WeakMap();
        }
        $this->roots[$span] = $root;

        return $root;
    }

    /** Follows Span::$parent (protected in the core) up to the transaction; null when not readable. */
    private static function transactionOf(Span $span): ?Transaction
    {
        if (self::$parentProperty === null) {
            self::$parentProperty = property_exists(Span::class, 'parent') ? new \ReflectionProperty(Span::class, 'parent') : false;
        }
        if (self::$parentProperty === false) {
            return null;
        }
        $s = $span;
        for ($i = 0; $i < self::MAX_DEPTH; $i++) {
            if ($s instanceof Transaction) {
                return $s;
            }
            $parent = self::$parentProperty->getValue($s);
            if (!$parent instanceof Span) {
                return null;
            }
            $s = $parent;
        }

        return null;
    }

    /**
     * Makes room for one more transaction: drops the oldest entry that is not
     * the open request transaction (its tags are written first), so the
     * request's counts are never lost.
     */
    private function evictRoot(): void
    {
        $request = $this->integration->requestTransaction();
        foreach ($this->repeats ?? [] as $root => $r) {
            if ($root === $request) {
                continue;
            }
            if ($r->dirty && $root instanceof Transaction && !$root->isFinished()) {
                self::writeTags($root, $r, true);
            }
            unset($this->repeats[$root]);
            $this->counters['rootEvictions']++;

            return;
        }
    }

    private function writeRepeatTags(): void
    {
        foreach ($this->repeats ?? [] as $root => $r) {
            if ($r->dirty && $root instanceof Transaction && !$root->isFinished()) {
                self::writeTags($root, $r, true);
            }
        }
    }

    private static function writeTags(Transaction $root, RepeatCounts $r, bool $shapesChanged): void
    {
        $root->setTag(self::TAG_REPEAT_MAX, (string) $r->max);
        if ($shapesChanged) {
            $root->setTag(self::TAG_REPEAT_SHAPES, (string) $r->shapes);
        }
        $r->dirty = false;
    }

    /**
     * Label of the allow-listed Eloquent model whose builder runs this
     * query, found in the nearest stack frames. The search stops at the
     * first frame outside Illuminate\Database (application code calling
     * DB:: or a raw query), so an outer builder (chunk() callbacks) does not
     * label unrelated queries. Only the class name is read.
     */
    private function model(): ?string
    {
        $this->counters['modelLookups']++;
        foreach (debug_backtrace(\DEBUG_BACKTRACE_PROVIDE_OBJECT | \DEBUG_BACKTRACE_IGNORE_ARGS, self::MODEL_FRAMES) as $frame) {
            $object = $frame['object'] ?? null;
            if ($object instanceof EloquentBuilder) {
                return $this->models[$object->getModel()::class] ?? null;
            }
            if ($object instanceof Model) {
                return $this->models[$object::class] ?? null;
            }
            $class = $frame['class'] ?? '';
            if ($class !== self::class && !str_starts_with($class, 'Illuminate\\Database\\')) {
                return null;
            }
        }

        return null;
    }

    /** In-memory query shape: connection object + hash of the SQL (placeholders, never bindings). */
    private static function shape(string $sql, object $connection): string
    {
        return spl_object_id($connection) . ':' . hash('xxh3', $sql);
    }

    /** First SQL keyword, from a fixed list (never any other part of the SQL). */
    public static function operation(string $sql): string
    {
        if (preg_match('~^(?:\s+|--[^\n]*(?:\n|$)|/\*.*?\*/|\()*([A-Za-z]+)~s', substr($sql, 0, 1000), $m) !== 1) {
            return 'OTHER';
        }
        $word = strtoupper($m[1]);

        return \in_array($word, self::OPERATIONS, true) ? $word : 'OTHER';
    }

    /** db.system for a Laravel driver name. */
    public static function system(string $driver): string
    {
        return self::SYSTEMS[$driver] ?? 'other_sql';
    }
}

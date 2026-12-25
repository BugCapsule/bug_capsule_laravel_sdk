<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Tests\Support\Models\Author;
use BugCapsule\Laravel\Tests\Support\Models\Post;
use BugCapsule\Laravel\Tests\Support\Models\Secret;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Database fixture routes (synthetic data only). Every canary below must
 * never appear in anything the package sends, stores or reports.
 */
final class DatabaseRoutes
{
    public const SQL_CANARY = 'CANARY-SQL-LITERAL-91c4';
    public const BINDING_CANARY = 'CANARY-BINDING-55ab';
    public const ATTR_CANARY = 'CANARY-ATTR-0c2e';
    public const PASSWORD_CANARY = 'CANARY-PASSWORD-77de';
    public const DBPATH_CANARY = 'canary-dbpath-3e7f';
    public const CONNECTION_CANARY = 'bc_canary_conn_x81d';
    public const HOST_CANARY = 'canary-host-5d2a.invalid';
    public const USER_CANARY = 'canary_user_6b1e';
    /** Table names (also never sent). */
    public const TABLES = ['bc_authors', 'bc_posts', 'bc_secrets', 'bc_missing_table'];

    public static function createSchema(?string $connection = null): void
    {
        $schema = Schema::connection($connection);
        foreach (['bc_posts', 'bc_authors', 'bc_secrets'] as $t) {
            $schema->dropIfExists($t);
        }
        $schema->create('bc_authors', static function ($t): void {
            $t->increments('id');
            $t->string('name');
        });
        $schema->create('bc_posts', static function ($t): void {
            $t->increments('id');
            $t->unsignedInteger('author_id');
            $t->string('title');
        });
        $schema->create('bc_secrets', static function ($t): void {
            $t->increments('id');
            $t->string('bc_secret_col');
        });
    }

    public static function seed(int $authors = 6, int $postsEach = 2): void
    {
        for ($a = 1; $a <= $authors; $a++) {
            $author = Author::query()->create(['name' => 'author ' . $a]);
            for ($p = 1; $p <= $postsEach; $p++) {
                Post::query()->create(['author_id' => $author->id, 'title' => 'post ' . $a . '.' . $p]);
            }
        }
    }

    public static function define(Router $router): void
    {
        // Lazy loading in a loop: 1 + N queries of the same shape (N+1).
        $router->get('/db/n-plus-one', static function () {
            $counts = [];
            foreach (Author::query()->orderBy('id')->get() as $author) {
                $counts[] = $author->posts->count();
            }

            return response()->json(['counts' => $counts]);
        });

        // Same data, eager loaded: 2 queries.
        $router->get('/db/eager', static function () {
            $counts = [];
            foreach (Author::query()->with('posts')->orderBy('id')->get() as $author) {
                $counts[] = $author->posts->count();
            }

            return response()->json(['counts' => $counts]);
        });

        // $n identical-shape queries (span cap / N+1 counts).
        $router->get('/db/repeat/{n}', static function (string $n) {
            $found = 0;
            for ($i = 1; $i <= (int) $n; $i++) {
                $found += Author::query()->whereKey(($i % 6) + 1)->first() !== null ? 1 : 0;
            }

            return response()->json(['found' => $found]);
        });

        // $n distinct-shape queries (no N+1).
        $router->get('/db/distinct/{n}', static function (string $n) {
            $sum = 0;
            for ($i = 1; $i <= (int) $n; $i++) {
                $sum += (int) DB::scalar('select ' . $i . ' + count(*) from bc_authors');
            }

            return response()->json(['sum' => $sum]);
        });

        $router->get('/db/write', static function () {
            $author = Author::query()->create(['name' => 'writer']);
            $author->name = 'renamed';
            $author->save();
            $post = Post::query()->create(['author_id' => $author->id, 'title' => 'draft']);
            $post->delete();
            $raw = DB::table('bc_authors')->where('name', 'renamed')->count();

            return response()->json(['id' => $author->id, 'raw' => $raw]);
        });

        // Uncaught QueryException: Laravel reports it and renders a 500.
        $router->get('/db/fail', static function () {
            return response()->json(DB::select("select * from bc_missing_table where note = '" . self::SQL_CANARY . "' and v = ?", [self::BINDING_CANARY]));
        });

        // Caught QueryException, no other query afterwards.
        $router->get('/db/fail-caught', static function () {
            try {
                DB::select('select * from bc_missing_table where v = ?', [self::BINDING_CANARY]);
            } catch (QueryException $e) {
                return response('caught ' . (new \ReflectionClass($e))->getShortName(), 200, ['Content-Type' => 'text/plain']);
            }

            return response('not reached', 200);
        });

        // Caught QueryException, then a good query on the same connection.
        $router->get('/db/fail-then-query', static function () {
            try {
                DB::select('select * from bc_missing_table');
            } catch (QueryException) {
                // ignored on purpose
            }

            return response()->json(['authors' => Author::query()->count()]);
        });

        $router->get('/db/tx-commit', static function () {
            $id = DB::transaction(static fn (): int => (int) Author::query()->create(['name' => 'in tx'])->id);

            return response()->json(['id' => $id]);
        });

        // DB::transaction() with a callback that throws: rollback, exception rethrown (500).
        $router->get('/db/tx-rollback', static function () {
            DB::transaction(static function (): void {
                Author::query()->create(['name' => 'rolled back']);

                throw new FixtureException('rollback ' . self::SQL_CANARY);
            });

            return response('not reached');
        });

        // Outer transaction commits, inner savepoint level rolls back after a failed query.
        $router->get('/db/tx-nested', static function () {
            DB::transaction(static function (): void {
                Author::query()->create(['name' => 'outer']);
                try {
                    DB::transaction(static function (): void {
                        DB::insert('insert into bc_missing_table (v) values (?)', [self::BINDING_CANARY]);
                    });
                } catch (QueryException) {
                    // inner level rolled back by Laravel
                }
            });

            return response()->json(['authors' => Author::query()->count()]);
        });

        // A transaction the app never commits (abandoned at the end of the request).
        $router->get('/db/tx-abandoned', static function () {
            DB::beginTransaction();
            Author::query()->create(['name' => 'never committed']);

            return response('left open', 200, ['Content-Type' => 'text/plain']);
        });

        // Queries inside a span the application opened.
        $router->get('/db/in-span', static function () {
            $n = BugCapsule::startSpan(['op' => 'app.work', 'description' => 'load authors'], static fn (): int => Author::query()->count());

            return response()->json(['n' => $n]);
        });

        // Canaries in SQL literals, bindings and model attributes.
        $router->get('/db/canary', static function () {
            $secret = Secret::query()->create(['bc_secret_col' => self::ATTR_CANARY]);
            $again = Secret::query()->where('bc_secret_col', self::ATTR_CANARY)->first();
            $literal = DB::scalar("select '" . self::SQL_CANARY . "'");
            $bound = DB::scalar('select ?', [self::BINDING_CANARY]);

            return response()->json(['ok' => $again !== null && $secret->exists, 'literal' => $literal === self::SQL_CANARY, 'bound' => $bound === self::BINDING_CANARY]);
        });

        // Queries inside the app's SharedTransaction (kept open across requests).
        $router->get('/db/shared/{n}', static function (string $n) {
            SharedTransaction::run(static function () use ($n): void {
                for ($i = 0; $i < (int) $n; $i++) {
                    Author::query()->whereKey(1)->first();
                }
            });

            return response('shared ' . $n, 200, ['Content-Type' => 'text/plain']);
        });

        // Same, but leaves a DB transaction open and ends with a caught failed query.
        $router->get('/db/shared-leave/{n}', static function (string $n) {
            SharedTransaction::run(static function () use ($n): void {
                DB::beginTransaction();
                for ($i = 0; $i < (int) $n; $i++) {
                    Author::query()->whereKey(1)->first();
                }
                try {
                    DB::select('select * from bc_missing_table');
                } catch (QueryException) {
                    // nothing runs on the connection afterwards in this request
                }
            });

            return response('left open', 200, ['Content-Type' => 'text/plain']);
        });

        // N+1 inside a step span of an app transaction opened in the request.
        $router->get('/db/app-tx-step', static function () {
            Author::query()->count();
            $n = BugCapsule::startTransaction(['name' => 'report build', 'op' => 'task'], static function (): int {
                return BugCapsule::startSpan(['op' => 'step', 'description' => 'loop'], static function (): int {
                    $n = 0;
                    for ($i = 0; $i < 6; $i++) {
                        $n += Author::query()->whereKey(1)->count();
                    }

                    return $n;
                });
            });

            return response()->json(['inner' => $n]);
        });

        // N+1 in nested spans of the request itself.
        $router->get('/db/request-steps', static function () {
            Author::query()->whereKey(1)->first();
            BugCapsule::startSpan(['op' => 'step', 'description' => 'outer'], static function (): void {
                Author::query()->whereKey(1)->first();
                BugCapsule::startSpan(['op' => 'step', 'description' => 'inner'], static function (): void {
                    for ($i = 0; $i < 4; $i++) {
                        Author::query()->whereKey(1)->first();
                    }
                });
            });

            return response('steps', 200, ['Content-Type' => 'text/plain']);
        });

        // More live transactions with counts than MAX_ROOTS while the request has its own counts.
        $router->get('/db/many-roots/{k}', static function (string $k) {
            for ($i = 0; $i < 6; $i++) {
                Author::query()->whereKey(1)->first();
            }
            $tracer = app(\BugCapsule\Laravel\Integration::class)->database();
            $open = [];
            $maxTracked = 0;
            for ($i = 0; $i < (int) $k; $i++) {
                $tx = BugCapsule::startTransaction(['name' => 'side ' . $i, 'op' => 'task']);
                $open[] = $tx;
                BugCapsule::withActiveSpan($tx, static fn () => Author::query()->whereKey(2)->first());
                $maxTracked = max($maxTracked, $tracer?->trackedRoots() ?? 0);
            }
            Author::query()->whereKey(1)->first(); // 7th of the request's shape, after the overflow
            foreach ($open as $tx) {
                $tx->finish();
            }

            return response()->json(['maxTracked' => $maxTracked]);
        });

        // A commit that fails (deferred foreign key): Laravel ends the level without an event.
        $router->get('/db/commit-fails', static function () {
            $c = DB::connection();
            $c->statement('PRAGMA foreign_keys = ON');
            $c->statement('create table if not exists bc_fk_parent (id integer primary key)');
            $c->statement('create table if not exists bc_fk_child (id integer primary key, parent_id integer references bc_fk_parent(id) deferrable initially deferred)');
            $failed = null;
            try {
                DB::transaction(static fn () => DB::insert('insert into bc_fk_child (parent_id) values (?)', [999]));
            } catch (\Throwable $e) {
                $failed = (new \ReflectionClass($e))->getShortName();
                if ($c->getPdo()->inTransaction()) {
                    $c->getPdo()->rollBack();
                }
            }
            $n = DB::transaction(static fn (): int => Author::query()->count());
            $c->statement('PRAGMA foreign_keys = OFF');

            return response()->json(['failed' => $failed, 'n' => $n, 'level' => DB::transactionLevel()]);
        });

        // One slow query (duration check).
        $router->get('/db/slow', static function () {
            return response()->json(['n' => (int) DB::scalar('with recursive c(x) as (select 1 union all select x + 1 from c where x < 400000) select count(*) from c')]);
        });

        // The app opens its own transaction inside the request: its queries belong to it.
        $router->get('/db/nested-tx', static function () {
            Author::query()->count();
            $inner = BugCapsule::startTransaction(['name' => 'report build', 'op' => 'task'], static function (): int {
                $n = 0;
                for ($i = 0; $i < 6; $i++) {
                    $n += Author::query()->whereKey(1)->count();
                }

                return $n;
            });

            return response()->json(['inner' => $inner]);
        });

        // Raw queries inside an Eloquent chunk() callback are not labelled with the chunked model.
        $router->get('/db/chunk', static function () {
            $raw = 0;
            Author::query()->orderBy('id')->chunk(3, static function ($authors) use (&$raw): void {
                $raw += (int) DB::scalar('select count(*) from bc_posts');
            });

            return response()->json(['raw' => $raw]);
        });

        // pretend(): nothing is executed, nothing is recorded.
        $router->get('/db/pretend', static function () {
            $log = DB::pretend(static function (): void {
                Author::query()->count();
            });

            return response()->json(['pretended' => \count($log)]);
        });

        // cursor(): the query runs before rows are yielded.
        $router->get('/db/cursor', static function () {
            $n = 0;
            foreach (Author::query()->cursor() as $a) {
                $n++;
            }

            return response()->json(['n' => $n]);
        });
    }
}

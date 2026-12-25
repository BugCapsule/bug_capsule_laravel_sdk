# Database and Eloquent spans

Checked: **2026-12-25**. Package status: **experimental, local only, not
published.** The config keys and span fields may still change.

`bugcapsule/laravel` can record one span per database query that runs
through Laravel's query builder or Eloquent, inside a sampled transaction.
You see how long each query took, which kind of statement it was, which
allow-listed model ran it, and whether the same query ran many times in one
transaction (an N+1 indicator). It never sends SQL text, bindings, table or
column names, or connection details.

## Contents

* [Tested versions](#tested-versions)
* [Install](#install)
* [Configuration and defaults](#configuration-and-defaults)
* [Minimal example](#minimal-example)
* [What a span contains](#what-a-span-contains)
* [When spans are recorded (lifecycle)](#when-spans-are-recorded-lifecycle)
* [Failed queries and errors](#failed-queries-and-errors)
* [N+1 indicator](#n1-indicator)
* [Privacy: what is and is not collected](#privacy-what-is-and-is-not-collected)
* [Requests, queue workers and long-running processes](#requests-queue-workers-and-long-running-processes)
* [Shutdown](#shutdown)
* [Failure cases](#failure-cases)
* [Performance](#performance)
* [Verify](#verify)
* [Troubleshooting](#troubleshooting)
* [Disable and remove](#disable-and-remove)
* [Upgrade and rollback](#upgrade-and-rollback)
* [Limitations](#limitations)
* [Changelog](#changelog)

## Tested versions

| | Tested (local, experimental) | Not tested |
|---|---|---|
| Laravel | 13.49.0: package tests and a real `laravel/laravel` 13 application. 12.78.0: package tests only | Other 12.x and 13.x releases |
| PHP | 8.4.23 (CLI, `php -S`, PHP-FPM, see below) | 8.3, 8.5, 8.6 |
| Database | SQLite 3.45.2 (`pdo_sqlite`, file and in-memory) | MySQL, MariaDB, PostgreSQL, SQL Server: only the driver-name mapping is checked, no query ran against a real server |
| PHP-FPM (database spans only) | Database spans were tested under PHP-FPM 8.4.23 with OPcache (2 static workers, requests sent by a FastCGI test client, no web server in front) for the request, concurrency and disabled scenarios | Offline receiver, redaction and config-cache checks under FPM (those ran under `php -S` and CLI only). The package as a whole is experimental (local) under PHP-FPM, tested on PHP 8.4.23 FPM without a real web server ([support matrix](support-matrix.md)) |
| Queue | `queue:work`, database driver, one worker, with and without attempt transactions (`queue.tracing`) | Other drivers, `queue:listen`, Horizon |
| Octane | | Database spans were not run under Octane (RoadRunner, FrankenPHP, Swoole); see [octane.md](octane.md) for Octane itself |

Full matrix: [support-matrix.md](support-matrix.md).

## Install

Nothing extra. The integration is part of `bugcapsule/laravel`; install
the package as described in the README ([Install](../README.md#install)).
It adds no Composer requirement: it uses the `illuminate/database` component
that every Laravel application already has.

## Configuration and defaults

Spans are recorded only when **all** of these hold:

1. the package is active (`BUGCAPSULE_ENABLED`, an ingest key and a
   service name; see the README, [Configure](../README.md#configure));
2. `BUGCAPSULE_TRACES_SAMPLE_RATE` is above 0 (the default is 0);
3. `database.enabled` is true (the default).

So **with tracing on, database spans are on by default.** When any of the
three does not hold, the package registers no database listener and no
query callback at all.

| Key (`config/bugcapsule.php`) | Variable | Default | Meaning |
|---|---|---|---|
| `database.enabled` | `BUGCAPSULE_DATABASE_ENABLED` | `true` | `false`, `0`, `off` or `no` turns database spans off. `true`, `1`, `on`, `yes` or an empty value keep them on. **Any other value** turns them **off**, with the warning `database.enabled must be a boolean; using false` |
| `database.models` | none | `[]` | Eloquent models whose name may be recorded. A list of class names (the label is the class basename) and/or `Class::class => 'Label'`. Label: `[A-Za-z][A-Za-z0-9_.-]{0,63}`. At most 200 entries. Empty: no model names, and no stack inspection |
| `database.repeat_threshold` | none | `5` | Integer from 2 to 1000. A query shape that runs this many times in one transaction gets the [N+1 indicator](#n1-indicator) |

`database.models` and `database.repeat_threshold` are set in the published
config file:

```sh
php artisan vendor:publish --tag=bugcapsule-config
```

```php
'database' => [
    'enabled' => env('BUGCAPSULE_DATABASE_ENABLED', true),
    'models' => [
        App\Models\Author::class,              // label "Author"
        App\Models\Post::class => 'BlogPost',  // your own label
    ],
    'repeat_threshold' => 5,
],
```

Invalid values never throw. They fall back and add a line to
`diagnostics()['warnings']`, naming the position only, never the value:

* `database.models must be a list of model class names; no model names are recorded`
* `database.models[<n>] must be a model class name; ignored`
* `database.models[<n>] label must match [A-Za-z][A-Za-z0-9_.-]{0,63}; ignored`
* `database.models has more than 200 entries; the rest are ignored`
* `database.repeat_threshold must be an integer from 2 to 1000; using 5`

The class names are not loaded or checked for existence. A misspelled class
never matches, without a warning.

The variables are read only inside `config/bugcapsule.php`: after
`php artisan config:cache`, run it again for a change to take effect, and
restart PHP-FPM and queue workers.

## Minimal example

A new Laravel 13 application with its default SQLite database, two models,
an N+1 route, the same route with eager loading, a failing query, and an
artisan command. It sends nothing out of your machine: a small local
receiver prints what would be sent.

1. Install the package ([README, Install](../README.md#install)) and
   publish the config:

   ```sh
   php artisan vendor:publish --tag=bugcapsule-config
   ```

   In `config/bugcapsule.php`, set the allow-list:

   ```php
   'models' => [
       App\Models\Author::class,
       App\Models\Post::class,
   ],
   ```

2. Add a migration, `database/migrations/2026_01_01_000000_create_authors_and_posts_tables.php`:

   ```php
   <?php

   use Illuminate\Database\Migrations\Migration;
   use Illuminate\Database\Schema\Blueprint;
   use Illuminate\Support\Facades\Schema;

   return new class extends Migration
   {
       public function up(): void
       {
           Schema::create('authors', function (Blueprint $table) {
               $table->id();
               $table->string('name');
               $table->timestamps();
           });

           Schema::create('posts', function (Blueprint $table) {
               $table->id();
               $table->foreignId('author_id')->constrained();
               $table->string('title');
               $table->timestamps();
           });
       }

       public function down(): void
       {
           Schema::dropIfExists('posts');
           Schema::dropIfExists('authors');
       }
   };
   ```

3. Add two models, `app/Models/Author.php`:

   ```php
   <?php

   namespace App\Models;

   use Illuminate\Database\Eloquent\Model;
   use Illuminate\Database\Eloquent\Relations\HasMany;

   class Author extends Model
   {
       protected $fillable = ['name'];

       public function posts(): HasMany
       {
           return $this->hasMany(Post::class);
       }
   }
   ```

   and `app/Models/Post.php`:

   ```php
   <?php

   namespace App\Models;

   use Illuminate\Database\Eloquent\Model;
   use Illuminate\Database\Eloquent\Relations\BelongsTo;

   class Post extends Model
   {
       protected $fillable = ['author_id', 'title'];

       public function author(): BelongsTo
       {
           return $this->belongsTo(Author::class);
       }
   }
   ```

4. Replace `routes/web.php` of the new application with:

   ```php
   <?php

   use App\Models\Post;
   use Illuminate\Support\Facades\DB;
   use Illuminate\Support\Facades\Route;

   Route::get('/', function () {
       return view('welcome');
   });

   // N+1 on purpose: one query for the posts, then one query per post for its author.
   Route::get('/demo/posts', function () {
       return Post::all()->map(fn (Post $post) => $post->author->name)->count();
   });

   // The same data with eager loading: two queries.
   Route::get('/demo/posts-eager', function () {
       return Post::with('author')->get()->map(fn (Post $post) => $post->author->name)->count();
   });

   // A query that fails: the table does not exist.
   Route::get('/demo/db-error', function () {
       return DB::table('demo_missing_table')->count();
   });
   ```

5. Replace `routes/console.php` with (the package's artisan command
   transaction is not the active span, so this command opens its own):

   ```php
   <?php

   use App\Models\Author;
   use App\Models\Post;
   use BugCapsule\BugCapsule;
   use Illuminate\Foundation\Inspiring;
   use Illuminate\Support\Facades\Artisan;
   use Illuminate\Support\Facades\DB;

   Artisan::command('inspire', function () {
       $this->comment(Inspiring::quote());
   })->purpose('Display an inspiring quote');

   Artisan::command('demo:seed', function () {
       // The package's command transaction is not the active span. Open one,
       // so the queries inside it are recorded.
       BugCapsule::startTransaction(['name' => 'demo:seed', 'op' => 'cli'], function () {
           DB::transaction(function () {
               foreach (range(1, 6) as $i) {
                   $author = Author::create(['name' => "Author $i"]);
                   Post::create(['author_id' => $author->id, 'title' => "Post $i"]);
               }
           });
       });

       $this->info('posts: '.Post::count());
   })->purpose('Insert six synthetic posts');
   ```

6. Save this receiver as `db-receiver.php` **outside** your project (for
   example in a temporary folder). It prints the database spans of each
   transaction and the class of each error event, and stores nothing:

   ```php
   <?php

   // Local stand-in for the BugCapsule ingest endpoint. Prints the database
   // spans of each transaction it receives, and the class of each error event.
   // Loopback only. It stores nothing.

   $raw = (string) file_get_contents('php://input');
   $json = ($_SERVER['HTTP_CONTENT_ENCODING'] ?? '') === 'gzip' ? gzdecode($raw) : $raw;
   $envelope = is_string($json) ? json_decode($json, true) : null;
   $items = is_array($envelope) && is_array($envelope['items'] ?? null) ? $envelope['items'] : [];
   $time = static fn (string $t): float => (float) (new DateTimeImmutable($t))->format('U.u');
   $lines = [];

   foreach ($items as $item) {
       $p = $item['payload'] ?? [];
       if (($item['type'] ?? '') === 'event') {
           $values = $p['exception']['values'] ?? [];
           $lines[] = 'event: '.(end($values)['type'] ?? '?');
           continue;
       }
       $tags = array_filter($p['tags'] ?? [], fn ($k) => str_starts_with($k, 'db.'), ARRAY_FILTER_USE_KEY);
       $dropped = $p['contexts']['bugcapsule']['truncated']['spans'] ?? 0;
       $lines[] = sprintf('transaction: %s [%s] spans=%d dropped=%d %s', $p['name'] ?? '?', $p['status'] ?? '?',
           count($p['spans'] ?? []), $dropped, $tags ? json_encode($tags) : '');
       foreach ($p['spans'] ?? [] as $s) {
           if (str_starts_with($s['op'] ?? '', 'db.')) {
               $ms = ($time($s['timestamp']) - $time($s['startTimestamp'])) * 1000;
               $lines[] = sprintf('  %-18s %-16s %-14s %6.2f ms %s', $s['op'], $s['description'] ?? '', $s['status'] ?? '', $ms, json_encode($s['data'] ?? []));
           }
       }
   }

   file_put_contents('php://stderr', implode("\n", $lines)."\n");
   header('Content-Type: application/json');
   echo json_encode(['accepted' => count($items), 'rejected' => []]);
   ```

   Start it in its own terminal, from the folder that holds it:

   ```sh
   php -S 127.0.0.1:8787 db-receiver.php
   ```

7. Add synthetic settings to your local `.env` (made-up key, loopback
   receiver, every transaction sampled):

   ```sh
   BUGCAPSULE_INGEST_KEY=bc_test_synthetic_0001
   BUGCAPSULE_SERVICE=blog
   BUGCAPSULE_URL=http://127.0.0.1:8787
   BUGCAPSULE_TRACES_SAMPLE_RATE=1
   ```

8. Create the tables, insert the data, start the application and call the
   routes:

   ```sh
   php artisan config:clear
   php artisan migrate
   php artisan demo:seed
   php artisan serve --port=8000
   ```

   ```sh
   for r in /demo/posts /demo/posts-eager /demo/db-error; do
     curl -s -o /dev/null -w "$r %{http_code}\n" "http://127.0.0.1:8000$r"
   done
   ```

Expected: `posts: 6` from `demo:seed`; `200`, `200` and `500` from curl
(the 500 is Laravel's normal error page). The receiver prints (durations
differ; the server's own access lines are left out):

```text
transaction: config:clear [ok] spans=0 dropped=0
transaction: migrate [ok] spans=0 dropped=0
transaction: demo:seed [ok] spans=13 dropped=0 {"db.repeated_query_max":"6","db.repeated_query_shapes":"2"}
  db.sql.transaction TRANSACTION      ok               9.05 ms {"db.system":"sqlite"}
  db.sql.query       INSERT Author    ok               0.45 ms {"db.system":"sqlite","db.operation":"INSERT","db.model":"Author"}
  db.sql.query       INSERT Post      ok               0.08 ms {"db.system":"sqlite","db.operation":"INSERT","db.model":"Post"}
  ... (3 more INSERT Author / INSERT Post pairs)
  db.sql.query       INSERT Author    ok               0.05 ms {"db.system":"sqlite","db.operation":"INSERT","db.model":"Author","db.repeat_count":5}
  db.sql.query       INSERT Post      ok               0.05 ms {"db.system":"sqlite","db.operation":"INSERT","db.model":"Post","db.repeat_count":5}
  db.sql.query       INSERT Author    ok               0.04 ms {"db.system":"sqlite","db.operation":"INSERT","db.model":"Author","db.repeat_count":6}
  db.sql.query       INSERT Post      ok               0.05 ms {"db.system":"sqlite","db.operation":"INSERT","db.model":"Post","db.repeat_count":6}
transaction: demo:seed [ok] spans=0 dropped=0
transaction: GET /demo/posts [ok] spans=10 dropped=0 {"db.repeated_query_max":"6","db.repeated_query_shapes":"1"}
  db.sql.query       SELECT           ok               0.76 ms {"db.system":"sqlite","db.operation":"SELECT"}
  db.sql.query       SELECT Post      ok               0.13 ms {"db.system":"sqlite","db.operation":"SELECT","db.model":"Post"}
  db.sql.query       SELECT Author    ok               0.09 ms {"db.system":"sqlite","db.operation":"SELECT","db.model":"Author"}
  ... (3 more SELECT Author)
  db.sql.query       SELECT Author    ok               0.06 ms {"db.system":"sqlite","db.operation":"SELECT","db.model":"Author","db.repeat_count":5}
  db.sql.query       SELECT Author    ok               0.06 ms {"db.system":"sqlite","db.operation":"SELECT","db.model":"Author","db.repeat_count":6}
  db.sql.query       SELECT           ok               0.09 ms {"db.system":"sqlite","db.operation":"SELECT"}
  db.sql.query       INSERT           ok               0.49 ms {"db.system":"sqlite","db.operation":"INSERT"}
transaction: GET /demo/posts-eager [ok] spans=5 dropped=0
  db.sql.query       SELECT           ok               0.62 ms {"db.system":"sqlite","db.operation":"SELECT"}
  db.sql.query       SELECT Post      ok               0.11 ms {"db.system":"sqlite","db.operation":"SELECT","db.model":"Post"}
  db.sql.query       SELECT Author    ok               0.11 ms {"db.system":"sqlite","db.operation":"SELECT","db.model":"Author"}
  db.sql.query       SELECT           ok               0.09 ms {"db.system":"sqlite","db.operation":"SELECT"}
  db.sql.query       INSERT           ok               0.51 ms {"db.system":"sqlite","db.operation":"INSERT"}
event: Illuminate\Database\QueryException
transaction: GET /demo/db-error [internal_error] spans=4 dropped=0
  db.sql.query       SELECT           ok               0.61 ms {"db.system":"sqlite","db.operation":"SELECT"}
  db.sql.query       SELECT           internal_error   1.30 ms {"db.system":"sqlite","db.operation":"SELECT"}
  db.sql.query       SELECT           ok               0.12 ms {"db.system":"sqlite","db.operation":"SELECT"}
  db.sql.query       INSERT           ok               0.53 ms {"db.system":"sqlite","db.operation":"INSERT"}
```

What this shows:

* `config:clear` and `migrate` each send their artisan command transaction
  ([artisan.md](artisan.md)), without spans: the command transaction is
  not the active span, so their queries are not recorded.
* `demo:seed` sends two transactions, in separate traces: the one it
  opens itself, which holds the spans, and the package's command
  transaction (`spans=0`); see
  [Your own transaction in a job or command](#your-own-transaction-in-a-job-or-command).
  Its own transaction gives one `db.sql.transaction` span for `DB::transaction()`
  and one span per `INSERT`. The repeated inserts reach the threshold too:
  the indicator counts any repeated query, not only `SELECT`.
* `/demo/posts` is the N+1: six `SELECT Author` spans, the 5th and 6th
  carry `db.repeat_count`, and the transaction has
  `db.repeated_query_max` 6. `/demo/posts-eager` has one `SELECT Author`
  and no indicator.
* The spans without a model name are the application's session queries
  (the skeleton's `SESSION_DRIVER=database`): they are raw query-builder
  queries, not Eloquent.
* `/demo/db-error`: the failed query is `internal_error`, the request
  transaction is `internal_error`, and the `QueryException` is sent
  **once**, as a normal error event.

Remove the demo routes, the command, the models and the four `.env` lines
afterwards (and roll back the migration with `php artisan migrate:rollback`
if you keep the application).

## What a span contains

Query spans (`op` `db.sql.query`), one per query that runs through
`Illuminate\Database\Connection` (query builder, Eloquent, `DB::select()`,
`DB::statement()`, cursors):

| Field | Value |
|---|---|
| `description` | `<OPERATION>` or `<OPERATION> <ModelLabel>`, for example `SELECT`, `SELECT Post`, `INSERT Author` |
| `status` | `ok`; `internal_error` when the query threw; `cancelled` in one case, see [Failed queries](#failed-queries-and-errors) |
| `data.db.system` | From the connection's driver: `sqlite`, `mysql`, `mariadb`, `postgresql` (driver `pgsql`), `mssql` (driver `sqlsrv`), anything else `other_sql` |
| `data.db.operation` | The first SQL keyword, if it is one of `SELECT INSERT UPDATE DELETE REPLACE WITH MERGE UPSERT CREATE ALTER DROP TRUNCATE PRAGMA SHOW EXPLAIN CALL EXEC SET BEGIN COMMIT ROLLBACK SAVEPOINT RELEASE`; anything else `OTHER` |
| `data.db.model` | Only for a model in `database.models`: its label |
| `data.db.repeat_count` | Only at or above `repeat_threshold`: how many times this query shape has run in the transaction, this one included |
| start, end | The span starts just before the statement runs and ends when Laravel's `QueryExecuted` event fires. The first query on a connection includes opening the connection |

Database transaction spans (`op` `db.sql.transaction`), one per
`beginTransaction()` level (including `DB::transaction()`):

| Field | Value |
|---|---|
| `description` | `TRANSACTION` (outer level) or `SAVEPOINT` (nested level) |
| `status` | `ok` on commit, `aborted` on rollback, `cancelled` when still open at the end of the request or job |
| `data.db.system` | As above |

Query spans are **siblings** of the transaction span (same parent), not its
children. Transaction tags of the N+1 indicator: `db.repeated_query_max`
and `db.repeated_query_shapes` (see below).

## When spans are recorded (lifecycle)

A query is recorded only when a **recording span is active** at that moment.
Each span becomes a child of that active span:

| Where the query runs | Active span | Spans |
|---|---|---|
| HTTP request, sampled | the request transaction (`http.server`) | yes |
| HTTP request, not sampled | (not recording) | none, and no counting or stack inspection |
| Inside `BugCapsule::startTransaction()`, `startJob()` or `startSpan()` in your code | your transaction or span | yes (for the [N+1 indicator](#n1-indicator), queries in a span count for the transaction that span belongs to) |
| Artisan command, scheduled task, `migrate`, `tinker` | none (the package's command transaction, see [artisan.md](artisan.md), is not the active span) | none, unless your code opens a transaction |
| `queue:work` job attempt, `queue.tracing` on (default), sampled | the attempt transaction (`queue.process`, see [queue.md](queue.md)) | yes, including the database queue driver's own queries inside the attempt (deleting or releasing the job row), see [Queue workers](#queue-workers) |
| `queue:work` job, `queue.tracing` off | none (each job has its own scope but no transaction) | none, unless the job opens a transaction |
| `DB::pretend()` | | none (dry run) |

* Boot: the listeners are added once per application, however often the
  provider is registered or booted. Connections that exist at boot are
  hooked then; connections opened later are hooked when Laravel opens them.
  Each connection object is hooked once.
* A transaction holds at most **100 spans** (the core's limit, shared with
  any other spans). Further spans are dropped and counted in the
  transaction's `contexts.bugcapsule.truncated.spans`; the N+1 counting goes
  on.
* Spans are sent with their transaction, at the times described in
  [lifecycle.md, When events are sent](lifecycle.md#when-events-are-sent).
  The integration sends nothing by itself.

## Failed queries and errors

The integration **never captures exceptions**. A `QueryException` is
reported by Laravel's exception handler like any other exception, once
(see the README, [What it captures](../README.md#what-it-captures)). The
integration only closes the failed query's span:

* **Uncaught in a request:** the span ends as `internal_error` when the
  exception reaches Laravel's handler, and the request transaction is
  `internal_error`.
* **Caught by your code:** the span ends as `internal_error` at the next
  query on that connection, or at the end of the request or job.
* **In a transaction your code owns** (`startTransaction()` or `startJob()`
  in a job or command) **and the failed query is the last database
  activity before that transaction ends:** the exception leaves your
  transaction first, the core closes the open span, and the span's status
  is **`cancelled`**, not `internal_error`. The error event is still sent
  once. Request transactions always give `internal_error`.
* Laravel has no "query failed" event, so the end of a failed span is the
  first moment the package can see that the query is no longer running.
  Its duration is an **upper bound** (for example 1.30 ms above, while the
  successful queries took about 0.1 ms).
* `DB::transaction()` that throws: the transaction span is `aborted`, the
  exception reaches your code unchanged.
* A transaction left open (`DB::beginTransaction()` without commit or
  rollback) is `cancelled` at the end of the request or job and does not
  carry over to the next one.

Query results, exceptions, HTTP responses and exit codes are the same as
without the package (compared in the package tests and in the real
application). Errors inside the integration are swallowed; it never throws
into a query.

## N+1 indicator

* A **query shape** is the SQL text with placeholders, plus the connection.
  Bindings are not part of it, so `Author::find(1)` and `Author::find(2)` have
  the same shape. The shape is a hash kept **in memory only**; it is never
  sent.
* Counted per transaction: a request, or a transaction your code opened,
  including queries inside spans you start in it (`startSpan()`), at any
  depth. A transaction your code opens inside a request counts its own
  queries, not the request's. Counts are dropped at the end of every
  request and job.
* When a shape reaches `repeat_threshold` (default 5) runs, each further
  span of that shape gets `db.repeat_count` (its run number), and the
  transaction gets:

  | Tag | Value |
  |---|---|
  | `db.repeated_query_max` | the highest repeat count of any shape, as a string |
  | `db.repeated_query_shapes` | how many distinct shapes reached the threshold, as a string |

  Request transactions get the tags once, at the end of the request. Other
  transactions get them as soon as the threshold is reached.
* Bounded: at most 500 shapes per transaction (further new shapes are not
  counted, `counters.shapeOverflow` in the diagnostics) and 16 transactions
  with counts at a time. Beyond that, the oldest transaction that is not
  the current request is dropped from counting: its tags are written first,
  later queries in it start again at 1, and `counters.rootEvictions` goes
  up. The request's counts are never dropped.
* The indicator is a hint, not a verdict: an intentional loop of inserts
  (like `demo:seed` above) is counted as well.

## Privacy: what is and is not collected

Sent, per query span: `op`, the operation keyword from the fixed list
above, the driver family, the allow-listed model label (only if you list
models), the repeat count, the status and the start and end times. Per
transaction: the two repeat tags.

**Never sent, stored or printed** by the integration:

* SQL text, also not partially (the description is built only from the
  fixed keyword list and your labels);
* bindings and literal values in SQL;
* table and column names;
* connection names, DSNs, hosts, ports, database names or SQLite file paths,
  user names, passwords;
* model attributes, keys or primary key values;
* the query shape hash.

The package tests and the real-application run put synthetic secrets into
SQL literals, bindings, model attributes, the database file name and fake
database credentials, and found **none** of them on the wire, in the
diagnostics or in files written by the package.

Model names are found by looking at the nearest stack frames (at most 40)
for the Eloquent builder or model that runs the query. Only the class name
is read, and only when `database.models` is not empty.

What you add yourself (tags, context, `before_send_transaction`) is your
responsibility, as for the rest of the package.

## Requests, queue workers and long-running processes

### Requests

Each request has its own spans and counts. The state is reset at the start
and end of every request, so nothing leaks between requests in the same
PHP-FPM worker. Tested: concurrent requests under `php -S` with 4 workers
and under PHP-FPM with 2 reused workers, each transaction with only its
own spans and indicator.

### Queue workers

With `queue.tracing` on (the default), each delivery attempt is a
`queue.process` transaction ([queue.md](queue.md)), so a sampled attempt
records the job's queries as its children. The database queue driver's own
queries that run inside the attempt (for example the `SELECT` and `DELETE`
in a `TRANSACTION` that remove the finished job row) are recorded too, by
statement keyword only. Each attempt is a database scope: open spans are
closed before the attempt transaction ends, and counts start fresh for the
next attempt.

With `queue.tracing` off, a job has its own scope but no transaction, so its
queries are **not recorded** unless the job opens a transaction. A job can
also open its own transaction in either mode; its queries then belong to
that transaction, not to the attempt. With `queue.tracing` on this sends
**two transactions, in separate traces** (see
[Your own transaction in a job or command](#your-own-transaction-in-a-job-or-command)):

```php
<?php

namespace App\Jobs;

use App\Models\Post;
use BugCapsule\BugCapsule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ListPostAuthors implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        // Its own transaction: the queries belong to it, not to the attempt.
        BugCapsule::startJob('list-post-authors', function () {
            Post::with('author')->get();
        });
    }
}
```

With the example's models, dispatch the job and run a worker:

```sh
php artisan tinker --execute='App\Jobs\ListPostAuthors::dispatch();'
php artisan queue:work --stop-when-empty
```

The `db-receiver.php` from the example then prints:

```text
transaction: list-post-authors [ok] spans=2 dropped=0
  db.sql.query       SELECT Post      ok               0.07 ms {"db.system":"sqlite","db.operation":"SELECT","db.model":"Post"}
  db.sql.query       SELECT Author    ok               0.08 ms {"db.system":"sqlite","db.operation":"SELECT","db.model":"Author"}
transaction: App\Jobs\ListPostAuthors [ok] spans=3 dropped=0
  db.sql.transaction TRANSACTION      ok               0.47 ms {"db.system":"sqlite"}
  db.sql.query       SELECT           ok               0.05 ms {"db.system":"sqlite","db.operation":"SELECT"}
  db.sql.query       DELETE           ok               0.12 ms {"db.system":"sqlite","db.operation":"DELETE"}
```

The second transaction is the package's attempt transaction (with
`queue.tracing` on), in its own trace; without the job's own
`startJob()`, the two `SELECT` spans would be in the attempt instead.

The worker's own queries (fetching and deleting jobs) run outside your
transaction; with `queue.tracing` on, those inside the attempt are
recorded in the attempt transaction. Open database spans, transaction spans
and counts are reset at the start and end of each job. A worker that ran
1000 jobs in the package tests kept a flat memory use and no open spans.

### Your own transaction in a job or command

If a queued job or an artisan command opens its own transaction
(`BugCapsule::startJob()` or `BugCapsule::startTransaction()`), two
transactions are sent for each run, **in separate traces**:

* your transaction, to which the queries attach;
* the package's transaction: the `queue.process` attempt (with
  `queue.tracing` on), which then holds only the queue driver's own
  queries, or the `cli` command transaction, which holds no spans.

An error that escapes your transaction (reported by Laravel's worker or
console kernel) is linked to the package's transaction; errors you
`report()` or capture while your transaction is open are linked to yours.
To get one transaction:

* jobs: remove your own transaction, because the attempt transaction
  records the job's queries; or set `BUGCAPSULE_QUEUE_TRACING=false` and
  keep yours;
* commands: add the command to `console.exclude` and keep yours, or
  remove yours (the command transaction then has no query spans).

With `queue.tracing` off or the command excluded, an error that escapes
your transaction is sent without a trace (and, for jobs, without the
attempt tags).

Linking the two transactions is planned for a later version.

### Long-running processes

All state is bounded (at most 32 open query spans per connection, 500
shapes per transaction, 16 transactions with counts; beyond that the oldest
one that is not the current request is dropped, its tags written first,
`counters.rootEvictions`) and dropped at every request and job boundary.
The request's counts are never dropped. Under Octane, each request goes through the same request middleware, so
the request boundary reset above applies; database spans were not tested
under Octane (see [octane.md](octane.md)).

## Shutdown

* At the end of a request or job, query spans still open are closed as
  `internal_error` and open database transactions as `cancelled`, before the
  transaction is sent.
* A request killed by a fatal timeout gets no repeat tags; the core closes
  its open spans.
* After `BugCapsule\BugCapsule::close()` the listeners stay registered, because Laravel cannot remove a
  query callback, but they do nothing: `diagnostics()['database']` shows
  `registered: true`, `active: false`, `reason: package inactive`.

## Failure cases

| Case | What happens |
|---|---|
| BugCapsule unreachable or slow | Queries and responses are unchanged; the send costs at most one `close_timeout`, as for the rest of the package |
| Invalid `database.*` value | Fallback and a warning (see [Configuration](#configuration-and-defaults)); an invalid switch turns the integration off |
| Package inactive (disabled, no key, invalid URL) | No listeners |
| `traces_sample_rate` 0 | No listeners |
| A connection without an event dispatcher | Not recorded (no end event would ever arrive) |
| More than 100 spans in a transaction | The rest dropped, counted in `truncated.spans` |
| More than 32 nested open queries on one connection | Further ones not recorded |
| A commit fails and Laravel ends the transaction level without an event (for example a deferred foreign-key check) | The transaction span is closed as `cancelled` at the next `beginTransaction()` on that connection, or at the end of the request or job |
| More than 16 transactions with N+1 counts at once | The oldest one that is not the current request stops being counted (tags written first, `counters.rootEvictions`) |
| An error inside the integration | Swallowed; the query and the application go on |

## Performance

Informal measurement, **not a benchmark**: one run of 2970 queries per mode
against in-memory SQLite, PHP 8.4.23 CLI, on a heavily loaded development
machine (load average about 25), three rounds. Microseconds per query, the
whole query included:

| Mode | µs per query |
|---|---|
| no package | 38.7 to 44.5 |
| database spans off (`database.enabled=false`) | 39.9 to 41.5 |
| on, request not sampled | 42.7 to 48.9 |
| on, sampled | 160 to 188 |
| on, sampled, with a model allow-list | 179 to 249 |
| the same spans created by hand (core cost only) | 131 to 198 |

So, roughly: off or not sampled is within the noise of the measurement;
a sampled query costs about 90 to 95 µs for the core's span itself plus
about 25 to 45 µs for the integration (counting included), and the model
allow-list adds about 10 to 60 µs. On a real database server the query
itself usually takes much longer than this overhead. To limit the cost,
lower `BUGCAPSULE_TRACES_SAMPLE_RATE`, keep `database.models` short or
empty, or turn database spans off.

## Verify

1. Status from the command line:

   ```sh
   php artisan tinker --execute='dump(app(BugCapsule\Laravel\Integration::class)->diagnostics()["database"]);'
   ```

   Expected with the example: `"enabled" => true`, `"registered" => true`,
   `"active" => true`, `"reason" => null`, `"models" => 2`,
   `"repeatThreshold" => 5`. `counters` counts this process only (the
   tinker process), so `spans` is 0 here.

2. One span from the command line, without a web server:

   ```sh
   php artisan tinker --execute='BugCapsule\BugCapsule::startTransaction(["name" => "db-check", "op" => "cli"], fn () => App\Models\Post::count()); dump(app(BugCapsule\Laravel\Integration::class)->diagnostics()["database"]["counters"]["spans"]);'
   ```

   Expected: `1`, and the receiver prints a `db-check` transaction with one
   `SELECT Post` span.

3. Call a route that runs queries and check the receiver, as in the
   [example](#minimal-example).

`diagnostics()['database']` keys: `enabled` (config), `registered`
(listeners exist), `active`, `reason` (null when active, otherwise
`package inactive`, `database.enabled is false`,
`traces_sample_rate is 0` or `illuminate/database not available`),
`models` (number of allow-listed models), `repeatThreshold`, `openSpans`,
and `counters` (empty when not registered): `spans`, `failed`,
`abandoned`, `transactions`, `repeatedShapes`, `shapeOverflow`,
`modelLookups`, `connections`, `rootEvictions`. It never contains SQL or
connection details.

## Troubleshooting

**No database spans.**

1. `php artisan config:clear`, then check again: a cached config ignores
   your current environment.
2. Look at `diagnostics()['database']['reason']` ([Verify](#verify)):
   * `traces_sample_rate is 0`: set `BUGCAPSULE_TRACES_SAMPLE_RATE` above 0.
     Only sampled transactions have spans; at 0.1, nine requests in ten
     have none.
   * `database.enabled is false`: `BUGCAPSULE_DATABASE_ENABLED` is off or
     has an unrecognised value (then `warnings` says
     `database.enabled must be a boolean; using false`).
   * `package inactive`: the package itself is off or misconfigured; see
     the README, [Troubleshooting](../README.md#troubleshooting).
3. The query ran outside a transaction: artisan commands, `migrate`,
   `tinker`, scheduled tasks, and queue jobs with `queue.tracing` off, have
   none unless your code opens one ([Lifecycle](#when-spans-are-recorded-lifecycle)).
4. No transactions at all: see the README ("No transaction, or the error
   has no trace").
5. The query does not go through Laravel's `Connection` (for example
   direct use of the PDO object from `getPdo()`): not recorded.
6. Some spans are missing in a large transaction: more than 100 spans; see
   `contexts.bugcapsule.truncated.spans`.
7. Restart PHP-FPM and queue workers after a config change.

**Spans have no model name.**

* `database.models` is empty (the default), or the model is not in it.
  Matching is by **exact** class: a subclass of a listed model is not
  matched, and a misspelled class name never matches.
* The query is not run by an Eloquent builder or model: `DB::table()`,
  `DB::select()`, raw queries, the session and cache stores, or a query in a
  `chunk()` callback that uses `DB::`.
* Your code wraps queries so that the Eloquent frames are not among the
  nearest frames of the call stack; then no label is given rather than a
  wrong one.
* A label that does not match `[A-Za-z][A-Za-z0-9_.-]{0,63}` is ignored,
  with a warning.

**The N+1 tag is not showing.**

* The shape ran fewer than `repeat_threshold` times (default 5) in that
  transaction. Counts are per request or transaction, never across requests.
  A transaction your code opens inside a request gets its own tags; the
  request does not get them for those queries.
* More than 16 transactions with counts were open at once (for example a
  long command that opens many transactions without finishing them):
  `counters.rootEvictions` is above 0 and the oldest ones restarted at 1.
* The SQL text differs on each run, for example values written into the SQL
  (`DB::select("... where id = $id")`) instead of bindings: each is a new
  shape. Use bindings.
* The request was not sampled.
* Request transactions get the tags at the end of the request; a request
  killed by a fatal timeout gets none.
* With eager loading (`with()`) there is nothing to report.

**The same database error appears twice.** The integration never sends
error events, so it cannot cause duplicates. A failed query gives one event
from Laravel's handler. Two events mean two exception objects, for example
your code catches the `QueryException`, calls `report()` or
`BugCapsule::captureException()`, and throws a new exception; or the same
error in two requests. See the README, "The same error appears twice".

**A failed query shows `cancelled`, not `internal_error`.** It was the last
database activity in a transaction your code opened, and the exception left
that transaction first ([Failed queries](#failed-queries-and-errors)). The
error event is still sent once.

**Failed query spans look too long.** Their end is an upper bound (see
[Failed queries](#failed-queries-and-errors)).

## Disable and remove

* **Turn database spans off**, keep the rest of the package:

  ```sh
  BUGCAPSULE_DATABASE_ENABLED=false
  ```

  Then run `php artisan config:cache` again if you cache the config, and
  restart PHP-FPM and queue workers. No database listener is registered;
  `diagnostics()['database']['reason']` is `database.enabled is false`.
  Request transactions are still sent, without database spans (with the
  example: `transaction: GET /demo/posts [ok] spans=0 dropped=0`), and
  Laravel has the same number of query listeners as without the package.
* Setting `BUGCAPSULE_TRACES_SAMPLE_RATE=0` also removes the listeners
  (and all transactions).
* **Remove the package**: first remove your own `BugCapsule\...` calls
  (for example `startTransaction()` or `startJob()` added for database
  spans; once the package is gone, they fail with "class not found"), then
  follow the README, [Uninstall](../README.md#uninstall).

## Upgrade and rollback

* **Upgrading from a version without database spans:** if your
  `traces_sample_rate` is above 0, database spans start **automatically**
  after the upgrade (`database.enabled` defaults to true). Transactions get
  larger and share the 100-span limit with your other spans. To upgrade
  first and turn them on later, set `BUGCAPSULE_DATABASE_ENABLED=false`
  before deploying.
* A config file published from an older version has no `database` block;
  the defaults then apply (on, no model names, threshold 5). Copy the block
  from the package's `config/bugcapsule.php` to change them.
* Nothing else changes: no new Composer requirement, no database migration,
  no change to existing config keys, variables or events.
* **Your own transactions in jobs and commands** (the way to get database
  spans there before this version) now come in addition to the package's
  attempt and command transactions. See
  [Your own transaction in a job or command](#your-own-transaction-in-a-job-or-command).
* **Rollback without a deploy:** `BUGCAPSULE_DATABASE_ENABLED=false`, then
  `php artisan config:cache` if you cache the config, and restart PHP-FPM
  and workers. **To the previous version:** see the README,
  [Rollback](../README.md#rollback).

## Limitations

* Only SQLite was run. MySQL, MariaDB, PostgreSQL and SQL Server are mapped
  by driver name but not tested; savepoints and reconnect-and-retry
  behaviour on those drivers are untested.
* Artisan commands: the package's command transaction is not the active
  span, so open a transaction yourself to get spans there. Queue jobs get
  one per attempt with `queue.tracing` on.
* Your own transaction inside a job or command is sent next to the
  package's one, in a separate trace; an error that escapes your
  transaction links to the package's one. See
  [Your own transaction in a job or command](#your-own-transaction-in-a-job-or-command).
* The end time of a failed query is an upper bound.
* Model names only within the nearest 40 frames and for exact classes.
* Laravel 12 is covered by the package tests only; PHP-FPM only as listed in
  [Tested versions](#tested-versions); Octane, Horizon and `queue:listen`
  are not tested.

## Changelog

See [CHANGELOG.md](../CHANGELOG.md).

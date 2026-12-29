# Changelog

All notable changes to `bugcapsule/laravel` are listed here. The project
uses [Semantic Versioning](https://semver.org); versions before 1.0 may
change the API and the config keys.

## 0.1.0

Initial signed Composer artifact. Includes opt-in FPM request timings and an explicit fallback to full tracing when the application activates the SDK.
Requires `bugcapsule/sdk` 0.1.0-dev, PHP `^8.3` and Laravel 12 or 13.

### Added

* Auto-discovered `BugCapsule\Laravel\BugCapsuleServiceProvider`; config
  file `config/bugcapsule.php` (publish tag `bugcapsule-config`) that reads
  `BUGCAPSULE_*` variables only there, so `php artisan config:cache` works.
* Exception reporting through one `reportable()` callback on Laravel's
  exception handler: `dontReport`, `map()`, throttling, stop callbacks and
  an exception's own `report()` are honoured; a manual capture plus the
  automatic report of the same exception counts once.
* One `http.server` transaction per request (global middleware, outermost),
  named from the route template; `GET <unmatched>` for a 404 without a
  route. Request body, query, cookies, headers and client IP are never
  read; SQL text is never sent (database spans carry only the statement
  keyword).
* Incoming `traceparent` continued only on trusted path patterns
  (`BUGCAPSULE_TRUSTED_TRACE_ROUTES`).
* Base queue behaviour for `queue:work`: one isolated scope per job and a
  bounded send after each job (`queue.enabled`).
* `mechanism.data.source` on events: `http`, `queue` (also Horizon
  workers), `console`, and under Octane `task` / `tick`.
* `Integration::diagnostics()` with the effective state; never the key or
  the URL.
* A client created by the application with `BugCapsule::init()` is reused,
  never closed.
* Laravel Horizon (optional, tested with laravel/horizon 5.52.0 on
  Laravel 13 and 12): `horizon:work` workers get the queue support of
  `queue:work` (per-job scope, attempt transactions, bounded send), and
  their attempt transactions and events carry the tag `queue.runner` =
  `horizon`. The `bugcapsule` payload key is kept by Horizon's Redis
  queue (`push()`, `later()`, `JobPayload::prepare()`), and publish spans
  still end `ok`. The `horizon` master, `horizon:supervisor` and
  `horizon:listen` processes run no jobs: the package lets go of its
  client there and captures and sends nothing. Config `queue.horizon` /
  `BUGCAPSULE_QUEUE_HORIZON` (default on; `false` turns the package off in
  every Horizon process). `diagnostics()['horizon']` (`installed`,
  `enabled`, `process`). Without `laravel/horizon` nothing is registered.
  See [docs/horizon.md](docs/horizon.md).

* Queue job attempts: under `php artisan queue:work`, each delivery attempt
  is one `queue.process` transaction named after the job's class, with the
  tags `queue.connection`, `queue.name`, `queue.attempt`,
  `queue.max_tries` and `queue.outcome` (`ok`, `released`, `retry`,
  `dead_letter`, `failed`, `timeout`, `cancelled`). Errors reported during
  the attempt carry its trace and span ids (also when not sampled) and the
  tags `queue.job`, `queue.connection`, `queue.name`, `queue.attempt`.
  Config `queue.tracing` / `BUGCAPSULE_QUEUE_TRACING` (default on).
* Producer-to-worker traces: a job dispatched inside a trace gets the W3C
  `traceparent` (nothing else) under the payload key `bugcapsule`, with a
  short `queue.publish` span when the dispatching transaction is sampled;
  the worker continues a valid value and starts a new trace for anything
  else. Not done for the `sync`, `deferred` and `background` drivers.
  Config `queue.propagate` / `BUGCAPSULE_QUEUE_PROPAGATE` (default on).
  The payload callback is added once every service provider booted, so an
  app callback registered in a provider's `register()` / `boot()` runs
  first and its own `bugcapsule` key is left alone; jobs dispatched while
  providers boot get no key. Publish spans end at `JobQueued`, and for a
  batch's bulk push at `BatchDispatched` (status `ok`).
* The attempt's name uses the payload's `displayName` only when it is a
  namespaced class name (for example a mailable or notification class);
  otherwise `data.commandName`, else `<queued job>`. A free-text
  `displayName()` such as `alice42` is never sent.
* `diagnostics()`: `queueTracing`, `queuePropagation` and `queueCounters`
  (`attempts`, `continued`, `restarted`, `propagated`, `skippedExisting`,
  `overwritten`, `timedOut`). `overwritten` counts payloads whose key a
  payload callback registered at runtime replaced (sampled producers).
* `Integration::runQueueJob()` (used by `IsolatingWorker`).
* [docs/queue.md](docs/queue.md).
* **Database and Eloquent spans** (optional). Inside a sampled transaction,
  each query that runs through Laravel's query builder or Eloquent becomes
  a `db.sql.query` span with `db.system`, `db.operation` (first SQL keyword
  from a fixed list), duration and status; database transactions and
  savepoints become `db.sql.transaction` spans (`ok`, `aborted`,
  `cancelled`). Model names (`db.model`, description `SELECT Post`) only
  for classes in the new `database.models` allow-list. N+1 indicator:
  `db.repeat_count` on spans and the transaction tags
  `db.repeated_query_max` / `db.repeated_query_shapes` once a query shape
  runs `database.repeat_threshold` times (default 5) in one transaction.
  SQL text, bindings, table and column names, connection details and model
  attributes are never sent. See [docs/database.md](docs/database.md).
* Config: `database.enabled` (`BUGCAPSULE_DATABASE_ENABLED`, default
  `true`), `database.models` (default `[]`), `database.repeat_threshold`
  (default `5`).
* `diagnostics()['database']`: `enabled`, `registered`, `active`,
  `reason`, `models`, `repeatThreshold`, `openSpans`, `counters` (`spans`,
  `failed`, `abandoned`, `transactions`, `repeatedShapes`, `shapeOverflow`,
  `modelLookups`, `connections`, `rootEvictions`).
* N+1 counts belong to the owning transaction, including queries in child
  spans at any depth. Bounded: 500 shapes per transaction, 16 transactions
  with counts at a time (beyond that the oldest one that is not the current
  request is dropped, its tags written first; `rootEvictions`).
* Artisan command transactions: op `cli`, the resolved command name,
  status and the tags `framework=laravel` and `cli.exit_code`; nested
  `Artisan::call()` as child spans; errors in the command linked to its
  trace. Long-running commands excluded by default. Config
  `console.enabled` (`BUGCAPSULE_CONSOLE_ENABLED`) and `console.exclude`.
  See [docs/artisan.md](docs/artisan.md).
* `php artisan bugcapsule:doctor [--json]`.
* `php artisan bugcapsule:test --local | --send`. It runs only as the
  process's own command (also as a scheduled command) and refuses when
  started from code, from another command or from its lifecycle hooks, and
  under `APP_ENV=testing`.
* A BugCapsule section in `php artisan about`.
* `Integration::inRequest()` and a `console` entry in
  `Integration::diagnostics()`.
* **Laravel Octane support** (experimental): with `laravel/octane`
  installed, every request, task and tick in a worker starts from the
  worker's clean scope; leftovers of an aborted request are reset; events
  are sent after Octane's `OperationReleased`, within one `close_timeout`,
  and held for the 10 s retry interval after a failed send; the worker
  sends once and closes the package's client at `WorkerStopping`.
  Exceptions in Swoole tasks and ticks carry `data.source` `task` / `tick`.
  Tested locally with laravel/octane 2.28.0: RoadRunner 3.5.1 (Laravel
  13.49.0 and 12.78.0) and FrankenPHP 1.14.3 (Laravel 13.49.0), one
  worker, and in-process against Octane's `Worker`. Swoole and OpenSwoole
  are not tested. Errors thrown while a streamed response is sent are
  captured without the request's tags and trace. See
  [docs/octane.md](docs/octane.md).
* Config key `octane.enabled` (`BUGCAPSULE_OCTANE`, default `true`).
* `diagnostics()['octane']` with `enabled`, `available`, `active`,
  `worker`, `operation`, `operations`, `recovered` and `flushesSkipped`.
* `Integration::beginOperation()`, `endOperation()`, `stopWorker()`,
  `octaneActive()`, `currentOperation()` and the `OPERATION_*` constants.
* `laravel/octane` as a `suggest` entry. It is not required, but when it is
  installed it must be 2.24 or later (`conflict` with `<2.24`; 2.24.0 is
  the first with `OperationReleased`). An older Octane is not handled.

### Behaviour notes

* `BUGCAPSULE_ENABLED` fails closed: an unrecognised value turns the
  package off (empty, `null` and `(null)` count as not set).
* No send at terminate under PHP-FPM, CGI, `php -S` or for artisan
  commands; the core's shutdown hook sends once, within one
  `close_timeout`.
* See the README, "Known limitations" and "Not included yet".

### Changed

Compared with earlier local development builds of 0.1.0-dev:

* `IsolatingWorker::runJob()` calls `Integration::runQueueJob()` instead of
  `Integration::runJob()`; with `queue.tracing` off the behaviour is the
  previous one.
* The worker's send rule: sampled transactions alone trigger a send after a
  job only while the last send delivered something, so an unreachable
  BugCapsule no longer costs one `close_timeout` per successful sampled
  job. Error events keep the previous rule.
* Invalid `queue.tracing` / `queue.propagate` values fall back to `true`
  with a warning, like the other switches.
* **With `traces_sample_rate` above 0, request transactions and queue job
  attempt transactions now contain database spans by default.** They are larger and share the core's
  100-span limit. Set `BUGCAPSULE_DATABASE_ENABLED=false` to keep the
  previous behaviour. With `traces_sample_rate` 0 (the default) nothing
  changes: no database listener is registered.
* `illuminate/console` `^12.0 || ^13.0` is now required (part of
  `laravel/framework`).
* Errors reported in artisan commands now carry the command's trace
  context (`contexts.trace`), whatever the sample rate. A `before_send`
  hook that looks at the trace sees it.
* In an Octane worker the terminating callback no longer sends; sending
  moved to `OperationReleased`. Outside Octane workers nothing changes.
  `BUGCAPSULE_OCTANE=false` restores the previous behaviour, including the
  absence of a per-request scope reset.

### Upgrade notes

From an earlier local development build:

* With Horizon installed, errors that the Horizon master or a supervisor
  reports are not sent. The role is taken from the command a process
  starts with: an app command that runs `Artisan::call('horizon:work')`
  stays an ordinary command. Monitor Horizon with `php artisan horizon:status` or your
  process manager, and read its errors in your log. Restart Horizon after
  upgrading (`php artisan horizon:terminate`).
* Jobs dispatched inside a trace now have one more top-level payload key,
  `bugcapsule`. Laravel and older workers ignore unknown keys. If your own
  code writes a payload key named `bugcapsule`, the package leaves it
  alone. To keep payloads unchanged, set `BUGCAPSULE_QUEUE_PROPAGATE=false`.
* Restart queue workers after upgrading (`php artisan queue:restart`).
* Command transactions are **on** by default. They are sent only when
  `traces_sample_rate` is above 0, but with a rate above 0 every artisan
  command (`migrate`, `config:cache`, cron jobs, ...) now sends a
  transaction. Set `BUGCAPSULE_CONSOLE_ENABLED=false` first if you do not
  want that. A published `config/bugcapsule.php` without a `console` block
  uses the defaults.
* **If your jobs or commands open their own transaction**
  (`BugCapsule::startJob()` / `startTransaction()`, for example to get
  database spans there), each run now sends two transactions, in separate
  traces: yours, to which the queries attach, and the package's
  (`queue.process` attempt or `cli` command transaction). An error that
  escapes your transaction is linked to the package's transaction; errors
  you `report()` or capture while your transaction is open are linked to
  yours. To get one: add those commands to `console.exclude`, set
  `BUGCAPSULE_QUEUE_TRACING=false`, or remove your own transaction and rely
  on the package's (in jobs it records the job's queries). With the first
  two, an error that escapes your transaction is sent without a trace (and,
  for jobs, without the attempt tags). See [docs/database.md](docs/database.md#your-own-transaction-in-a-job-or-command).

### Compatibility

* Database spans are additive only: no new Composer requirement, no change
  to existing config keys, variables, events or diagnostics keys, no
  database migration.
* Database spans are tested on Laravel 13.49.0 (package tests and a real
  application) and 12.78.0 (package tests), PHP 8.4.23, SQLite only. MySQL, MariaDB,
  PostgreSQL and SQL Server are not tested. See
  [docs/support-matrix.md](docs/support-matrix.md).
* Rollback: `BUGCAPSULE_DATABASE_ENABLED=false`, or reinstall the previous
  package version.

### Known limitations

* No command transaction under `APP_ENV=testing`, for unknown commands, or
  after an untrapped SIGINT/SIGTERM, `kill -9` or `timeout(1)`.
* The command transaction is not the core's active span: queries in a
  command are not recorded in it, and jobs dispatched from a command get no
  `bugcapsule` payload key, unless the command opens a transaction itself.

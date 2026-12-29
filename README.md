# BugCapsule for Laravel

`bugcapsule/laravel` connects a Laravel application to the BugCapsule PHP
SDK (`bugcapsule/sdk`, the core). It reports the exceptions that reach
Laravel's exception handler, records one transaction per HTTP request, and
sends both to BugCapsule. All capturing, filtering and sending is done by
the core; this package only wires it into Laravel. It works without a
BugCapsule mobile or web SDK.

> **Version 0.1.0** is distributed as a signed Composer artifact under the Bug Capsule Proprietary License. Use requires written permission from Bug Capsule. Check the support matrix before deployment. The optional PHP-FPM timing worker is experimental.
>
> **It sends events by default.** When it is enabled and has an ingest key
> and a service name, events go to `https://api.bugcapsule.com` unless
> `BUGCAPSULE_URL` is set. In development, CI and tests set
> `BUGCAPSULE_ENABLED=false`, or point `BUGCAPSULE_URL` at a local receiver
> (see [Quickstart](#quickstart-one-error-to-a-local-receiver)).

## Contents

* [What it captures](#what-it-captures)
* [What it never collects](#what-it-never-collects)
* [Requirements and supported versions](#requirements-and-supported-versions)
* [Install](#install)
* [Configure](#configure)
* [Quickstart: one error to a local receiver](#quickstart-one-error-to-a-local-receiver)
* [How it hooks into Laravel](#how-it-hooks-into-laravel)
* [Database and Eloquent spans](#database-and-eloquent-spans)
* [Laravel Octane](#laravel-octane)
* [Incoming trace context](#incoming-trace-context)
* [Artisan commands](#artisan-commands)
* [Config cache](#config-cache)
* [Tests in your application](#tests-in-your-application)
* [Disable](#disable) · [Uninstall](#uninstall) · [Rollback](#rollback)
* [Troubleshooting](#troubleshooting)
* [Verify it works](#verify-it-works) · [Failure cases](#failure-cases) · [Performance caveats](#performance-caveats)
* [Compatibility](#compatibility) · [Upgrade](#upgrade) · [Known limitations](#known-limitations) · [Changelog](#changelog)
* [Not included yet](#not-included-yet)

More detail: [docs/lifecycle.md](docs/lifecycle.md) (FPM, `php -S`,
artisan, workers, when events are sent), [docs/queue.md](docs/queue.md)
(job attempts and producer-to-worker traces), [docs/horizon.md](docs/horizon.md)
(Laravel Horizon), [docs/database.md](docs/database.md) (database and
Eloquent spans), [docs/artisan.md](docs/artisan.md) (command transactions,
`bugcapsule:doctor`, `bugcapsule:test`, `about`),
[docs/octane.md](docs/octane.md) (Laravel Octane workers) and
[docs/support-matrix.md](docs/support-matrix.md) (what was tested).

## What it captures

* **Exceptions** that Laravel's exception handler reports: uncaught
  exceptions in controllers, middleware and artisan commands, and every
  `report($e)` call. It honours `$dontReport`, `dontReport()`,
  `shouldReport()` and `reportable()` callbacks that stop reporting.
  Laravel's own logging and error pages are unchanged. HTTP exceptions such
  as `abort(404)` or `abort(403)` are not reported (Laravel does not report
  them by default). A `max_execution_time` fatal error is reported too:
  Laravel turns it into `Symfony\Component\ErrorHandler\Error\FatalError`
  and passes it to its handler.
* **Queue job exceptions** (`queue:work`): each job runs in its own scope,
  and what Laravel's handler reports for the job is captured inside that
  scope, once, with the job's tags (mechanism `job`). Events are sent after
  each job. See [Queue workers](#queue-workers).
* **One transaction per queue job attempt** (`queue:work`, op
  `queue.process`, named after the job's class) with the connection,
  queue, attempt number, max tries and outcome (`ok`, `released`,
  `retry`, `dead_letter`, `failed`, `timeout`, `cancelled`). A job dispatched inside a
  request (or another job) carries the request's `traceparent` in its
  payload, so the worker's transaction joins the same trace. Same sample
  rate as requests. See [docs/queue.md](docs/queue.md).
* **Laravel Horizon workers** (`horizon:work`): the same per-job capture
  and attempt transactions, tagged `queue.runner=horizon`. See
  [Laravel Horizon](#laravel-horizon).
* Each event says where it came from in `mechanism.data.source`: `http`
  (also Octane requests), `queue` (also Horizon workers, which add the
  tag `queue.runner=horizon`), `console`, or under Octane `task` and
  `tick`. The mechanism
  type is `job` for queue jobs and Octane tasks and ticks, and
  `middleware` otherwise, also for artisan commands (the shared event
  contract has no console type).
* **One transaction per HTTP request** (only when
  `BUGCAPSULE_TRACES_SAMPLE_RATE` is above 0; the default is 0, so by
  default only errors are sent). It has op `http.server` and is named
  `METHOD /route/template`, for example `GET /users/{id}`. Tags:
  `http.method`, `http.route` (the template, never the raw path),
  `http.response.status_code` and `framework=laravel`. Request without a
  matching route that ends in 404: `GET <unmatched>`. 4xx responses are
  `ok`; 5xx responses are failed, also when no exception was thrown (then
  there is no error event and no invented stack).
* **Database spans** (optional, on by default when tracing is on): one
  `db.sql.query` span per query inside a sampled transaction, with the
  statement keyword, the database family, the duration, allow-listed
  Eloquent model names and an N+1 indicator. See
  [Database and Eloquent spans](#database-and-eloquent-spans).
* The **error event is linked** to the request's transaction (same trace
  and span ids) when tracing is on. Errors are always sent, whatever the
  sample rate.
* Every event and transaction carries the tag `framework=laravel`, plus
  `service.name` from your config (not when your application created the
  client itself, see [Your own client](#your-own-client)).

The event content (exception class, cause chain, stack frames relative to
your project's base path, tags) and the filtering rules are the core's: see
the core README, section "What is collected".

## What it never collects

The package reads nothing from the request except the method, the matched
route template, the response status code and, only on
[trusted routes](#incoming-trace-context), the `traceparent` header. It
never reads or sends:

* request or response bodies, form input, uploaded files;
* the query string or the raw path;
* cookies, the session, headers (other than `traceparent` as above);
* the client IP address or the user agent;
* SQL statements, bindings, table or column names, connection strings,
  database names or credentials, model attributes (the optional database
  spans carry only the statement keyword, the database family, allow-listed
  model names, repeat counts and timings, see
  [docs/database.md](docs/database.md#privacy-what-is-and-is-not-collected));
* queue job arguments, properties or the serialized command (only the
  job's class name, queue, attempt and max tries; see
  [docs/queue.md](docs/queue.md#privacy-what-is-read-and-what-is-sent));
* exception messages: the core always sends `[filtered]` instead.

What you add yourself with `BugCapsule\BugCapsule::configureScope()`,
`setTag()`, `setContext()` or `setUser()` is sent after the core's secret
filters. Do not put request data there.

## Requirements and supported versions

| | Required | Tested (local, experimental) |
|---|---|---|
| PHP | `^8.3` (from the core) | 8.4.23 on macOS arm64: CLI, `php -S` and PHP-FPM (FPM local, no real web server) |
| Laravel | `illuminate/*` `^12.0 \|\| ^13.0` | 13.49.0 (package tests and a real `laravel/laravel` 13.11.0 application); 12.78.0 (package tests, plus real `laravel/laravel` 12.12.2 applications for the queue scenarios and Octane on RoadRunner) |
| Core | `bugcapsule/sdk` `^0.1.0` | 0.1.0 |
| Composer | 2 | 2.11.4 |
| Laravel Octane | optional; 2.24 or later | 2.28.0 with RoadRunner 3.5.1 (Laravel 13 and 12) and FrankenPHP 1.14.3 (Laravel 13), one worker; Swoole not tested (see [docs/octane.md](docs/octane.md)) |

* Laravel 12 (12.78.0) was tested with the package's own tests and, for the
  queue scenarios and Octane on RoadRunner, in real `laravel/laravel`
  12.12.2 applications. It receives only security fixes from Laravel until
  2027-02-24.
* PHP 8.3, 8.5 and 8.6 are allowed but **not run**. PHP-FPM is
  **experimental**: tested locally on PHP 8.4.23 FPM (macOS arm64, FastCGI
  on 127.0.0.1, no real web server) with Laravel 13.49.0.
* Laravel 10 and 11 are end of life and not supported.

Full table, sources and dates: [docs/support-matrix.md](docs/support-matrix.md).

## Install

Use Composer 2 with ext-zip. Download the signed package files below. The repository type is `artifact`. There is no public Packagist dependency for BugCapsule.

### From built zips (recommended)

- [bugcapsule-sdk-0.1.0.zip](https://docs.bugcapsule.com/assets/downloads/bugcapsule-sdk-0.1.0.zip) · [signature](https://docs.bugcapsule.com/assets/downloads/bugcapsule-sdk-0.1.0.zip.asc) · [checksum](https://docs.bugcapsule.com/assets/downloads/bugcapsule-sdk-0.1.0.zip.sha256)
- [bugcapsule-laravel-0.1.0.zip](https://docs.bugcapsule.com/assets/downloads/bugcapsule-laravel-0.1.0.zip) · [signature](https://docs.bugcapsule.com/assets/downloads/bugcapsule-laravel-0.1.0.zip.asc) · [checksum](https://docs.bugcapsule.com/assets/downloads/bugcapsule-laravel-0.1.0.zip.sha256)

Verify the [release key](https://docs.bugcapsule.com/assets/downloads/bugcapsule-releases.asc) against a trusted fingerprint before importing it. For each zip, run `gpg --verify FILE.zip.asc FILE.zip`. Stop if verification fails.

1. Check both zips, then put the two zips (without the `.sha256` files) in a
   folder of your project, for example `artifacts/`:

   ```sh
   shasum -a 256 -c bugcapsule-sdk-0.1.0.zip.sha256
   shasum -a 256 -c bugcapsule-laravel-0.1.0.zip.sha256
   ```

2. Add an `artifact` repository to your project's `composer.json` (merge
   with what is there; the path is relative to your project):

   ```json
   {
       "repositories": [
           { "type": "artifact", "url": "artifacts/" }
       ]
   }
   ```

3. Require **both** packages with their exact versions:

   ```sh
   composer require bugcapsule/sdk:0.1.0 bugcapsule/laravel:0.1.0
   ```

   Both archives must be available together. Keep Composer’s default stable minimum.

Composer reads every zip in that folder. Keep one zip per package version
there, and give every new build a new version.

### From a local checkout (path repository)

Put the core zip in `artifacts/` as above, and point a `path` repository at
a checkout of this package:

```json
{
    "repositories": [
        { "type": "artifact", "url": "artifacts/" },
        {
            "type": "path",
            "url": "../bug_capsule_laravel_sdk",
            "options": { "symlink": false, "versions": { "bugcapsule/laravel": "0.1.0" } }
        }
    ]
}
```

Then run the same `composer require` as above. `"symlink": false` copies
the package and leaves out its tests, lock file and tool configs (the
`export-ignore` rules in `.gitattributes`). The same fragment is in
[examples/composer-repositories.json](examples/composer-repositories.json).

### Provider discovery

The service provider `BugCapsule\Laravel\BugCapsuleServiceProvider` is
**auto-discovered**: `composer require` runs `package:discover` and nothing
has to be added to `bootstrap/providers.php` or `config/app.php`. If your
application lists `bugcapsule/laravel` under `extra.laravel.dont-discover`,
register the provider yourself; registering it twice does not add anything
twice.

## Configure

Set the variables in your environment or your untracked `.env` file
([examples/env.example](examples/env.example) shows synthetic values):

| Variable | Config key | Default | Meaning |
|---|---|---|---|
| `BUGCAPSULE_FPM_LAZY_CLIENT` | `fpm_lazy_client` | `false` | Defer client creation on unsampled requests in dedicated PHP-FPM pools with immutable settings. See [lifecycle](docs/lifecycle.md) before enabling. Rebuild cached configuration and restart the pool. |
| `BUGCAPSULE_ENABLED` | `enabled` | `true` | `false`, `0`, `off` or `no` turns the package off; `true`, `1`, `on`, `yes`, an empty value, `null` or `(null)` (Laravel reads these two as "not set") keep it on. **Any other value** (for example `disabled` or a typo) also turns it **off**, with the warning `enabled must be a boolean; using false` |
| `BUGCAPSULE_INGEST_KEY` | `ingest_key` | none | **Required.** The project's ingest key. Use an ingest key only, never an account or API token |
| `BUGCAPSULE_SERVICE` | `service` | none | **Required.** Name of this service, `[A-Za-z0-9_.-]`, 1-100 characters, for example `checkout` |
| `BUGCAPSULE_ENVIRONMENT` | `environment` | `APP_ENV`, else `production` | For example `staging` |
| `BUGCAPSULE_RELEASE` | `release` | none | `<service>@<semver>[+<numeric build>]`, for example `checkout@1.2.0+42` |
| `BUGCAPSULE_URL` | `url` | `https://api.bugcapsule.com` | Where events go. Must be `https`; plain `http` only for `localhost`, `127.0.0.0/8` or `[::1]`. An invalid value turns the client off |
| `BUGCAPSULE_TRACES_SAMPLE_RATE` | `traces_sample_rate` | `0` | Share of transactions sent, 0 to 1: request transactions, queue job attempts (`queue.process`) and artisan commands (`cli`). Errors are always sent |
| `BUGCAPSULE_CLOSE_TIMEOUT` | `close_timeout` | `0.5` | Seconds (0 to 2) spent sending at the end of a request, an artisan command, or the process |
| `BUGCAPSULE_DATABASE_ENABLED` | `database.enabled` | `true` | `false` turns database spans off (they exist only when `BUGCAPSULE_TRACES_SAMPLE_RATE` is above 0). An unrecognised value also turns them off, with the warning `database.enabled must be a boolean; using false`. See [docs/database.md](docs/database.md) |
| `BUGCAPSULE_OCTANE` | `octane.enabled` | `true` | Used only under Laravel Octane. `false`, `0`, `off` or `no`: no Octane listeners, so also no per-request scope reset. Another value keeps it on, with the warning `octane.enabled must be a boolean; using true`. See [Laravel Octane](#laravel-octane) |
| `BUGCAPSULE_TRUSTED_TRACE_ROUTES` | `trusted_trace_routes` | none | Comma-separated `Request::is()` patterns where an incoming `traceparent` is continued (in the published config also a PHP list). See [Incoming trace context](#incoming-trace-context) |
| `BUGCAPSULE_QUEUE_TRACING` | `queue.tracing` | `true` | One `queue.process` transaction per job attempt under `queue:work`. `false` keeps only the per-job scope and send. See [docs/queue.md](docs/queue.md#configuration) |
| `BUGCAPSULE_QUEUE_PROPAGATE` | `queue.propagate` | `true` | Jobs dispatched inside a trace get `traceparent` under the payload key `bugcapsule`, and workers continue it. `false`: no key written, keys in queued jobs ignored |
| `BUGCAPSULE_QUEUE_HORIZON` | `queue.horizon` | `true` | With `laravel/horizon` installed: `horizon:work` workers are traced like `queue:work` and tagged `queue.runner=horizon`. `false`: the package is off in every Horizon process. See [Laravel Horizon](#laravel-horizon) |
| `BUGCAPSULE_CONSOLE_ENABLED` | `console.enabled` | `true` | One `cli` transaction per top-level artisan command (when sampled). `false`: no command transactions; exceptions in commands are still reported. Another value keeps it on, with the warning `console.enabled must be a boolean; using true`. See [Artisan commands](#artisan-commands) |

**Keep the ingest key out of the repository.** Read it from the
environment or your secret store; never write it into
`config/bugcapsule.php` and never commit a `.env` file that holds it. The
core never prints the key in diagnostics or errors.

A missing key or service never throws: the package stays off and says why
(see [Troubleshooting](#troubleshooting)).

Other keys, set in the published config file only (no variable):

| Key | Default | Meaning |
|---|---|---|
| `http.enabled` | `true` | `false`: no request middleware, no transactions; exceptions are still reported |
| `report_exceptions` | `true` | `false`: the exception handler hook is not added; transactions still work |
| `queue.enabled` | `true` | `false`: Laravel's worker is not wrapped: no per-job scope, no send after each job, no attempt transactions, no payload key. Job exceptions are then still reported through the exception handler hook, but sent in one batch when the worker process ends, and tags can leak between jobs |
| `trace_propagation_targets` | `[]` | Exact origins (`scheme://host[:port]`) that may receive `traceparent` from the core's outgoing-request integrations (the core's Guzzle middleware). Laravel's `Http` client is not instrumented by this package |
| `before_send` | `null` | Class name of an invokable `__invoke(array $event, BugCapsule\EventHint $hint): ?array`, resolved from the container. Return `null` to drop the event |
| `before_send_transaction` | `null` | Class name of an invokable `__invoke(array $transaction): ?array` |
| `database.models` | `[]` | Eloquent model classes whose name may appear on database spans (allow-list). Empty: no model names |
| `database.repeat_threshold` | `5` | Runs of the same query in one transaction (2 to 1000) before the N+1 indicator is set |
| `console.exclude` | `queue:work`, `queue:listen`, `horizon`, `horizon:*`, `octane:*`, `schedule:work`, `serve`, `tinker`, `pail`, `reverb:start` | Command-name patterns (`*` matches any characters, at most 100) that get no command transaction. `bugcapsule:*` is always excluded. Setting the key replaces the default list. See [docs/artisan.md](docs/artisan.md) |

Hooks are **class names, not closures**, so that `php artisan config:cache`
works. A hook that is not a valid class name, or a class that cannot be
resolved, keeps the whole client **off** (nothing is sent without your
scrubber). Example: [examples/DropHealthChecks.php](examples/DropHealthChecks.php).

To change these keys, publish the config file:

```sh
php artisan vendor:publish --tag=bugcapsule-config
```

This writes `config/bugcapsule.php`. Environment variables are read only in
that file.

## Quickstart: one error to a local receiver

This needs no BugCapsule account and sends nothing out of your machine.
It uses the core's example receiver, a small stand-in for the ingest
endpoint that prints counts and eventIds only.

1. In one terminal, from your project:

   ```sh
   php -S 127.0.0.1:8787 vendor/bugcapsule/sdk/examples/local-receiver.php
   ```

2. Add a route that throws, for example in `routes/web.php` (from
   [examples/routes-quickstart.php](examples/routes-quickstart.php)):

   ```php
   Route::get('/bugcapsule-demo', function () {
       throw new RuntimeException('synthetic demo error');
   });
   ```

3. Add synthetic settings to your local `.env` (made-up key, loopback
   receiver):

   ```sh
   BUGCAPSULE_INGEST_KEY=bc_test_synthetic_0001
   BUGCAPSULE_SERVICE=checkout
   BUGCAPSULE_URL=http://127.0.0.1:8787
   BUGCAPSULE_TRACES_SAMPLE_RATE=1
   ```

   Put them in `.env`, not on the command line: when a `.env` file exists,
   `php artisan serve` starts its server without your shell's variables
   (only a short pass-through list such as `APP_ENV` and `PATH`), unless
   you add `--no-reload`.

4. Start the application and call the route:

   ```sh
   php artisan config:clear
   php artisan serve --port=8000
   ```

   ```sh
   curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/bugcapsule-demo
   ```

Expected: `500` from curl (Laravel's normal error page), and the receiver
prints a line like
`[local-receiver] items=... types=... gzip=... eventIds=...` for the error
event and the request's transaction. With `BUGCAPSULE_TRACES_SAMPLE_RATE=1`
every artisan command also sends its own transaction, so
`php artisan config:clear` prints one more line first:
`items=1 types=transaction` (see [Artisan commands](#artisan-commands)).

Remove the demo route and the four lines from `.env` afterwards. To send to
BugCapsule instead, leave out `BUGCAPSULE_URL` and use your real ingest key
from your secret store.

## How it hooks into Laravel

When the provider boots and the client is active, it adds these, each once
per application:

1. **Global middleware** `BugCapsule\Laravel\Http\TraceRequests`, prepended
   to the HTTP kernel so it is the **outermost** middleware. You do not add
   it yourself. Being first, it sees the final status code, including
   responses rendered from exceptions by Laravel's handler, and it closes
   the request's scope in `finally` even when a later middleware throws.
   A request handled inside another request (a sub-request) is not counted
   as a new request. With `http.enabled = false` it is not added.
2. **A `reportable()` callback** on Laravel's exception handler. It runs for
   exceptions the handler reports and returns nothing, so Laravel's own
   reporting and rendering go on unchanged. With
   `report_exceptions = false` it is not added.
3. **A queue worker wrapper** `BugCapsule\Laravel\Queue\IsolatingWorker`.
   The package extends the `queue.worker` binding and swaps in this class
   only when the worker is exactly Laravel's `Illuminate\Queue\Worker`; it
   overrides only `runJob()`. A worker class of your own or of another
   package is left alone, and a `CallQueuedHandler` binding of your own is
   not touched. With `queue.enabled = false` nothing is swapped. See
   [Queue workers](#queue-workers).
4. **Queue listeners and a job-payload callback** (with `queue.enabled`):
   `JobExceptionOccurred` and `JobTimedOut` give the attempt's outcome
   (`queue.tracing`); a `Queue::createPayloadUsing()` callback writes the
   `bugcapsule` payload key and `JobQueued` ends the `queue.publish` span
   (`queue.propagate`). Your own payload callbacks keep running. See
   [docs/queue.md](docs/queue.md).
5. **A `CommandStarting` listener**, only in console processes and only
   when `laravel/horizon` is installed. It recognises Horizon's
   `horizon:work`, `horizon`, `horizon:supervisor` and `horizon:listen`
   commands and turns the package off in the non-worker processes. See
   [docs/horizon.md](docs/horizon.md#processes-master-supervisor-worker).
6. **Database listeners** (only when `traces_sample_rate` is above 0 and
   `database.enabled` is true): Laravel's query and database-transaction
   events and one `beforeExecuting` callback per connection. See
   [Database and Eloquent spans](#database-and-eloquent-spans).
7. **Artisan listeners** (console only): `CommandStarting`,
   `CommandFinished` and `Terminating` listeners for command transactions
   (with `console.enabled`), and the `bugcapsule:doctor` and
   `bugcapsule:test` commands and the `about` section, which are
   registered also while the package is off. See
   [Artisan commands](#artisan-commands).
8. **Octane listeners** (only when `laravel/octane` is installed and
   `octane.enabled` is on) for `WorkerStarting`, `RequestReceived`,
   `TaskReceived`, `TickReceived`, `OperationReleased` and
   `WorkerStopping`. They do nothing outside an Octane worker. In an
   Octane worker the terminating callback (9) does not send. See
   [Laravel Octane](#laravel-octane).
9. **A terminating callback.** Under PHP-FPM, CGI, `php -S` /
   `php artisan serve` and for artisan commands it sends **nothing**: the
   core's shutdown hook sends once at the end of the request or process,
   within one `close_timeout`. It sends only in a CLI process that serves
   HTTP requests itself (test runners, CLI application servers).
   `app(BugCapsule\Laravel\Integration::class)->setFlushOnTerminate(true)`
   (or `false`) overrides this rule; `null` restores it.

When the package is disabled or misconfigured, none of these is added and
the application behaves as without the package.

Each request has its own scope: tags, context and breadcrumbs you set
during a request are discarded when it ends. The same exception object
captured by hand (`BugCapsule::captureException($e)`) and then reported by
Laravel counts **once**. The same error in another request is a new
occurrence.

The client is the core's process-wide default client, so
`BugCapsule\BugCapsule::captureException()`, `withScope()` and
`configureScope()` in your code use it. Status (never the key or the URL):

```php
app(BugCapsule\Laravel\Integration::class)->diagnostics();
```

### Your own client

If your application already created an active default client with
`BugCapsule\BugCapsule::init()` before the package boots (for example in a
service provider's `register()` method), the package **reuses** it: it
creates no second client, never closes yours, and does not add the
`framework=laravel` tag to it. The package's own settings for that client
(ingest key, service, URL, sample rate, `close_timeout`, hooks) are then
**ignored**; your `init()` options apply. `diagnostics()` shows
`clientSource: application` and a line in `notes` that says so. The
switches `http.enabled`, `report_exceptions`, `queue.enabled` and
`trusted_trace_routes` still apply.

This also holds when your client is **disabled** (for example created with
`'enabled' => false`): the package adopts it, creates no client of its
own and adds no hooks, so nothing is captured. Only a client you already
closed is ignored.

If your application calls `BugCapsule::init()` **after** the package
booted, the core closes the package's client and the package then reports
through yours, so there is still exactly one client.

**More than one Laravel application in one PHP process** (some test suites
and long-running hosts): if a later application boots with the package
disabled, the client created for an earlier application stays the default
for direct `BugCapsule\BugCapsule::*` calls. The package does not close it,
because that would also stop the first application.

### Queue workers

With `queue.enabled = true` (the default), under `php artisan queue:work`:

* Each job run (Laravel's `Worker::runJob()`: the `JobProcessing` event,
  the job, Laravel's failure handling and Laravel's own report of the
  job's exception) happens inside one isolated scope. Tags, context,
  breadcrumbs and duplicate detection start fresh and are cleared
  afterwards, also when the job throws.
* Only Laravel decides what is reported. The package captures what reaches
  its `reportable()` callback, as for HTTP requests, so `dontReport`,
  `map()`, `throttle()` / lotteries, `reportable()` callbacks that stop
  reporting, and an exception's own `report()` method are all honoured. A
  job exception that Laravel reports gives one event with the job's tags
  (mechanism `job`, `data.source` `queue`).
* Right after each job run, a **new** event is sent, within one
  `close_timeout`. The worker's next loop (`Looping`) and `WorkerStopping`
  send what Laravel reported outside a job. A send happens only when a new
  event was queued since the last attempt, so successful jobs and idle
  loops normally cost nothing. While a backlog drains, or on the loop
  where the 10 s retry interval comes due, each loop can cost up to one
  `close_timeout`.
* An event resent after a send was cut off at the timeout keeps the same
  eventId (the core delivers at least once), so the receiver can see it
  twice.
* With BugCapsule down or hanging, a failing job costs at most one
  `close_timeout`. An idle worker retries kept events every 10 s, at most
  one `close_timeout` per attempt.
* After BugCapsule is reachable again, kept events go out with the next new
  event, or on an idle worker within about 10 s plus `--sleep`. The core
  keeps an event for at most 5 attempts and 120 s, so a long outage loses
  its early events, and a full core queue (500 items or 5 MiB) refuses new
  events until a send frees room: right after recovery the first new event
  is still refused as `queue_full`, and a backlog batch can wait for the
  next 10 s retry.
* Events kept for retry are sent by a later flush once their retry delay
  (random, up to 1 s after the first failure, longer after later failures)
  has passed. If the worker exits before that, for example with
  `--stop-when-empty`, `--max-jobs`, `--max-time` or a deploy restart, the
  exit flush sends only the events whose delay passes within
  `close_timeout`. The others are dropped.
  A `close_timeout` of 1 s or more covers the first retry; later retries
  are not guaranteed at exit. Details:
  [docs/lifecycle.md](docs/lifecycle.md#retry-and-recovery).
* Retries are unchanged: tries, backoff, release and failed-job handling
  behave as without the package. Each reported failed attempt is its own
  event.
* Because the scope is at worker level, every job the worker runs is
  covered: queued jobs, listeners, mail, notifications, closures and jobs
  with a custom `handler@method` payload.
* A custom worker class (yours or another package's) gets **no** per-job
  scope: tags set in a job stay on the worker's scope, and events have
  `data.source` `console`. Job exceptions are still reported through the
  handler hook and sent at the next worker loop (`Looping`) or at
  `WorkerStopping`, with the same one-`close_timeout` bound per failing job.
  `diagnostics()['queue']` is then `false`, with a note naming the class.
* With `queue.enabled = false` there is no per-job scope and no send
  during the run: job exceptions are sent in one batch at process exit
  (at most one `close_timeout`), and tags can leak between jobs.
* Jobs run with `dispatch_sync()` or the `sync` driver outside a worker run
  in the caller's scope (for example the HTTP request), with no separate
  scope and no send in between.

On top of this, with `queue.tracing` and `queue.propagate` on (the
defaults), each delivery attempt is one `queue.process` transaction with
its outcome, errors in the attempt are linked to it, and a job dispatched
inside a trace continues that trace in the worker. Retries, releases and
failed jobs stay Laravel's. Details, limits, timeouts and SIGTERM:
[docs/queue.md](docs/queue.md). `queue:listen` and queue drivers other
than `database` were not tested (Redis only through Horizon, below).

### Laravel Horizon

Optional; nothing to register. With `laravel/horizon` 5.52 installed:

* Horizon workers (`horizon:work`) get the queue support above, and their
  attempt transactions and events carry the tag `queue.runner` =
  `horizon`.
* Jobs pushed through Horizon's Redis queue keep the `bugcapsule` payload
  key next to Horizon's keys, so workers continue the producer's trace.
* The `horizon` master, `horizon:supervisor` and `horizon:listen`
  processes run no jobs: the package is off there and sends nothing (their
  errors stay in your log).
* `BUGCAPSULE_QUEUE_HORIZON=false` turns the package off in every Horizon
  process; web processes and `queue:work` are unchanged.

Tested on Laravel 13.49.0 and 12.78.0 with Horizon 5.52.0, including a
real master, supervisor and worker on a local Redis-protocol test server
(not a Redis server). Details, signals and `horizon:terminate`:
[docs/horizon.md](docs/horizon.md).

## Database and Eloquent spans

With `BUGCAPSULE_TRACES_SAMPLE_RATE` above 0, every query that runs through
Laravel's query builder or Eloquent inside a sampled transaction becomes a
`db.sql.query` span, child of the active span (normally the request
transaction). Database transactions (`DB::transaction()`, savepoints) are
`db.sql.transaction` spans.

* A span carries `db.system` (for example `sqlite`, `mysql`,
  `postgresql`), `db.operation` (the first SQL keyword from a fixed list,
  for example `SELECT`), its duration and status, and, only for models you
  list in `database.models`, `db.model` (description `SELECT Post`).
* **N+1 indicator:** when the same query shape runs `repeat_threshold`
  times (default 5) in one transaction, its spans get `db.repeat_count`
  and the transaction gets the tags `db.repeated_query_max` and
  `db.repeated_query_shapes`.
* **Never sent:** SQL text, bindings, table and column names, connection
  details, database names or paths, credentials, model attributes.
* A failed query's span is `internal_error`; the `QueryException` itself is
  reported once by Laravel's handler, as before. Exception: when the failed
  query is the last database activity in a transaction your code opened
  (`startTransaction()` / `startJob()`), the span is `cancelled`, because
  your transaction ends first.
* In artisan commands the package's command transaction is not the active
  span, so a command's queries are recorded only inside a transaction your
  code opens (`BugCapsule::startTransaction()` or `startJob()`). Queue job
  attempts record them in the attempt transaction (`queue.tracing` on).
* Turn it off with `BUGCAPSULE_DATABASE_ENABLED=false`; then no database
  listener is registered. With `traces_sample_rate` 0 (the default) there
  are none either.
* Tested with SQLite only; MySQL, MariaDB, PostgreSQL and SQL Server are not
  tested. Database spans were also run under PHP-FPM 8.4 with OPcache for
  the request, concurrency and disabled scenarios (scope:
  [docs/support-matrix.md](docs/support-matrix.md#database-spans-database));
  the package-wide PHP-FPM status above is unchanged.

Configuration, a runnable example, lifecycle, performance, troubleshooting
and upgrade notes: [docs/database.md](docs/database.md).

## Laravel Octane

With `laravel/octane` installed, the package handles Octane workers by
itself; nothing extra is needed:

* every request, task and tick starts from the worker's clean scope, copied
  when the worker boots (tags, user and context from one request never
  reach the next; one exception if your app calls `BugCapsule::init()`
  after boot, see [docs/octane.md](docs/octane.md#concurrency)), and
  leftovers of an aborted request are reset;
* events are sent after the server has the response, within one
  `close_timeout`; after a failed send, the worker waits 10 s before the
  next attempt, so an unreachable BugCapsule costs about one
  `close_timeout` per worker per 10 s, not one per request;
* when a worker stops (`octane:stop`, `octane:reload`, `--max-requests`)
  it sends once within one `close_timeout`.

Requires laravel/octane **2.24 or later** when installed (`composer.json`
conflicts with older versions). Tested locally (experimental), with
laravel/octane 2.28.0 and one worker:
RoadRunner 3.5.1 on Laravel 13.49.0 and 12.78.0, FrankenPHP 1.14.3 on
Laravel 13.49.0, plus in-process tests against Octane's `Worker`.
FrankenPHP on Laravel 12 was not run; Swoole and OpenSwoole were not
tested. Turning the Octane integration off (`BUGCAPSULE_OCTANE=false`)
also removes the per-request scope reset. An error thrown while a streamed
response is sent is captured without the request's tags and trace, and that
request's transaction says `ok` / 200. Configuration, lifecycle, failure costs,
troubleshooting and limitations: [docs/octane.md](docs/octane.md).

## Incoming trace context

By default an incoming `traceparent` header is **ignored** and every
request starts a new trace. On public endpoints anyone can send that
header.

Continue a caller's trace only on paths that only your own clients or your
own gateway reach:

```sh
BUGCAPSULE_TRUSTED_TRACE_ROUTES="api/*,internal/*"
```

Patterns are **path** patterns (not route names) in Laravel's
`Request::is()` syntax, without the
leading `/` (`/api/*` is treated as `api/*`). `*` trusts every path; use it
only when the application is reachable only through your gateway. At most
100 patterns.

On a trusted path only a strictly valid W3C `traceparent` is continued. A
missing, invalid, all-zero or repeated (several headers, or a
comma-joined value) header starts a new trace. Continuing only **links**
the traces: it never grants access, never selects a project or user, and
never forces sampling (your `traces_sample_rate` decides). `baggage` is
not read. The header is not stored or sent back.

## Artisan commands

* **Command transactions:** each artisan command gets one transaction
  (op `cli`, the command name, status and the tags `framework=laravel`
  and `cli.exit_code`), sent
  when `BUGCAPSULE_TRACES_SAMPLE_RATE` is above 0. Errors raised in the
  command are linked to it. No arguments, options, environment or output
  are read. Long-running commands such as `queue:work` and
  `schedule:work` are excluded by default. Turn them off with
  `BUGCAPSULE_CONSOLE_ENABLED=false`.
* **`php artisan bugcapsule:doctor`** (`--json`): the package's state,
  without the key or the URL, and without sending anything. Exit 0 when
  healthy.
* **`php artisan bugcapsule:test --local`**: sends one synthetic event to a
  loopback receiver and prints its eventId and the delivery result
  (`--send` sends to the configured URL instead). Run it as its own
  command; started from code, from another command or from its lifecycle
  hooks, and under `APP_ENV=testing`, it refuses.
* **`php artisan about`** has a BugCapsule section (states only).
* **Limits:** no command transactions under `APP_ENV=testing` (and
  `bugcapsule:test` refuses, with its own message) or for unknown
  commands; an untrapped SIGINT/SIGTERM, `kill -9` or `timeout`
  loses the command's transaction (as without the package, nothing can be
  sent then); the command transaction is not the core's active span.

Details, defaults and limits: [docs/artisan.md](docs/artisan.md).

## Config cache

The package reads environment variables only inside
`config/bugcapsule.php` (its own default or your published copy), and the
core is given no environment of its own. So `php artisan config:cache`
keeps the values, and after caching, changes to `.env` or the environment
have **no effect** until you run `php artisan config:cache` again or
`php artisan config:clear`. Do not call `env('BUGCAPSULE_...')` elsewhere
in your code.

`php artisan route:cache` does not affect the package.

## Tests in your application

Do not let your test suite send events. Either turn the package off in
`phpunit.xml`:

```xml
<env name="BUGCAPSULE_ENABLED" value="false"/>
```

or keep it on and keep events in memory, by binding the core's test
transport in a service provider's `register()` method (the package reads
the binding when it boots):

```php
use BugCapsule\Transport\InMemoryTransport;
use BugCapsule\Transport\TransportInterface;

$this->app->instance(TransportInterface::class, new InMemoryTransport());
```

If the tests run with a cached config, `<env>` values are ignored: run
`php artisan config:clear` first.

## Disable

Set `BUGCAPSULE_ENABLED=false` (and run `php artisan config:cache` again if
you cache the config; restart queue workers). The package then creates no
client, adds no middleware, no exception callback, no queue worker wrapper,
no job-payload callback and no terminating callback, and sends nothing. Calls to `BugCapsule\BugCapsule::captureException()` in your code
do nothing and return reason `not_initialized`.

To keep only some parts: `http.enabled = false` (no request
transactions), `report_exceptions = false` (no automatic error reports) or
`queue.enabled = false` (no per-job scope and send, no job transactions,
no payload key) in the published config, or
`BUGCAPSULE_QUEUE_TRACING=false` / `BUGCAPSULE_QUEUE_PROPAGATE=false`
(see [docs/queue.md](docs/queue.md#disable-remove-roll-back)),
`BUGCAPSULE_DATABASE_ENABLED=false` (no database spans),
`BUGCAPSULE_CONSOLE_ENABLED=false` (no artisan command
transactions), or `BUGCAPSULE_OCTANE=false` (no Octane listeners and no
per-request scope reset, see
[docs/octane.md](docs/octane.md#turn-it-off-or-remove-it)). The
`bugcapsule:*` commands stay registered while the package is disabled.

## Uninstall

1. Remove your own calls to `BugCapsule\...` classes, if any, and the
   `before_send` / `before_send_transaction` classes you wrote for it.
2. Remove the packages, this package first, then the core:

   ```sh
   composer remove bugcapsule/laravel
   composer remove bugcapsule/sdk
   ```

   `composer remove bugcapsule/laravel bugcapsule/sdk` in one command also
   finishes without errors. Composer runs `package:discover`, so the
   provider is no longer loaded.
3. Remove the published config file, if you published it:

   ```sh
   rm config/bugcapsule.php
   ```

4. Clear Laravel's caches:

   ```sh
   php artisan optimize:clear
   ```

   In an application made from the `laravel/laravel` skeleton,
   `composer remove` already deletes the cached config and the cached
   provider list (`bootstrap/cache/config.php`, `services.php`,
   `packages.php`, through its `post-autoload-dump` script), but **not the
   route cache**. `optimize:clear` clears all of them (`php artisan
   route:clear` is enough for the routes). Run `php artisan config:cache` /
   `route:cache` again afterwards if you cache them in production.
   `composer remove` does not delete a published `config/bugcapsule.php`;
   left behind it does no harm (it only calls `env()`), and step 3 deletes
   it.

5. Remove the `BUGCAPSULE_*` variables from your environment and `.env`.
6. Remove the `artifact` and `path` entries from `repositories` in your
   `composer.json`, delete the folder that held the zip, and refresh the
   lock file (otherwise `composer validate` says it is not up to date):

   ```sh
   composer update --lock
   ```

If you listed the provider by hand (because of `dont-discover`), remove that
line too, or Laravel fails to boot with a "class not found" error.

## Rollback

1. **Stop it without a deploy:** set `BUGCAPSULE_ENABLED=false`, run
   `php artisan config:cache` if you cache the config, and restart PHP-FPM
   or your workers (`php artisan octane:reload` under Octane) so
   long-running processes read the new config. Under Octane,
   `BUGCAPSULE_OCTANE=false` switches off only the Octane integration; see
   [docs/octane.md](docs/octane.md#upgrade-and-rollback).
2. **Go back to a previous version:** restore your previous
   `composer.json` and `composer.lock`, put the previous zips (core and
   package, with their `.sha256` files checked) back in `artifacts/` in
   place of the new ones, and run `composer install`. With a path
   repository, point it back at the previous package folder.
3. **Remove it fully:** follow [Uninstall](#uninstall).

Published versions are never deleted; fixes ship as a new version.

## Troubleshooting

**No events arrive.**

1. `php artisan config:clear`, then check again. A cached config ignores
   your current environment.
2. Print the status in `php artisan tinker`:
   `app(BugCapsule\Laravel\Integration::class)->diagnostics()`.
   * `enabled: false`: `BUGCAPSULE_ENABLED` is off, or has a value that is
     not recognised (then `warnings` says
     `enabled must be a boolean; using false`).
   * `http`, `reportExceptions`, `queue`, `queueTracing`,
     `queuePropagation`: whether each hook is actually installed (false
     while the package is inactive); `queueCounters` counts traced job
     attempts and payloads given a `traceparent`.
   * `active: false` and `errors` or `client.errors` filled: the ingest key
     or service is missing or invalid, `BUGCAPSULE_URL` is invalid, or a
     `before_send` hook cannot be resolved. Errors never contain the key.
   * `warnings`: a value fell back to its default (names only).
   * `client.counters.dropped`: why events were dropped
     (`transport_ingest_key_refused`, `transport_network`,
     `transport_timeout`, ...). See the core README, "Troubleshooting".
     `duplicate` is not a lost event: it rises only when your application
     reports the **same exception object** more than once (for example
     `report($e)` and then rethrowing `$e` to the handler); that object is
     still sent once. In normal HTTP, artisan and `queue:work` use it
     stays 0.
3. The exception is not reported by Laravel: it is in `$dontReport`, is an
   HTTP exception (`abort(404)`), or one of your `reportable()` callbacks
   that runs before ours returns `false` (or calls `->stop()`). The
   package's callback is added when the exception handler is first
   resolved. Callbacks added after that run after ours; callbacks from
   `withExceptions()` in `bootstrap/app.php` can run before ours.
4. `report_exceptions` is `false`.
5. Queue worker: `queue.enabled` is `false` (events then go out in one
   batch when the worker process exits, and tags can leak between jobs), or
   the worker is not Laravel's own `Illuminate\Queue\Worker` (a custom
   worker class: `diagnostics()['queue']` is `false` with a note; events go
   out at the next worker loop, without a per-job scope). Restart workers
   after a config change: a running worker keeps its old config.
6. Your application created the client itself: `clientSource` is
   `application` and the package's key, service and URL settings are
   ignored; if your client is disabled, nothing is captured (see
   [Your own client](#your-own-client)).

**The same error appears twice.** Within one request, the same exception
object counts once, also when you capture it by hand and Laravel reports
it. Two events mean two different exception objects (for example you
caught the error, captured it, then threw a new exception), or the same
error in two requests, which is a new occurrence by design. Two copies
with the **same eventId** are one event resent after a send was cut off at
`close_timeout` (the core delivers at least once). If you also use
another error-reporting package or a custom `report()` that calls
`BugCapsule::captureException()` with a new exception, you get both.

**No transaction, or the error has no trace.**

* `traces_sample_rate` is 0 (the default): no transactions are sent. The
  error event still carries trace ids.
* `http.enabled` is `false`. For queue jobs see
  [docs/queue.md](docs/queue.md#troubleshooting); for artisan commands see
  [docs/artisan.md](docs/artisan.md#no-transaction-for-a-command).
* The cached config holds an old sample rate: `php artisan config:clear`.

**The caller's trace is not continued.** The path does not match
`BUGCAPSULE_TRUSTED_TRACE_ROUTES` (patterns are without the leading `/`),
the header is not a valid W3C `traceparent`, or it arrived more than once.
`client.tracing.counters` in the diagnostics counts `continued` (the
caller's trace was continued) and `restarted.untrusted`,
`restarted.missing`, `restarted.invalid` and `restarted.multiple` (a new
trace was started, by reason).

**Requests wait at the end.** The core's shutdown hook sends once per
request, within one `close_timeout`. Under `php artisan serve` / `php -S`
the connection stays open during that send: measured with the default 0.5 s,
a failing request took about 0.49-0.52 s longer with a receiver that
accepts the connection but never answers, and at most 0.50 s longer with a
refused connection (package process tests, Laravel 13 and 12). Under PHP-FPM
the response is already complete for the client and the FPM worker waits
instead (measured: one `close_timeout`, 501-505 ms, with a hanging
receiver).
Lower `BUGCAPSULE_CLOSE_TIMEOUT` if BugCapsule is slow or unreachable. See
[docs/lifecycle.md](docs/lifecycle.md).

**Under Octane, events arrive only when the worker stops, or tags leak
between requests.** See [docs/octane.md](docs/octane.md#troubleshooting).

**Frames are marked as not your code.** Frames are relative to Laravel's
base path; files in `vendor/` are marked as not yours by design.

## Verify it works

1. **Provider loaded:** `php artisan package:discover` lists
   `bugcapsule/laravel`.
2. **Configuration:** in `php artisan tinker`, run
   `app(BugCapsule\Laravel\Integration::class)->diagnostics()`. You want
   `enabled: true`, `active: true`, empty `errors`, and `http`,
   `reportExceptions` and `queue` as you configured them. The key and the
   URL are never shown.
3. **Delivery, without BugCapsule:** run the
   [Quickstart](#quickstart-one-error-to-a-local-receiver). You want a
   `500` from the demo route and one
   `[local-receiver] items=2 types=event,transaction` line (with
   `BUGCAPSULE_TRACES_SAMPLE_RATE=1`).
4. **Nothing sent when disabled:** with `BUGCAPSULE_ENABLED=false` (and
   `php artisan config:clear`), the same request still answers `500` and
   the receiver gets nothing.
5. **Delivery to BugCapsule:** in staging, trigger one synthetic error and
   check `client.counters.sent` in the diagnostics of a later request or
   command; `client.counters.dropped` should stay empty.

## Failure cases

Your application's responses, exit codes and retry behaviour stay the same
in every case below; only the time spent sending grows, and it is bounded.

| Situation | Web request (`php -S`; under FPM the worker waits, not the client) | `queue:work` job | What is lost |
|---|---|---|---|
| Receiver offline (connection refused) | up to one `close_timeout` per request that has something to send | up to one `close_timeout` per failing job | events whose retry budget (5 attempts or 2 minutes) runs out |
| Receiver hanging (accepts, never answers) | same bound | same bound | same; a send cut off at the timeout can be resent with the same eventId |
| `401` (key refused) | client stops for the process | client stops for the worker | everything after the `401` |
| Other `4xx` / `5xx` | as in the core: other `4xx` dropped, `5xx` retried | same | see the core README, "Failure cases at a glance" |
| Core queue full (500 items or 5 MiB) | not reached by one request | new events refused (`queue_full`) until a send frees room; right after recovery the first new event is still refused | refused events |
| Worker exits during a retry delay | not applicable | only events whose retry delay passes within `close_timeout` are sent | the others |

## Performance caveats

* **Dead or hanging receiver, web:** measured under `php -S` with
  `close_timeout` 0.5: a failing request took 0.49-0.52 s longer (hanging)
  and at most 0.50 s longer (refused), Laravel 13 and 12. Status, body and
  headers were unchanged.
* **Dead receiver, queue:** at most one `close_timeout` per failing job (3
  failing jobs: about 1.52 s against 0.004 s without the package, at
  `close_timeout` 0.5); successful jobs and idle loops add nothing unless a
  backlog drains or the 10 s retry interval comes due.
* **Normal overhead:** informal only, on an earlier development build
  (`php -S`, no OPcache, 300 sequential requests per mode): p50 58.26 ms
  without the package, 58.48 ms disabled, 60.48 ms active without traces,
  61.79 ms at 100 % traces. Not a benchmark; the core's numbers apply (see
  the core's support matrix). Use OPcache in production.
* **PHP-FPM with OPcache** (local, no real web server, 2 workers, loaded
  shared machine, Laravel 13.49.0): about +0.5 ms p50 / +1.91 ms p95
  disabled and +0.8 ms p50 / +3.37 ms p95 at 5 % traces, up to 3 MiB RSS per
  worker. **The p95 target was met only when disabled, and the throughput
  target (under 5 % drop) was not met** (−15 % disabled, −24 % at 5 %
  traces); the no-package baseline itself varied by ±17 % between rounds,
  and the percentages depend on the load client, so the absolute cost is
  the stable figure. A hanging, refused or unreachable receiver holds each
  failing request's worker for up to one `close_timeout` (retries within
  it). Measured with a FastCGI client, not nginx or Apache. Full table:
  [docs/support-matrix.md](docs/support-matrix.md#php-fpm-and-opcache-measured-local).

## Compatibility

| `bugcapsule/laravel` | `bugcapsule/sdk` (core) | Laravel | PHP |
|---|---|---|---|
| 0.1.0 | 0.1.0 (`^0.1.0`) | 12.x and 13.x (`illuminate/*` `^12.0 \|\| ^13.0`); tested 13.49.0 and 12.78.0 | `^8.3`; tested 8.4.23 only |

## Upgrade

0.1.0 is the first version. For later versions:

1. Read [CHANGELOG.md](CHANGELOG.md).
2. Put the new zips (core and package) in `artifacts/`, keep the previous
   ones elsewhere, and require the new exact versions of both packages.
3. If you published `config/bugcapsule.php`, compare it with the package's
   new `config/bugcapsule.php` and add new keys.
4. Run `php artisan config:clear` (and `config:cache` again if you cache),
   restart PHP-FPM and queue workers, then follow
   [Verify it works](#verify-it-works).

If something goes wrong, follow [Rollback](#rollback).

## Known limitations

* **Signed download.** Use the two versioned Composer artifacts linked above.
* **PHP-FPM: experimental (local).** Tested on PHP 8.4.23 FPM on macOS
  arm64, FastCGI on 127.0.0.1, no real web server. Not tested:
  `request_terminate_timeout` killing a worker during a send, the 2 s
  `close_timeout` cap, a real nginx or Apache in front, Laravel 12 under
  FPM.
* **OPcache with `validate_timestamps=0`:** reload FPM after
  `php artisan config:cache`, otherwise the old config stays in use.
* **Untested:** PHP 8.3, 8.5 and 8.6; Linux and Windows; Laravel 12 in a
  real application beyond the queue and Octane RoadRunner runs;
  `queue:listen`, queue drivers other than `database` (Redis only through
  Horizon 5.52.0, against a Redis-protocol test server), Octane with Swoole
  or OpenSwoole, FrankenPHP on Laravel 12.
* **At-least-once delivery.** A send cut off at its timeout can be resent
  with the same eventId; BugCapsule stores each eventId once per project.
* **Worker exit can lose a retried event.** An event still waiting for its
  retry delay is sent at exit only if the delay passes within
  `close_timeout`. A `close_timeout` of 1 s or more covers the first retry;
  later retries are not guaranteed.
* **Core queue cap and retry budget:** 500 items or 5 MiB, 5 attempts or 2
  minutes per event. A long outage loses its early events.
* **Your own transaction inside a command or a job gives two.** If code
  in an artisan command or a queued job opens its own transaction
  (`BugCapsule::startJob()` / `startTransaction()`), two transactions are
  sent, in **separate traces**: yours, which holds the database query
  spans, and the package's (`cli` for the command, `queue.process` for the
  job attempt, which then holds only the queue driver's own queries). An
  error that escapes your transaction is linked to the package's
  transaction; errors you `report()` or capture while your transaction is
  open are linked to yours. To get one transaction: add the command to
  `console.exclude`, or set `BUGCAPSULE_QUEUE_TRACING=false` for jobs (an
  error that escapes your transaction is then sent without a trace), or
  remove your own transaction and rely on the package's (in jobs it
  records the job's queries).
* An exception handler bound with `$app->instance()` after the package
  booted gets no BugCapsule callback.
* More than one Laravel application in one process: see
  [Your own client](#your-own-client).

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## Not included yet

These are planned as separate pieces and are **not** in this version:

* **Laravel Octane beyond what was tested:** Swoole and OpenSwoole are not
  tested, coroutines inside a request are not supported, FrankenPHP on
  Laravel 12 was not run, and errors thrown while a streamed response is
  sent carry no request tags or trace. See
  [docs/octane.md](docs/octane.md#limitations).
* **Queue:** span links (the core supports one parent), batch-level
  transactions, queue drivers other than `database` and `queue:listen`
  (not tested). See [docs/queue.md](docs/queue.md#not-covered).
* **Horizon**: Horizon's events, tags, metrics and notifications, and
  errors of the master and supervisor processes. See
  [docs/horizon.md](docs/horizon.md#not-covered).
* **Database spans, beyond the base above:** spans in artisan command
  transactions (the command transaction is not the active span, so a
  command's queries are recorded only inside a transaction you open);
  tests against MySQL, MariaDB, PostgreSQL and SQL Server.
* Transactions of their own for scheduled closures and jobs (`schedule:run`
  and scheduled commands are covered, see
  [docs/artisan.md](docs/artisan.md#scheduled-tasks)), Laravel
  `Http` client spans, log channels: none.

### Optional FPM preload and relay experiments

On a dedicated PHP-FPM master with one Composer project using laravel/framework, set opcache.preload to the absolute path of vendor/bugcapsule/laravel/examples/preload-framework.php. Restart the master after each deploy. This script compiles the SDK and the service provider, queue and query event declarations used during boot. It does not boot the application. For split Illuminate packages use examples/preload.php.

For the optional local relay, review vendor/bugcapsule/sdk/docs/fpm-relay.md and configure the dedicated worker first. In the application provider register a singleton for the transport using the same endpoint and key as the worker. Put the private socket path in a separate application config file so config:cache can preserve it.

```php
$this->app->singleton(\BugCapsule\Transport\TransportInterface::class, static function () {
    $url = config('bugcapsule.url') ?? \BugCapsule\Options::DEFAULT_URL;
    $endpoint = \BugCapsule\Options::endpointFor($url)['endpoint'];
    return new \BugCapsule\Transport\LocalRelay(
        config('services.bugcapsule.socket'),
        config('bugcapsule.ingest_key'),
        $endpoint
    );
});
```

The existing Laravel middleware still owns request start and completion. The worker must run the same SDK build. In this mode sent counts indicate local admission. Monitor forwarding failures separately.

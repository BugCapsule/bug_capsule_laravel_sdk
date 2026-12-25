# BugCapsule for Laravel

`bugcapsule/laravel` connects a Laravel application to the BugCapsule PHP
SDK (`bugcapsule/sdk`, the core). It reports the exceptions that reach
Laravel's exception handler, records one transaction per HTTP request, and
sends both to BugCapsule. All capturing, filtering and sending is done by
the core; this package only wires it into Laravel. It works without a
BugCapsule mobile or web SDK.

> **Status: experimental, local only, not published.** The API and the
> config keys may still change. Do not use it in production yet.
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
* [Incoming trace context](#incoming-trace-context)
* [Config cache](#config-cache)
* [Tests in your application](#tests-in-your-application)
* [Disable](#disable) · [Uninstall](#uninstall) · [Rollback](#rollback)
* [Troubleshooting](#troubleshooting)
* [Not included yet](#not-included-yet)

More detail: [docs/lifecycle.md](docs/lifecycle.md) (FPM, `php -S`,
artisan, workers, when events are sent) and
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
* Each event says where it came from in `mechanism.data.source`: `http`,
  `queue` or `console`. The mechanism type is `job` for queue jobs and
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
* SQL statements, bindings or connection strings (there is no database
  integration yet);
* exception messages: the core always sends `[filtered]` instead.

What you add yourself with `BugCapsule\BugCapsule::configureScope()`,
`setTag()`, `setContext()` or `setUser()` is sent after the core's secret
filters. Do not put request data there.

## Requirements and supported versions

| | Required | Tested (local, experimental) |
|---|---|---|
| PHP | `^8.3` (from the core) | 8.4.23 on macOS, CLI and `php -S` only |
| Laravel | `illuminate/*` `^12.0 \|\| ^13.0` | 13.49.0 (package tests and a real `laravel/laravel` 13.11.0 application); 12.78.0 (package tests only) |
| Core | `bugcapsule/sdk` `^0.1.0-dev` | 0.1.0-dev |
| Composer | 2 | 2.11.4 |

* Laravel 12 was tested only with the package's own tests (12.78.0), not
  in a real application. It receives only security fixes from Laravel until
  2027-02-24.
* PHP 8.3, 8.5 and 8.6 are allowed but **not run**. PHP-FPM is **not
  tested** (no FPM runtime was available).
* Laravel 10 and 11 are end of life and not supported.

Full table, sources and dates: [docs/support-matrix.md](docs/support-matrix.md).

## Install

The package is **not on Packagist**, and neither is the core. On
2026-12-24 the names `bugcapsule/laravel` and `bugcapsule/sdk` were free on
Packagist (no `bugcapsule` vendor). They are not reserved. Once published,
the install would be:

```sh
composer require bugcapsule/laravel
```

Until then, install both packages from local copies. You get the core as a
built zip (`bugcapsule-sdk-<version>.zip` and its `.sha256`) and this
package as a folder (a checkout or an unpacked copy).

1. Check the core zip, then put it alone in a folder of your project, for
   example `artifacts/`:

   ```sh
   shasum -a 256 -c bugcapsule-sdk-0.1.0-dev.zip.sha256
   ```

2. Add two repositories to your project's `composer.json` (merge with what
   is there; paths are relative to your project):

   ```json
   {
       "repositories": [
           { "type": "artifact", "url": "artifacts/" },
           {
               "type": "path",
               "url": "../bug_capsule_laravel_sdk",
               "options": { "symlink": false, "versions": { "bugcapsule/laravel": "0.1.0-dev" } }
           }
       ]
   }
   ```

   `"symlink": false` copies the package and leaves out its tests, lock
   file and tool configs (the `export-ignore` rules in `.gitattributes`).
   The same fragment is in
   [examples/composer-repositories.json](examples/composer-repositories.json).

3. Require **both** packages with their exact versions:

   ```sh
   composer require bugcapsule/sdk:0.1.0-dev bugcapsule/laravel:0.1.0-dev
   ```

   Requiring only `bugcapsule/laravel` fails with a stable
   `minimum-stability` (Laravel's default), because the core is a `-dev`
   version: `bugcapsule/laravel 0.1.0-dev requires bugcapsule/sdk
   ^0.1.0-dev -> found bugcapsule/sdk[0.1.0-dev] but it does not match your
   minimum-stability`. Naming both exact versions works without changing
   `minimum-stability`.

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
| `BUGCAPSULE_ENABLED` | `enabled` | `true` | `false`, `0`, `off` or `no` turns the package off; `true`, `1`, `on`, `yes`, an empty value, `null` or `(null)` (Laravel reads these two as "not set") keep it on. **Any other value** (for example `disabled` or a typo) also turns it **off**, with the warning `enabled must be a boolean; using false` |
| `BUGCAPSULE_INGEST_KEY` | `ingest_key` | none | **Required.** The project's ingest key. Use an ingest key only, never an account or API token |
| `BUGCAPSULE_SERVICE` | `service` | none | **Required.** Name of this service, `[A-Za-z0-9_.-]`, 1-100 characters, for example `checkout` |
| `BUGCAPSULE_ENVIRONMENT` | `environment` | `APP_ENV`, else `production` | For example `staging` |
| `BUGCAPSULE_RELEASE` | `release` | none | `<service>@<semver>[+<numeric build>]`, for example `checkout@1.2.0+42` |
| `BUGCAPSULE_URL` | `url` | `https://api.bugcapsule.com` | Where events go. Must be `https`; plain `http` only for `localhost`, `127.0.0.0/8` or `[::1]`. An invalid value turns the client off |
| `BUGCAPSULE_TRACES_SAMPLE_RATE` | `traces_sample_rate` | `0` | Share of request transactions sent, 0 to 1. Errors are always sent |
| `BUGCAPSULE_CLOSE_TIMEOUT` | `close_timeout` | `0.5` | Seconds (0 to 2) spent sending at the end of a request, an artisan command, or the process |
| `BUGCAPSULE_TRUSTED_TRACE_ROUTES` | `trusted_trace_routes` | none | Comma-separated `Request::is()` patterns where an incoming `traceparent` is continued (in the published config also a PHP list). See [Incoming trace context](#incoming-trace-context) |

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
| `queue.enabled` | `true` | `false`: Laravel's worker is not wrapped: no per-job scope, no send after each job. Job exceptions are then still reported through the exception handler hook, but sent in one batch when the worker process ends, and tags can leak between jobs |
| `trace_propagation_targets` | `[]` | Exact origins (`scheme://host[:port]`) that may receive `traceparent` from the core's outgoing-request integrations (the core's Guzzle middleware). Laravel's `Http` client is not instrumented by this package |
| `before_send` | `null` | Class name of an invokable `__invoke(array $event, BugCapsule\EventHint $hint): ?array`, resolved from the container. Return `null` to drop the event |
| `before_send_transaction` | `null` | Class name of an invokable `__invoke(array $transaction): ?array` |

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
event and the request's transaction.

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
4. **A terminating callback.** Under PHP-FPM, CGI, `php -S` /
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

Still missing (planned as the queue integration): a transaction per job
attempt, retry and dead-letter details, and linking the job's trace to the
code that dispatched it. `queue:listen` and Horizon (`horizon:work`) were
not tested.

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
client, adds no middleware, no exception callback, no queue worker wrapper
and no terminating callback, and sends nothing. Calls to `BugCapsule\BugCapsule::captureException()` in your code
do nothing and return reason `not_initialized`.

To keep only some parts: `http.enabled = false` (no transactions),
`report_exceptions = false` (no automatic error reports) or
`queue.enabled = false` (no per-job scope and send) in the published
config.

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
   or your workers so long-running processes read the new config.
2. **Go back to a previous version:** restore your previous
   `composer.json` and `composer.lock` and run `composer install`. With
   local copies, keep the previous core zip (and its `.sha256`) and the
   previous package folder, and point the repositories back at them.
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
   * `http`, `reportExceptions`, `queue`: whether each hook is actually
     installed (false while the package is inactive).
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
* `http.enabled` is `false`, or the request came from artisan or a queue
  job (no transactions there yet).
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
the response should already be complete for the client (not tested).
Lower `BUGCAPSULE_CLOSE_TIMEOUT` if BugCapsule is slow or unreachable. See
[docs/lifecycle.md](docs/lifecycle.md).

**Frames are marked as not your code.** Frames are relative to Laravel's
base path; files in `vendor/` are marked as not yours by design.

## Not included yet

These are planned as separate pieces and are **not** in this version:

* **Laravel Octane** (Swoole, RoadRunner, FrankenPHP): not supported and
  not tested. Turn the package off under Octane for now.
* **Queue, beyond the base above:** transactions per job attempt, retry
  and dead-letter details, producer-to-consumer trace linking.
  `queue:listen` was not tested.
* **Horizon**: not tested and not supported (whether `horizon:work` uses
  the wrapped worker is not verified).
* **Artisan commands** `bugcapsule:doctor` and `bugcapsule:test`, and a
  BugCapsule section in `php artisan about`: not included. Use the
  `diagnostics()` call above.
* **Eloquent / database spans**: none. No SQL is read.
* Transactions for artisan commands and scheduled tasks, Laravel `Http`
  client spans, log channels: none.

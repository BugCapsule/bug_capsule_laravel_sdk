# Laravel Octane

Checked: **2026-12-25**. Package status: **experimental, local only, not
published.** Statements marked *not tested* or *from the source* come from
reading the Laravel Octane source, not from a run.

`bugcapsule/laravel` supports Laravel Octane workers: every request, task
and tick starts from the worker's clean scope, events are sent after the
server has handed the response back, and the worker sends what is left once
when it stops. There is nothing extra to install or configure.

## Contents

* [Tested versions](#tested-versions)
* [Install](#install)
* [Configuration](#configuration)
* [Minimal example](#minimal-example)
* [Lifecycle per Octane event](#lifecycle-per-octane-event)
* [Errors and tracing](#errors-and-tracing)
* [Privacy](#privacy)
* [Concurrency](#concurrency)
* [Worker shutdown](#worker-shutdown)
* [When BugCapsule is down or slow](#when-bugcapsule-is-down-or-slow)
* [Performance](#performance)
* [Troubleshooting](#troubleshooting)
* [Check that it works](#check-that-it-works)
* [Turn it off or remove it](#turn-it-off-or-remove-it)
* [Upgrade and rollback](#upgrade-and-rollback)
* [Limitations](#limitations)
* [Changelog](#changelog)

## Tested versions

| | Tested | Allowed |
|---|---|---|
| Laravel | laravel/framework **13.49.0** and **12.78.0** | `^12.0 \|\| ^13.0` (this package); Octane 2.28 itself needs `^12.69 \|\| ^13.30` |
| laravel/octane | **2.28.0** | optional (`suggest` only); **2.24 or later** when installed (`composer.json` conflicts with `<2.24`) |
| PHP | **8.4.23** (static CLI build, macOS arm64); FrankenPHP runs its own embedded PHP (8.6.1 in FrankenPHP v1.14.3) | `^8.3` |
| Server | **RoadRunner 3.5.1** (Laravel 13.49.0 and 12.78.0), **FrankenPHP 1.14.3** (Laravel 13.49.0 only) | Swoole and OpenSwoole: **not tested** |

What ran:

* **In-process tests against Octane's own `Worker`.** The package's test
  suite drives the real `Laravel\Octane\Worker`, `ApplicationFactory`,
  `ApplicationGateway`, Octane's events and Octane's default listeners,
  with a fake server client in place of RoadRunner, FrankenPHP or Swoole:
  requests, tasks, ticks, worker errors, worker stop, 1000 interleaved
  operations in one worker, a dead or hanging receiver, scope set by early
  `RequestReceived` listeners, streamed responses, an older Octane without
  `OperationReleased`. 49 Octane tests (543 tests in total), green on
  Laravel 13.49.0 and 12.78.0.
* **Real servers, tested locally** (2026-12-25, macOS arm64): a fresh
  `laravel/laravel` application with laravel/octane 2.28.0, run with
  `php artisan octane:start --workers=1` on 127.0.0.1, more than 1000
  requests per run, with a loopback receiver and the default settings
  (`close_timeout` 0.5 s, `traces_sample_rate` 0, so errors only). All 19
  checks passed on each of: RoadRunner 3.5.1 with Laravel 13.49.0,
  RoadRunner 3.5.1 with Laravel 12.78.0, FrankenPHP 1.14.3 with Laravel
  13.49.0. The checks covered delivery while the worker runs, one event per
  error with `data.source` `http`, no duplicates, no tag, user or
  breadcrumb leak across 1000 tagged requests (1120 in total), no leak
  from a `RequestReceived` listener that a provider registers in
  `register()` and that changes the scope on the worker's first request,
  `diagnostics()`, the send at
  `octane:stop`, worker recycling with `--max-requests`, a dead receiver,
  `BUGCAPSULE_ENABLED=false`, `composer remove`, unchanged host responses,
  fake-secret canaries and the shared event contract. This is the
  **Experimental (local)** level of
  [support-matrix.md](support-matrix.md), not a stable support claim.
  The first-request listener check fails on the build before the
  worker-scope fix described under [Concurrency](#concurrency) and passes
  on the current one.
* **Not run:** FrankenPHP with Laravel 12; request transactions on a real
  server (`traces_sample_rate` stayed 0); more than one worker; a worker
  killed with SIGKILL.
* **Swoole and OpenSwoole: not tested.** No Swoole extension was available.
  Tasks, ticks and coroutines (Swoole only) ran only in the in-process
  tests above.

Other Laravel, Octane and PHP versions were not run.

## Install

Nothing extra. When `laravel/octane` 2.24 or later is installed and the
application runs under Octane, the package's service provider registers
its Octane listeners by itself. Without Octane installed nothing changes:
the listeners are not registered, and the package never loads an Octane
class.

**Octane 2.24 or later is required.** Version 2.24.0 is the first with the
`OperationReleased` event the package sends on. `composer.json` declares
`"conflict": {"laravel/octane": "<2.24"}`, so Composer refuses an older
Octane; upgrade Octane, or stay on the previous package version. If an
older Octane is present anyway (for example a forced install), the
package does not handle it: `diagnostics()['octane']['available']` is
`false` and the generic behaviour applies (tested).

Install the package as described in the README ([Install](../README.md#install)),
then start Octane as usual (`php artisan octane:start`).

Two Octane points worth knowing (Octane 2.28.0, from its source; both
are Octane behaviour, not the package's):

* **Server binary.** When `octane:start` (or `octane:install`) cannot find
  the RoadRunner or FrankenPHP binary, it asks whether to download one,
  and the default answer is yes. In a non-interactive run that means it
  downloads one by itself. Install the binary yourself from the server's
  official release, check its checksum, and put it where Octane looks
  (the application's base path, for example `./rr` or `./frankenphp`).
* **FrankenPHP listens on every interface.** Without `--https`, Octane
  gives Caddy the address `http://:<port>`, so `--host` does not limit it.
  For a local test, use your own Caddyfile (a copy of Octane's stub,
  `vendor/laravel/octane/src/Commands/stubs/Caddyfile`, with
  `bind 127.0.0.1` as the first line inside the site block) and pass it with
  `--caddyfile`. RoadRunner binds to `--host` (default `127.0.0.1`).

## Configuration

| Variable | Config key | Default | Meaning |
|---|---|---|---|
| `BUGCAPSULE_OCTANE` | `octane.enabled` | `true` | `false`, `0`, `off` or `no`: the package does not register its Octane listeners, so there is also no per-request scope reset (the behaviour of the version before Octane support, see [Turn it off](#turn-it-off-or-remove-it)). `true`, `1`, `on`, `yes` or an empty value keep it on |

* **Any other value** (for example `maybe` or `2`) keeps it **on**, with
  the warning `octane.enabled must be a boolean; using true` in
  `diagnostics()['warnings']`. This is different from `BUGCAPSULE_ENABLED`,
  where an unknown value turns the whole package off.
* In a published `config/bugcapsule.php`, the shorthand `'octane' => false`
  also works. A config file published **before** this key existed has no
  `octane` key; that means on.
* The variable is read only in the config file, so
  `php artisan config:cache` keeps it (see the README,
  [Config cache](../README.md#config-cache)).
* Workers read the config when they boot. After a change, run
  `php artisan config:cache` again if you cache the config, then
  `php artisan octane:reload` (or restart Octane).
* The other settings are the same as without Octane. `close_timeout`
  (default 0.5 s) is the most important one here: it bounds every send a
  worker makes.

## Minimal example

Local only: a loopback receiver and a made-up key. Nothing leaves your
machine.

1. Start the core's example receiver, from your project:

   ```sh
   php -S 127.0.0.1:8787 vendor/bugcapsule/sdk/examples/local-receiver.php
   ```

2. Add synthetic settings to your local, untracked `.env`
   ([examples/env.example](../examples/env.example)):

   ```sh
   BUGCAPSULE_INGEST_KEY=bc_test_synthetic_0001
   BUGCAPSULE_SERVICE=checkout
   BUGCAPSULE_URL=http://127.0.0.1:8787
   BUGCAPSULE_OCTANE=true
   ```

3. Add the demo routes from
   [examples/routes-octane.php](../examples/routes-octane.php) to
   `routes/web.php`. They are for a local test only: one route throws, one
   shows `diagnostics()['octane']`.

4. Start Octane with one worker and call the routes:

   ```sh
   php artisan config:clear
   php artisan octane:start --server=roadrunner --host=127.0.0.1 --port=8000 --workers=1
   ```

   For FrankenPHP use `--server=frankenphp` and add
   `--caddyfile=<your Caddyfile with bind 127.0.0.1>` (see
   [Install](#install)).

   ```sh
   curl -s http://127.0.0.1:8000/bugcapsule-octane/status
   curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/bugcapsule-octane/boom
   ```

Expected: the status route prints `"worker":true` and `"active":true` (see
[Check that it works](#check-that-it-works)); the boom route answers
`500`, and right after it the receiver prints a line like
`[local-receiver] items=... types=... eventIds=...`, while the worker is
still running.

This exact sequence (the core's example receiver and these demo routes)
was not run. The real-server tests above used the same setup otherwise:
one worker on 127.0.0.1, a loopback receiver, `octane:start` with
`--server`, `--host=127.0.0.1` and `--workers=1`, a verified server
binary, and for FrankenPHP a Caddyfile with `bind 127.0.0.1`. There an
error event arrived 0.001-0.002 s after the response.

Remove the demo routes and the `.env` lines afterwards. For BugCapsule
itself, leave out `BUGCAPSULE_URL` and read the real ingest key from your
secret store.

## Lifecycle per Octane event

Octane runs one long-lived worker per process (or thread). For each
request it clones the application, dispatches `RequestReceived`, handles
the request, hands the response to the server, terminates the kernel,
flushes the clone, and then, after the server has let go of the request,
dispatches `OperationReleased` (RoadRunner, FrankenPHP and Swoole worker
scripts of Octane 2.24 and later all do this; checked in the 2.28.0
source). The package listens
to these events:

| Octane event | What the package does |
|---|---|
| provider boot inside the worker | Saves a copy of the worker's base scope (no operation can run yet) |
| `WorkerStarting` | Marks the process as an Octane worker. After the `WorkerStarting` listeners registered while providers booted, saves the copy again. What you set at boot or in those listeners is the worker's base scope and stays on every event |
| `RequestReceived`, `TaskReceived`, `TickReceived` | Starts an operation. Leftovers of a request that ended abnormally (request depth, an open request transaction, which ends `cancelled`) are reset and counted in `diagnostics()['octane']['recovered']`. Takes a copy of the base scope here only as a fallback (see [Concurrency](#concurrency)) |
| inside the HTTP kernel | As without Octane: the global middleware records one `http.server` transaction and gives the request its own scope |
| `OperationReleased` | Ends the operation: puts the worker's base scope back (tags, user, contexts and breadcrumbs set anywhere during the operation are removed), then sends what is queued, within one `close_timeout` |
| `WorkerErrorOccurred` | No listener of the package. Octane's default `ReportException` listener passes the error to Laravel's exception handler; the package captures it there, once |
| `WorkerStopping` | Sends what is left once, within one `close_timeout`, and closes the package's client; a client your application created is flushed, not closed (see [Worker shutdown](#worker-shutdown)) |

The generic **terminate flush is off** in an Octane worker: the package
does not send inside `Kernel::terminate()`, so nothing is sent twice and
the kernel's terminating phase is not slowed down by a send.
`diagnostics()['flushOnTerminate']` is `false` there. An explicit
`setFlushOnTerminate(true)` still wins.

## Errors and tracing

* Each event's `mechanism.data.source` says where it came from:

  | Operation | `data.source` | `mechanism.type` |
  |---|---|---|
  | HTTP request (also errors outside the middleware: `RequestReceived` listeners, terminating callbacks, errors while sending the response) | `http` | `middleware` |
  | Swoole task (`TaskReceived`) | `task` | `job` |
  | Swoole tick (`TickReceived`) | `tick` | `job` |

  These are the existing mechanism types of the shared event contract;
  only `data.source` has new values.
* Laravel alone decides what is reported, as without Octane: `dontReport`,
  `reportable()` callbacks that stop reporting and so on are honoured.
* The same exception object reported twice in one request (for example a
  manual `BugCapsule::captureException($e)` and then Laravel's report)
  counts once. An exception handler that Octane flushes per request
  (`octane.flush` containing the exception handler) still reports each
  error once (tested).
* **An exception thrown while a streamed response is being sent** (for
  example inside a `StreamedResponse` callback) happens after the request
  middleware has closed the request's scope. Octane's own
  `WorkerErrorOccurred` listener reports it, and the package captures it
  **once** with `data.source` `http`, but **without the request's tags and
  trace context**: it is not linked to the request's transaction (seen on
  RoadRunner and FrankenPHP, and tested in-process). When traces are
  sampled, the request's transaction was already finished when the
  response was returned: it is recorded as `ok` with
  `http.response.status_code` 200, and its duration ends before the body
  is streamed (tested in-process; transactions were not run on a real
  server). The client may see an error response, or, on a real server
  that already sent the 200 headers, a cut-off body. See
  [Limitations](#limitations).
* **One transaction per request**, as without Octane, when
  `BUGCAPSULE_TRACES_SAMPLE_RATE` is above 0. A sub-request inside a
  request is not a new transaction.
* **Routes registered with `Octane::route()`** do not go through Laravel's
  HTTP kernel (from the source), so they get **no transaction**. Their
  errors are reported through Octane's `WorkerErrorOccurred` with
  `data.source` `http`, and the scope is reset after them as for any
  request (*not tested* with `Octane::route()`).
* Tasks and ticks get no transaction.

## Privacy

Octane changes nothing in what is collected. The rules in the README,
[What it never collects](../README.md#what-it-never-collects), apply
unchanged: no request or response bodies, query string, raw path, cookies,
session, headers (other than `traceparent` on trusted routes), IP address,
user agent or exception messages. The package's Octane listeners read no
request data at all.

Tested in-process: a fake secret in the query string, in `Authorization`,
`X-Api-Key` and `Cookie` headers, in a form body, in the environment, in a
task's exception message and in an untrusted `traceparent` did not appear
in any sent payload or in `diagnostics()`.

## Concurrency

* **One operation at a time per worker.** Each Octane worker handles one
  request, task or tick at a time; Octane starts Swoole with
  `enable_coroutine` off (from the source). The package relies on this.
* Between operations the worker's base scope is restored, so tags, user
  and context from one request never reach the next (tested in-process:
  1000 interleaved requests and tasks in one worker; on RoadRunner and
  FrankenPHP: 1000 tagged requests, 1120 in total, on one worker, 0
  leaks).
* **The base scope** is copied when the package's provider boots inside
  the worker and again after the `WorkerStarting` listeners registered
  while providers booted, so before any request, task or tick runs.
  Anything set at boot or in those listeners is **worker-wide by design**
  and is on every event of that worker. Anything set during an operation,
  including by `RequestReceived` listeners that run before the package's
  own listener, is removed afterwards (tested in-process).
* A `WorkerStarting` listener registered **after** the application has
  booted (for example from a `booted()` callback) runs after the package
  has taken its copy. What it sets reaches only the worker's first
  request and is removed from the second request on. Put worker-wide
  scope changes in a provider's `boot()` method or in a `WorkerStarting`
  listener registered while providers boot.
* **Exception:** if your application replaces the client after boot
  (`BugCapsule::init()` called later), the copy is taken again at the start
  of the next operation, inside the package's `RequestReceived` listener.
  `RequestReceived` listeners that run before it on that operation can
  then still put their tags, user or breadcrumbs into the copy, and so
  into every later event of that worker.
* **Coroutines inside a request** (Swoole or OpenSwoole coroutines, or
  `enable_coroutine` turned on) are **not supported and not tested**:
  operations would share one scope.
* Each worker has its own client and its own in-memory queue. Events of
  one worker are never sent by another.

## Worker shutdown

`WorkerStopping` is dispatched when a worker stops: `octane:stop`,
`octane:reload`, a worker recycled after `--max-requests` (Octane's default
is 500), or a worker restart.

* The package sends what is left **once**, within one `close_timeout`, and
  closes its client. The core's shutdown hook then has nothing left to
  send, so there is **no second budget** (tested in-process: about 0.30 s
  with `close_timeout` 0.3 and a hanging receiver, 0 s afterwards in the
  shutdown hook). On RoadRunner and FrankenPHP an error reported just
  before `octane:stop` was delivered exactly once, and a worker recycled
  by `--max-requests=3` delivered its events before it was replaced.
* A client your application created itself
  ([Your own client](../README.md#your-own-client)) is flushed once and not
  closed. Because it stays open, the core's shutdown hook tries again at
  process exit and takes between 0 and 1 × `close_timeout`, depending on
  the core's retry backoff for the events still queued. So with an
  unreachable receiver a stop takes up to **2 × `close_timeout`** in
  total (measured in-process with
  `close_timeout` 0.5 and a receiver that never answers: 0.502 s at
  `WorkerStopping` plus 0.502 s in the shutdown hook). The package's own
  client took 0.503 s in the same test, and 0 s in the hook.
* Events that are not sent within that budget are lost. Nothing is written
  to disk.
* A worker killed with SIGKILL, by the out-of-memory killer or by a server
  timeout sends nothing: the events it still held are lost.

## When BugCapsule is down or slow

Sending starts only after the server has the response. But the
**worker** is busy while it sends, and cannot take the next request during
that time; with one worker, the next request waits (in the measurements
below, one request took up to about 0.5 s on the client side).

* **After a failed send** (nothing sent, events left), the worker holds
  back new sends until the retry interval (**10 s** by default) has
  passed. So an unreachable receiver costs at most about one
  `close_timeout` per worker per 10 s, not one per request. Skipped
  attempts are counted in `diagnostics()['octane']['flushesSkipped']`.
* Measured in-process (Octane's `Worker`, a loopback socket that accepts
  connections and never answers, `close_timeout` 0.3, 10 failing requests
  in a row, PHP 8.4.23, load average about 27): the first request cost the
  worker 0.31 s after the response, the next nine 0.003-0.004 s each,
  0.34 s in total. The version before Octane support took about 0.30 s
  after **every** request (3.05 s in total).
* Measured on real servers (one worker, `close_timeout` 0.5 s, 20
  requests alternating an error and a plain `GET`, wall time per request
  compared with the same run with `BUGCAPSULE_ENABLED=false`, heavily
  loaded shared machine, load average 15-25; the column for the version
  before Octane support is from an earlier run at load average 16-33):

  | Receiver | RoadRunner, Laravel 13 | FrankenPHP, Laravel 13 | RoadRunner, Laravel 12 | `BUGCAPSULE_OCTANE=false` (RoadRunner, Laravel 13) | Version before Octane support (RoadRunner, Laravel 13) |
  |---|---|---|---|---|---|
  | Accepts the connection, never answers | +0.026 s | +0.026 s | +0.027 s | +0.476 s | +0.467 s |
  | Connection refused | +0.023 s | +0.001 s | +0.014 s | +0.210 s | +0.249 s |

  With the hanging receiver exactly one request paid the full
  `close_timeout` (at most about 0.5 s on the client side); the others
  paid nothing until the retry interval came due. Client latency, hanging
  receiver: median 0.002-0.003 s, maximum 0.503-0.505 s; with
  `BUGCAPSULE_OCTANE=false`, median 0.504 s. With a refused connection on
  RoadRunner one request took up to 0.26-0.44 s, the others a few
  milliseconds.
* The interval can be changed with
  `app(BugCapsule\Laravel\Integration::class)->setRetainedRetryInterval($seconds)`
  (1 to 3600 s), for example in a service provider's `boot()` method.
* **Events kept during an outage** stay in the worker's memory and go out
  with the first send after the interval once BugCapsule is reachable
  again. The core's limits apply: at most 5 attempts and 120 s per event,
  and a queue of at most 500 items or 5 MiB; see
  [lifecycle.md](lifecycle.md#retry-and-recovery). They are lost if the
  worker is killed, and any not sent within the stop budget are lost at
  [worker shutdown](#worker-shutdown).
* A send cut off at `close_timeout` may have reached BugCapsule; the core
  resends it with the **same eventId** (at-least-once).

## Performance

**Delivery on real servers:** with a loopback receiver, an error event
arrived 0.001-0.002 s after the client got the response (RoadRunner 3.5.1
on Laravel 13.49.0 and 12.78.0, FrankenPHP 1.14.3 on Laravel 13.49.0, one
worker, load average 15-25). These are loopback timings on a loaded machine, not a
latency guarantee for a real network.

Worker time per request, measured in-process only, with an **in-memory**
receiver:

| Condition | With the package | Without |
|---|---|---|
| 1000 × `GET /ok` after 50 warm-up requests, `traces_sample_rate` 1 (a transaction sent per request), worker time per request | p50 0.59 ms, p95 0.81 ms, p99 1.13 ms | p50 0.34 ms, p95 0.50 ms, p99 0.63 ms |

Conditions: Octane's `Worker` with a fake server client, Laravel 13.49.0,
laravel/octane 2.28.0, PHP 8.4.23 static CLI build on macOS arm64, load
average about 28, one run.

Not measured: a send over a real network to BugCapsule, request
throughput on real servers, Swoole, OpenSwoole, OPcache. With a real
receiver, every request
that has something to send (an error, or a sampled transaction) keeps the
worker busy for the time of that send after the response, at most
`close_timeout`. Keep `traces_sample_rate` low on busy workers.

## Troubleshooting

Start with the status in a request served by Octane (see
[Check that it works](#check-that-it-works)). `php artisan tinker` does
not run inside an Octane worker, so there `worker` is always `false`.

`diagnostics()['octane']`:

| Field | Meaning |
|---|---|
| `enabled` | `octane.enabled` from the config |
| `available` | `laravel/octane` can be loaded |
| `active` | the package is active and its Octane listeners are registered |
| `worker` | this process is an Octane worker |
| `operation` | `request`, `task` or `tick` while one runs, else `null` |
| `operations` | operations started in this worker |
| `recovered` | operations that found leftovers of an aborted request and reset them |
| `flushesSkipped` | sends held back after a failed send (see [above](#when-bugcapsule-is-down-or-slow)) |

All counters, including the core's `client.counters`, are **per worker
process**. A status request shows only the worker that served it, and the
counters start again at 0 when a worker is replaced: after
`--max-requests`, `octane:reload`, or (seen with RoadRunner) after a
request was aborted. With several workers, call the status route a few
times.

**Events arrive only when the worker stops.**

* `enabled` is `false` (`BUGCAPSULE_OCTANE=false`) or `active` is
  `false`: the Octane listeners are not used. Under FrankenPHP the generic
  rule then sends nothing per request (its SAPI is not `cli`), so events
  wait for the worker to exit. Remove the opt-out and reload the workers.
* `flushesSkipped` keeps rising: BugCapsule is unreachable from the
  worker, and sends are held back between retries. Check
  `client.counters.dropped` and `client.errors` in the diagnostics.
* A cached config holds an old value: `php artisan config:clear` (or
  `config:cache` again), then `php artisan octane:reload`.

**The same error appears twice.** Same eventId twice: one event resent
after a send was cut off (at-least-once). Two different eventIds: two
exception objects, or another reporting package or a custom `report()`
that captures again. See the README,
[Troubleshooting](../README.md#troubleshooting).
RoadRunner was seen to run an aborted request again on a new worker; each
run that throws is its own event.

**`client.counters.dropped.duplicate` is above 0.** Not a double capture
and not a lost event. It counts Laravel reporting the **same exception
object** again, for example `report($e)` followed by rethrowing `$e`, or
`BugCapsule::captureException($e)` followed by Laravel's own report. One
event is still sent for that exception (seen on FrankenPHP: 8 such
repeats from the application's own routes, one event each).

**An error from a streamed response has no request tags and no trace,
and the request's transaction says `ok` / 200.** Expected with this
version: see [Errors and tracing](#errors-and-tracing). The event is still
sent once, with `data.source` `http`.

**Tags from one request appear on later events of the same worker.** Check
whether your application calls `BugCapsule::init()` after boot (then
`clientSource` is `application`): in that case `RequestReceived` listeners
that run before the package's can leak into the worker's base scope (see
[Concurrency](#concurrency)). Create the client before the package boots
(in a service provider's `register()`), or set the scope inside the
request instead of in a `RequestReceived` listener.

**Do not put `bugcapsule` or `BugCapsule\Laravel\Integration` in
`octane.flush`.** Octane would build a new integration, and with it a new
client, for every request: per-worker state, the bounded send and the
scope restore would no longer work (*not guarded by the package*). Adding
it to `octane.warm` is not needed: the provider resolves it when the
worker boots.

**Your own client.** If your application calls `BugCapsule::init()` itself,
the package uses that client (`clientSource: application`). From the
source: scope restore and the bounded send use it as well. At worker stop
it is flushed once and not closed (tested), so a stop can take up to two
`close_timeout`s while BugCapsule is unreachable (see
[Worker shutdown](#worker-shutdown)). If your code replaces the client
after boot, the base scope is copied again from the new client at the
next operation (see the exception under [Concurrency](#concurrency)).

**Worker errors are not reported.** Octane's default `ReportException`
listener for `WorkerErrorOccurred` (in `config/octane.php`) passes worker
errors to Laravel's exception handler. Without it, those errors never
reach the package.

**Tags set in a request disappear.** By design: anything set during an
operation is removed after it, also scope changes meant to be global. Set
worker-wide tags at boot (a service provider) or in a `WorkerStarting`
listener registered while providers boot.

## Check that it works

1. With the demo routes from [the example](#minimal-example), call the
   status route through Octane. Expected values:

   ```json
   {"enabled":true,"available":true,"active":true,"worker":true,"operation":"request","operations":1,"recovered":0,"flushesSkipped":0,"flushOnTerminate":false}
   ```

   `operations` grows with each request on that worker (with several
   workers, each counts its own). `operation` is `request` because the
   route itself runs inside a request. `flushOnTerminate` (a top-level
   diagnostics key, added by the demo route) is `false` because the
   generic terminate send is off.
2. Call the boom route. The receiver (or your BugCapsule project) gets one
   error event with `data.source` `http` shortly after the response, while
   the worker keeps running (not only when it stops).
3. Call the tagged route, then the boom route: the error event of the
   second request does not carry the first request's tag.
4. Run `php artisan octane:stop`: anything still queued is sent once.

Never leave a diagnostics route in production. `diagnostics()` contains no
ingest key or URL, but it describes your setup.

## Turn it off or remove it

* **`BUGCAPSULE_OCTANE=false`**: the package stays on, but registers no
  Octane listeners. Workers then behave as with the version before Octane
  support: sending inside the kernel's terminate phase under RoadRunner
  and Swoole, so an unreachable BugCapsule costs about one `close_timeout`
  on **every** request with an event (measured on RoadRunner, Laravel 13,
  `close_timeout` 0.5: +0.476 s per request with a hanging receiver,
  +0.210 s with a refused connection); nothing sent while the worker runs
  under FrankenPHP (events only when the worker stops); and **no
  per-request scope reset**: scope changes made outside the request
  middleware (for example in `RequestReceived` listeners or terminating
  callbacks) stay on the worker and leak into later events. Measured on
  RoadRunner: a listener that tagged the worker's first request leaked
  its tag, user and breadcrumb into all 5 later events checked. Use it
  only as a short-term rollback switch.
* **`BUGCAPSULE_ENABLED=false`**: the package is off entirely; nothing is
  captured or sent.
* **Remove the package:** see the README, [Uninstall](../README.md#uninstall).

After any of these: `php artisan config:cache` if you cache the config,
then `php artisan octane:reload`.

## Upgrade and rollback

* **From the version before Octane support.** That version said to turn
  the package off under Octane. If your application has laravel/octane
  older than 2.24, upgrade Octane first: Composer refuses this package
  version next to it. After the upgrade, remove
  `BUGCAPSULE_ENABLED=false` from your Octane environment if you set it
  only for Octane, run `php artisan config:cache` if you cache the config,
  and reload the workers. A published `config/bugcapsule.php` needs no
  change (a missing `octane` key means on); to control it from the
  environment, add:

  ```php
  'octane' => [
      'enabled' => env('BUGCAPSULE_OCTANE', true),
  ],
  ```

* The public API only gains things (`diagnostics()['octane']`, new methods
  on `Integration`); existing keys and behaviour outside Octane workers are
  unchanged. No schema or data change is involved.
* **Rollback:** first `BUGCAPSULE_OCTANE=false` (see above) or
  `BUGCAPSULE_ENABLED=false`, then reload the workers. To go back to the
  previous package version, follow the README,
  [Rollback](../README.md#rollback), and keep `BUGCAPSULE_ENABLED=false`
  under Octane, because that version does not support it.

## Limitations

* **Servers:** tested locally on RoadRunner 3.5.1 (Laravel 13 and 12) and
  FrankenPHP 1.14.3 (Laravel 13 only), one worker each, at the
  Experimental (local) level. FrankenPHP with Laravel 12, more than one
  worker, and request transactions on a real server were not run. Swoole
  and OpenSwoole were not tested at all.
* **Errors while a streamed response is sent** are captured once, but
  without the request's tags and trace context, so they are not linked to
  the request's transaction, and that transaction is recorded `ok` with
  status code 200 and a duration that ends before the body is streamed
  (see [Errors and tracing](#errors-and-tracing)).
* **Worker scope after `BugCapsule::init()` later than boot:** early
  `RequestReceived` listeners can leak into the base scope (see
  [Concurrency](#concurrency)).
* **Worker stop with your own client** can take up to two
  `close_timeout`s while BugCapsule is unreachable.
* **Octane before 2.24** is not supported (Composer conflict; not handled
  at run time).
* **Scope restore** copies the core `Scope` object's properties back after
  each operation. It depends on the internal shape of the core's `Scope`
  class (plain properties) and is checked for the core version used here
  (0.1.0-dev). It is skipped when the app replaced the client or left a
  scope open in the middle of the stack.
* **`Octane::route()`** routes get no transaction (see
  [Errors and tracing](#errors-and-tracing)).
* **Coroutines** within one worker are not supported (see
  [Concurrency](#concurrency)).
* Events are kept in memory only; a killed worker loses them.

## Changelog

See [CHANGELOG.md](../CHANGELOG.md).

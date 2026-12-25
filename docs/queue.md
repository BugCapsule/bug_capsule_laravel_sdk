# Queues: job attempts and traces with `bugcapsule/laravel`

Checked: **2026-12-25**. Package status: **experimental, local only, not
published.** Statements marked *not tested* come from reading the Laravel
source, not from a run.

The package's queue support has two parts:

* **Worker side** (`php artisan queue:work`): every job runs in its own
  scope, and each delivery attempt is one `queue.process` transaction with
  the job's class name, connection, queue, attempt number, max tries and
  outcome. Errors that Laravel reports during the attempt are linked to it.
* **Producer side**: a job dispatched while a trace is active gets the W3C
  `traceparent` (and nothing else) under its own payload key, so the
  worker continues the same trace.

The base per-job scope and send rules are described in the README,
[Queue workers](../README.md#queue-workers), and in
[lifecycle.md](lifecycle.md#queue-workers).

## Contents

* [Tested versions](#tested-versions)
* [Install and enable](#install-and-enable)
* [Configuration](#configuration)
* [Minimal example](#minimal-example)
* [One attempt, step by step](#one-attempt-step-by-step)
* [Outcomes](#outcomes)
* [Errors and traces](#errors-and-traces)
* [Producer to worker propagation](#producer-to-worker-propagation)
* [Sync, deferred and background drivers](#sync-deferred-and-background-drivers)
* [Privacy: what is read and what is sent](#privacy-what-is-read-and-what-is-sent)
* [Concurrency](#concurrency)
* [Shutdown, SIGTERM, timeouts and kills](#shutdown-sigterm-timeouts-and-kills)
* [BugCapsule down or slow](#bugcapsule-down-or-slow)
* [Performance](#performance)
* [Troubleshooting](#troubleshooting)
* [Verify it](#verify-it)
* [Disable, remove, roll back](#disable-remove-roll-back)
* [Horizon](#horizon)
* [Upgrade](#upgrade)
* [Not covered](#not-covered)
* [Changelog](#changelog)

## Tested versions

| | Tested (local, experimental) |
|---|---|
| Laravel | laravel/framework 13.49.0 (orchestra/testbench 11.5.1) and 12.78.0 (orchestra/testbench 10.15.1), package tests |
| PHP | 8.4.23 CLI, with the `pcntl` and `posix` extensions |
| Queue driver | `database` (SQLite in memory for in-process tests; a SQLite file shared by separate producer and worker processes) |
| Worker | `queue:work` (in process and as child processes; `--stop-when-empty`, `--timeout`, SIGTERM, two workers at once) |

Real applications: fresh `laravel/laravel` applications (skeleton 13.11.0
with laravel/framework 13.49.0, and 12.12.2 with 12.78.0) installed this
package from its built archive and ran the queue scenarios (success,
failure, retry, release, dead letter, timeout, SIGTERM, two workers,
propagation, malformed keys, receiver offline or hanging, switches off,
removal) against runs without the package. The
[Minimal example](#minimal-example) below was followed as written on both.

Horizon (`horizon:work`, Horizon's Redis queue) is covered separately in
[horizon.md](horizon.md#tested-versions). Not tested: other drivers (SQS,
Beanstalkd; Redis only through Horizon), `queue:listen`, PHP versions
other than 8.4.23. See [support-matrix.md](support-matrix.md).

## Install and enable

Nothing extra to install: queue support is part of `bugcapsule/laravel`
(see the README, [Install](../README.md#install)). It is on by default when
the package is active (an ingest key and a service are set). Restart your
workers after installing or changing the config: a running worker keeps
the code and config it started with.

```sh
php artisan queue:restart
```

## Configuration

| Config key | Variable | Default | Meaning |
|---|---|---|---|
| `queue.enabled` | none (published config only) | `true` | `false`: no worker wrapper, no attempt transactions, no payload key. Laravel's queue behaves as without the package |
| `queue.tracing` | `BUGCAPSULE_QUEUE_TRACING` | `true` | One `queue.process` transaction per delivery attempt, and the job tags on events. `false`: the base per-job scope and send only |
| `queue.propagate` | `BUGCAPSULE_QUEUE_PROPAGATE` | `true` | Producers add `traceparent` under the payload key `bugcapsule`; workers continue it. `false`: no key is written, and a key found in a job is ignored (a new trace starts) |
| `traces_sample_rate` | `BUGCAPSULE_TRACES_SAMPLE_RATE` | `0` | Share of transactions sent, for requests and job attempts alike. With 0 no transaction is sent, but errors still carry the attempt's trace ids |
| `close_timeout` | `BUGCAPSULE_CLOSE_TIMEOUT` | `0.5` | Seconds the worker may spend sending after a job (see [BugCapsule down or slow](#bugcapsule-down-or-slow)) |

`queue.tracing` and `queue.propagate` accept `true`, `false`, `1`, `0`,
`on`, `off`, `yes`, `no`; an empty value means the default. Any other
value falls back to `true` with the warning
`queue.tracing must be a boolean; using true` (or `queue.propagate ...`) in
`diagnostics()['warnings']`; the value itself is never repeated.

`queue.tracing` needs `queue.enabled`. `queue.propagate` needs
`queue.enabled` too; it works on the producer side without a worker (for
example in a web process). Both are read once per process: run
`php artisan config:cache` again if you cache the config, and restart the
workers.

## Minimal example

A job, a route that dispatches it inside a request (so a trace is
active), and a worker. Synthetic values; the receiver is a local one, as in
the README [Quickstart](../README.md#quickstart-one-error-to-a-local-receiver).

```php
<?php
// app/Jobs/SendReceipt.php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendReceipt implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $orderId)
    {
    }

    public function handle(): void
    {
        // your work; an exception here is reported once, linked to this attempt
    }
}
```

Append to the end of `routes/web.php` (the file already imports
`Illuminate\Support\Facades\Route`):

```php
use App\Jobs\SendReceipt;

Route::post('/orders/{id}/receipt', function (int $id) {
    SendReceipt::dispatch($id);

    return response()->noContent();
});
```

Routes in `routes/web.php` check a CSRF token, so the `curl` call below
would get HTTP 419 and dispatch nothing. For this example, exclude the
route in `bootstrap/app.php` (a real form or SPA sends the token instead):

```php
// bootstrap/app.php, inside ->withMiddleware(function (Middleware $middleware): void { ... })

// Laravel 13:
$middleware->preventRequestForgery(except: ['orders/*']);

// Laravel 12:
$middleware->validateCsrfTokens(except: ['orders/*']);
```

```sh
# .env (synthetic values)
BUGCAPSULE_INGEST_KEY=bc_test_synthetic_0001
BUGCAPSULE_SERVICE=shop
BUGCAPSULE_URL=http://127.0.0.1:8787
BUGCAPSULE_TRACES_SAMPLE_RATE=1
QUEUE_CONNECTION=database

php artisan make:queue-table   # only if your app has no jobs table migration yet
php artisan migrate
php artisan serve &
curl -X POST http://127.0.0.1:8000/orders/7/receipt
php artisan queue:work --stop-when-empty
```

`curl` prints nothing (HTTP 204), and the worker prints
`App\Jobs\SendReceipt ... RUNNING` and then `App\Jobs\SendReceipt ... DONE`
(separate lines when the output is not a terminal; in a terminal Laravel
rewrites the `RUNNING` line into the `DONE` line), then
`Worker STOPPED Queue empty`. The receiver then gets:

* a transaction `migrate` (op `cli`): every artisan command sends one
  with a sample rate above 0 (see [artisan.md](artisan.md));
* the request transaction `POST /orders/{id}/receipt` with one
  `queue.publish` span (and database spans for the session and the job
  row insert);
* a transaction `App\Jobs\SendReceipt` (op `queue.process`,
  `queue.outcome` `ok`) in the same trace, whose parent is the
  `queue.publish` span. Its spans are the database driver's own queries
  (`TRANSACTION`, `SELECT`, `DELETE`).

## One attempt, step by step

Under `queue:work`, with Laravel's own `Illuminate\Queue\Worker`, the
package's `IsolatingWorker` wraps Laravel's `Worker::runJob()` (the
`JobProcessing` event, the job, Laravel's failure handling and Laravel's
report of the job's exception):

1. A new isolated scope starts (nothing from earlier jobs).
2. The job's payload is read once for: `displayName`, `data.commandName`,
   `maxTries` and the package's own `bugcapsule` key. The job's queue and
   attempt number come from the job object.
3. With `queue.propagate` on, a valid `traceparent` under `bugcapsule` is
   continued; otherwise a new trace starts.
4. The `queue.process` transaction starts and is the active span while the
   job runs. The scope gets the tags `queue.job`, `queue.connection`,
   `queue.name` and `queue.attempt` (and `queue.max_tries` when known), so
   error events show which job and attempt they came from.
5. Laravel runs the job, releases or fails it, and reports its exception
   (once, linked to this attempt).
6. The transaction gets `queue.outcome` and its status and is finished,
   exactly once, also when the job throws.
7. The scope ends, and new events are sent within one `close_timeout`.

Each attempt is independent: a retried job gets a new transaction (new
span id, attempt number + 1). Nothing from one attempt is visible in the
next; the active span after the attempt is the worker's (none).

The transaction:

| Field | Value |
|---|---|
| `op` | `queue.process` |
| `name` | The job's class name, for example `App\Jobs\SendReceipt`. The payload's `displayName` is used only when it is a namespaced class name (for mail, notifications and queued listeners it names the mailable, notification or listener class). Otherwise `data.commandName` (the class Laravel serialized) is used, else `<queued job>`. A `displayName()` without a namespace separator, such as `alice42` or `Order_123456`, is never used: it may be an id or a name. Nothing is autoloaded to check it. Closures are `Illuminate\Queue\CallQueuedClosure` |
| tags | `queue.connection` (connection name), `queue.name` (queue name), `queue.attempt`, `queue.max_tries` (the job's `$tries`, else the worker's `--tries`, omitted when unlimited), `queue.outcome`, `framework=laravel`, `service.name` |
| status | see [Outcomes](#outcomes) |
| `parentSpanId` | the producer's span when continued, else none |

Transaction tags come only from these values. Tags you set on the scope in
the job go on events, not on the transaction (the core's rule).

## Outcomes

| `queue.outcome` | When | Status |
|---|---|---|
| `ok` | The job ran without an exception (also when it deleted itself) | `ok` |
| `released` | The job released itself (`$this->release()`) without an exception | `ok` |
| `retry` | The job threw and Laravel released it for another attempt | `internal_error` |
| `dead_letter` | Laravel marked the job as failed: it ran out of tries or `maxExceptions`, timed out with `failOnTimeout`, or called `$this->fail()`. Its `failed()` method ran, and Laravel wrote the `failed_jobs` row when a failed-job store is configured | `internal_error` |
| `failed` | The job threw but was neither released nor marked failed (for example it was already deleted) | `internal_error` |
| `timeout` | Laravel's worker timeout fired (`JobTimedOut`). The transaction ends at that moment, before Laravel stops the worker | `deadline_exceeded` |
| `cancelled` | The process ended inside the job without Laravel finishing the attempt (`exit()` in the job, a fatal error). Sent by the core's shutdown hook; after a fatal error the status is `internal_error`. Nothing is sent after SIGKILL | `cancelled` |

A handled exception that the job `report()`s and then completes normally
is an error event linked to the attempt, with outcome `ok`.

`JobRetryRequested` (`php artisan queue:retry`) happens in the command that
re-queues the job, not in a worker; the retried job's next run is a new
attempt as usual. Laravel restarts its attempt count for a retried failed
job (*not tested*).

## Errors and traces

* Every error Laravel reports during an attempt carries that attempt's
  `contexts.trace` (trace id and span id), also when the attempt is not
  sampled (`traces_sample_rate` 0 or the random draw). Two attempts of the
  same job give two events, each linked to its own attempt.
* What gets reported is still decided only by Laravel (`dontReport`,
  `report()` callbacks, throttling): the package adds no capture of its
  own. A worker timeout is not an exception that Laravel reports when it
  kills the worker, so it shows up as the attempt's `timeout` outcome (when
  sampled) and Laravel's failed-job record, not as an error event.
* Sampling is decided per attempt by this process's
  `traces_sample_rate`. The producer's sampled flag does not force it.
* **Database spans:** a sampled attempt also holds one span per query
  run during it, including the database queue driver's own bookkeeping
  queries (`TRANSACTION`, `SELECT` and `DELETE` that remove the job row,
  `INSERT` on a release or failure), by statement keyword only. Off with
  `BUGCAPSULE_DATABASE_ENABLED=false`. See
  [database.md](database.md#queue-workers).
* **A job that opens its own transaction** (`BugCapsule::startJob()` /
  `startTransaction()`) sends two transactions, in separate traces: its
  own, to which its queries attach, and the attempt, which then holds only
  the driver's queries. An error that escapes the job's transaction is
  linked to the attempt; errors the job reports or captures while its
  transaction is open are linked to its own. To get one: remove the job's
  own transaction (the attempt records its queries), or set
  `BUGCAPSULE_QUEUE_TRACING=false` (an error that escapes the job's
  transaction is then sent without a trace or attempt tags). See
  [database.md](database.md#your-own-transaction-in-a-job-or-command).

## Producer to worker propagation

**When the key is written.** Laravel calls the package's
`Queue::createPayloadUsing()` callback for every payload it builds. The
package adds a key only when all of these hold:

* the package is active, `queue.enabled` and `queue.propagate` are on;
* a span is active in the dispatching code: an HTTP request transaction,
  a job attempt (a job dispatched from a job), or a transaction you
  started yourself with `BugCapsule::startTransaction()`;
* the connection's driver is not `sync`, `deferred` or `background`;
* the payload has no `bugcapsule` key yet. A key written by your own
  payload callback is always left alone, whatever the order of the
  callbacks:
  * callbacks registered before the application finished booting (in a
    service provider's `register()` or `boot()`, for example
    `AppServiceProvider::boot()`) run before the package's, which is
    added once every provider booted. The package then writes nothing,
    makes no `queue.publish` span and counts the payload in
    `diagnostics()['queueCounters']['skippedExisting']`;
  * a callback registered later, at runtime, runs after the package's and
    replaces its value. When the dispatching transaction is sampled, the
    package sees that when Laravel fires `JobQueued` and counts the
    payload in `overwritten` instead of `propagated`; its `queue.publish`
    span stays in the producer's trace with no worker transaction under
    it. When the dispatching transaction is not sampled there is no span
    to check, so the payload stays counted in `propagated` and
    `overwritten` stays 0, although the app's value was kept.

Jobs dispatched while service providers are still booting (in a
provider's `register()` or `boot()`) get no key: the package adds its
payload callback once every provider booted. Such jobs are queued and run
exactly as without the package. In practice no request or job span is
active at that point anyway.

In artisan commands and the scheduler the package's command transaction
([artisan.md](artisan.md)) is not the active span, so jobs they dispatch
get no key unless you start a transaction yourself.

**What is written.** Only:

```json
"bugcapsule": {"v": 1, "traceparent": "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01"}
```

No baggage, no tags, no user, no ids of your own, no secrets. The rest of
the payload is exactly what Laravel builds without the package (same keys,
same order; your own payload callbacks still run). Laravel keeps the key
in the `failed_jobs` row and when it releases the job.

**The producer span.** When the dispatching transaction is sampled, the
package starts a short child span `queue.publish` (description: the job's
class name; data: `messaging.system` `laravel`,
`messaging.destination.name` the queue, `queue.connection`) and writes its
id into `traceparent`. The span ends when Laravel's `JobQueued` event for
that payload fires (after the write to the queue; for after-commit jobs,
after the commit). Batches on the `database` driver are written in one
bulk insert that fires no `JobQueued`; their spans end on Laravel's
`BatchDispatched` event, status `ok`. Other bulk pushes without either
event (`Queue::bulk()` on the `database` driver outside a batch) and
after-commit jobs whose database transaction is rolled back (not tested)
leave the span open until the dispatching transaction ends; it is then
reported `cancelled`.
When the dispatching transaction is not sampled, no
span is made and the active span's own `traceparent` (flag `00`) is
written, so errors in the job are still linked.

**On the worker.** The value is checked with the core's strict W3C rules
(`continueTrace()`): lowercase hex, no all-zero ids, version `ff` refused,
exactly one value, at most 512 characters, and the package's own envelope
(`v` = 1, `traceparent` a string). Anything else (malformed, zero ids, a
list, a comma-joined value, another version, a value written by someone
else) starts a **new trace** and is counted in
`client.tracing.counters.restarted` and `queueCounters.restarted`. The job
itself always runs normally.

**Every attempt has the same parent.** Retries and releases reuse the
payload, so attempt 2 continues the same producer span as attempt 1.

**Chains and batches.** The next job of a chain is dispatched from inside
the previous job's attempt, so it continues that attempt's trace. Batch
jobs dispatched together each get their own `queue.publish` span (all
ended at `BatchDispatched`) as parent. Batch
`then` / `catch` / `finally` callbacks run inside the attempt that
completes the batch.

**Limits.**

* The core supports a parent, not span links. A job that runs long after
  it was dispatched (delayed jobs, a long backlog, `queue:retry` days
  later) still appears as a child in the producer's trace.
* Continuing a trace only links traces: it never grants access, selects a
  project or forces sampling. Writing to your queue already means running
  code in your workers, so the package continues the key without a
  separate trust setting; turn `queue.propagate` off on workers that
  consume from producers you do not control.
* Old workers (without the package, or an older version) ignore the key;
  Laravel ignores unknown payload keys. Producers and workers can be
  upgraded in any order.

## Sync, deferred and background drivers

These drivers run the job without a worker: `sync` at once in the
dispatching code, `deferred` after the response in the same process,
`background` in a separate process started by Laravel's concurrency
support. The package writes no payload key for them and makes no
`queue.process` transaction. A `sync` job is part of the caller's work:
its errors and spans belong to the caller's transaction (tested), and its
tags stay on the caller's scope. For `deferred` and `background` (*not
tested*) errors are reported as for the code that runs them.

## Privacy: what is read and what is sent

Read from a job: the payload's `displayName` and `data.commandName` (used
only when they are PHP class names), `maxTries`, the package's own
`bugcapsule` key, the queue name and the attempt number. The connection
name comes from the worker. The `displayName` is used only when it is a
namespaced class name (see the `name` row in
[One attempt, step by step](#one-attempt-step-by-step)).

Never read or sent: job properties and constructor arguments, the
serialized command, `data` other than `commandName`, the batch id, a
`displayName()` that is not a namespaced class name, the exception message (the core
sends `[filtered]`), database rows, the `failed_jobs` record.

Tested with fake secrets in a job argument, in a free-text
`displayName()` (including an e-mail address), in the exception message
and in an inbound `bugcapsule` key with extra fields: none of them was in
the sent envelopes, in the written payload key or in `diagnostics()`, in
process and over HTTP to a local receiver.

The job's own payload in your queue (database row, Redis, SQS) still
contains your job's arguments, as without the package. That is Laravel's
data, and the package does not change it.

## Concurrency

Each worker process has its own client, scope and queue of events. Tested:
two `queue:work` processes on one database queue, 28 jobs (24 succeed, 4
fail twice): exactly 32 attempt transactions with 32 distinct span ids, 8
error events, every job run once, the same `failed_jobs` result as without
the package. Within one worker, attempts run one after another; nothing is
shared between them.

## Shutdown, SIGTERM, timeouts and kills

* **SIGTERM, SIGINT, SIGQUIT** (a deploy, Supervisor, `queue:restart`):
  Laravel lets the running job finish, then stops. That attempt ends
  normally and is sent at `WorkerStopping`; the exit code is Laravel's
  (tested with SIGTERM during a 2 s job: same exit code and rows as
  without the package).
* **Worker timeout** (`--timeout` or the job's `$timeout`): Laravel fires
  `JobTimedOut` in its alarm handler. The package ends the attempt there
  (`timeout`, `deadline_exceeded`), then Laravel stops the worker:
  `WorkerStopping` (where the package sends) and then `SIGKILL` of its own
  process. Tested: with a 5 s job and `--timeout=1`, the attempt reached
  the receiver before the kill; exit status, `jobs` and `failed_jobs`
  rows were the same as without the package. Laravel needs `pcntl` for
  timeouts.
* **`exit()` or a fatal error inside a job:** the core's shutdown hook ends
  the attempt as `cancelled` (`internal_error` after a fatal error) and
  sends it within one `close_timeout`.
* **SIGKILL from outside, the out-of-memory killer:** nothing runs, so
  nothing from that attempt is sent.

## BugCapsule down or slow

The worker never waits more than `close_timeout` per send, and the rule of
when to send keeps that cost bounded:

* A **new error event** is sent right after the attempt: at most one
  `close_timeout` per failing job (unchanged from the base support).
* **Transactions alone** (sampled successful attempts) are sent after each
  job only while BugCapsule answers. After a send that delivered nothing,
  they wait for the next new error event, the 10 s retry interval or the
  worker's exit. Measured with a receiver that accepts connections and
  never answers, `close_timeout` 0.5 s, sample rate 1: 10 successful jobs
  took 0.51 s in total (one send attempt), not 5 s; `ok`, `fail`, `ok`
  took 1.01 s (two attempts).
* **Delay after an outage.** Transactions held back this way are sent with
  the next new error event, or at the next retry, which comes when the
  retry interval has passed since the last send: 10 s by default, up to
  3600 s when set with `Integration::setRetainedRetryInterval()`. They are
  late, not lost, while the worker keeps running (measured: 9.99 s after
  recovery with the default interval and no new error).
* **Lost at a timeout kill.** When Laravel kills the worker after a job
  timeout, the package sends at `WorkerStopping` only what is due under
  this rule. The timed-out attempt's transaction is sent when the last
  send delivered something, when a new error event is queued with it, or
  when the retry interval has passed. After a send that delivered nothing
  it is held back like any other transaction. Whatever is not due then
  (held-back transactions, the timed-out attempt included, and events kept
  for retry) is lost: Laravel then sends `SIGKILL` to its own process, so
  the core's shutdown send never runs.
* A full core queue (500 items or 5 MiB) drops transactions before error
  events.

See [lifecycle.md](lifecycle.md#send-timing-and-cost-with-bugcapsule-down-or-hanging)
for the full table and the retry rules.

## Performance

Per attempt: one JSON decode of the job payload (Laravel decodes it
several times anyway), one transaction object, a few tags; one send when
something new is queued. Per dispatch inside a trace: one callback, one
short span when sampled, about 90 bytes more payload. Memory does not grow
per job: 2,200 traced jobs (each dispatched inside its own transaction,
then run) grew the worker's memory by the same amount as without the
package (package test probe, Laravel 13, SQLite in memory). Sampled
transactions are sent over the network; keep `traces_sample_rate` low for
high-volume queues. After a send that delivered nothing, sampled
transactions can wait up to the retry interval (10 s by default) before
they are sent, and a timeout kill loses those not yet sent (see
[BugCapsule down or slow](#bugcapsule-down-or-slow)). These are local test
observations, not benchmarks.

## Troubleshooting

**No `queue.process` transactions.**

* `traces_sample_rate` is 0 (the default). Errors still carry trace ids.
* `diagnostics()['queueTracing']` is `false`: the package is inactive,
  `queue.enabled` or `queue.tracing` is off, or `queue.worker` is not
  Laravel's own worker class (a note in `diagnostics()['notes']` names it).
* The job ran with the `sync`, `deferred` or `background` driver, or in
  `dispatch_sync()`: no worker, no attempt transaction.
* The worker was started before the change: restart it.

**The job's trace is not linked to the request that dispatched it.**

* The job was dispatched outside any transaction (artisan command,
  scheduler, tinker) or with HTTP transactions off (`http.enabled`).
* `queue.propagate` is off on the producer or on the worker. Check
  `diagnostics()['queuePropagation']`.
* Your own payload callback writes a `bugcapsule` key: it wins
  (`queueCounters.skippedExisting` when it ran first; `overwritten` when
  it was registered at runtime, ran after the package's and the
  dispatching transaction was sampled, else still `propagated`).
* The key was changed on the way: the worker counts it in
  `client.tracing.counters.restarted.invalid` (or `multiple`).
* The producer transaction was not sampled: the worker's transaction is in
  the producer's trace, but the producer's own transaction is not sent.

**An error appears twice.** Two attempts of a job are two events by design
(one per attempt, each with its own `queue.attempt` tag). Within one
attempt, the same exception object counts once. Two copies with the same
eventId are one event resent after a send was cut off at `close_timeout`.

**The worker is slower with BugCapsule unreachable.** Each failing job can
cost one `close_timeout`. Lower `BUGCAPSULE_CLOSE_TIMEOUT`, or check
`client.counters.dropped` and `client.transport` in the diagnostics.

## Verify it

1. Start a local receiver and point `BUGCAPSULE_URL` at it (README
   [Quickstart](../README.md#quickstart-one-error-to-a-local-receiver)),
   with `BUGCAPSULE_TRACES_SAMPLE_RATE=1`.
2. Check the state in `php artisan tinker`:

   ```php
   $d = app(BugCapsule\Laravel\Integration::class)->diagnostics();
   [$d['queue'], $d['queueTracing'], $d['queuePropagation'], $d['queueCounters']];
   ```

   In a web or tinker process `queue` reflects the config until a worker
   resolves `queue.worker`.
3. Dispatch a job from a route, run `php artisan queue:work --stop-when-empty`,
   and look for one `queue.process` transaction per attempt whose
   `traceId` is the request's and whose `parentSpanId` is the request's
   `queue.publish` span.
4. In the worker, `queueCounters` counts `attempts`, `continued`,
   `restarted`, `propagated`, `skippedExisting`, `overwritten` and
   `timedOut` (process
   totals; never payload data).

## Disable, remove, roll back

* **Only attempt transactions off:** `BUGCAPSULE_QUEUE_TRACING=false`.
  Per-job scopes and sends stay; producers still write the key.
* **Only propagation off:** `BUGCAPSULE_QUEUE_PROPAGATE=false`. No key is
  written; workers ignore keys already in queued jobs.
* **All queue support off:** `queue.enabled = false` in the published
  config: no wrapper, no transactions, no key.
* **The whole package off:** `BUGCAPSULE_ENABLED=false`: nothing is hooked,
  no key is written, nothing is sent (tested in separate producer and
  worker processes).

After a change: `php artisan config:cache` if you cache the config, then
`php artisan queue:restart`. Jobs already queued keep a key they were
given; a worker without the package, or with propagation off, ignores it,
so turning it off or removing the package never breaks queued jobs.
Removing the package is described in the README
[Uninstall](../README.md#uninstall); rolling back to a previous version in
[Rollback](../README.md#rollback).

## Horizon

Horizon workers (`horizon:work`) get everything on this page, plus the tag
`queue.runner` = `horizon`; the `bugcapsule` key survives Horizon's Redis
queue; the `horizon` master and `horizon:supervisor` processes capture
and send nothing. Switch: `queue.horizon` / `BUGCAPSULE_QUEUE_HORIZON`.
See [horizon.md](horizon.md).

## Upgrade

From a version without queue job attempt transactions:

* Attempt transactions are **on** by default (`queue.tracing`); they are
  sent only when `traces_sample_rate` is above 0, and then contain database
  spans (see [Errors and traces](#errors-and-traces)).
* Jobs dispatched inside a trace get one more payload key, `bugcapsule`;
  `BUGCAPSULE_QUEUE_PROPAGATE=false` keeps payloads unchanged.
* If your jobs open their own transaction, see
  [Errors and traces](#errors-and-traces): each attempt then sends two.
* Producers and workers can be upgraded in any order. Restart the workers
  after upgrading (`php artisan queue:restart`).

## Not covered

* Span links, and a link-only mode for very old jobs (the core supports one
  parent).
* Batch-level transactions; per-job transactions exist.
* `queue:listen` (one `queue:work --once` process per job; *not tested*,
  expected to work the same per process, with a process start per job).
* Queue drivers other than `database` (Redis through Horizon: see
  [horizon.md](horizon.md)).
* Messages consumed outside Laravel's worker (your own consumer loops): use
  the core's `startJob()` and `continueTrace()`, see the core's tracing
  docs.

## Changelog

See [CHANGELOG.md](../CHANGELOG.md).

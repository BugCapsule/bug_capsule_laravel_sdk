# Laravel Horizon with `bugcapsule/laravel`

Checked: **2026-12-25**. Package status: **experimental, local only, not
published.** Statements marked *not tested* come from reading the Laravel
and Horizon source, not from a run.

[Laravel Horizon](https://laravel.com/docs/13.x/horizon) runs your Redis
queues with a `horizon` master process, one `horizon:supervisor` process
per supervisor, and `horizon:work` worker processes. With this package:

* **Workers** (`horizon:work`) get the same queue support as `queue:work`
  ([queue.md](queue.md)): one scope per job, one `queue.process`
  transaction per delivery attempt, errors linked to the attempt, a send
  bounded by `close_timeout` after each job. Their attempts and events
  also carry the tag `queue.runner` = `horizon`.
* **Producers** using Horizon's Redis queue keep the `bugcapsule` payload
  key next to Horizon's own keys, so workers continue the producer's trace.
* **The master, the supervisors and `horizon:listen`** run no jobs. The
  package switches itself off in these processes: nothing is captured or
  sent from them.

Horizon itself is optional: the package does not require it, and without
it nothing on this page is registered.

## Contents

* [Tested versions](#tested-versions)
* [Install](#install)
* [Configuration](#configuration)
* [Minimal example](#minimal-example)
* [Processes: master, supervisor, worker](#processes-master-supervisor-worker)
* [Errors and traces](#errors-and-traces)
* [Privacy](#privacy)
* [Concurrency](#concurrency)
* [Shutdown, SIGTERM and horizon:terminate](#shutdown-sigterm-and-horizonterminate)
* [Failure cases](#failure-cases)
* [Performance](#performance)
* [Troubleshooting](#troubleshooting)
* [Verify it](#verify-it)
* [Disable, remove, roll back](#disable-remove-roll-back)
* [Upgrade](#upgrade)
* [Not covered](#not-covered)
* [Changelog](#changelog)

## Tested versions

| | Tested (local, experimental) |
|---|---|
| Horizon | laravel/horizon **5.52.0** (2026-11-16). It requires Laravel 12 or 13, PHP 8.2+, `ext-pcntl` and `ext-posix` |
| Laravel | laravel/framework 13.49.0 (orchestra/testbench 11.5.1) and 12.78.0 (orchestra/testbench 10.15.1) |
| PHP | 8.4.23 CLI with `pcntl`, `posix` and the `redis` extension (phpredis) |
| Redis | A local in-memory Redis-protocol **test server** on loopback, not a Redis server. Horizon's master, supervisor and worker processes ran on it |

What ran, each compared with the same run without the package:

* `horizon:work` on the `database` driver, in process and as separate
  processes: success, retry, release, dead letter, worker timeout,
  SIGTERM during a job, two workers at once, receiver offline, malformed
  `bugcapsule` keys, secret canaries, repeated provider boot, switches off,
  package disabled.
* Horizon's `RedisQueue` `push()` and `later()` and `JobPayload::prepare()`
  (in process, Redis calls recorded), and a payload prepared by Horizon
  then run by `horizon:work`.
* `php artisan horizon` with one supervisor and one worker on the Redis
  test server: three successful jobs, a job that fails twice, a job that
  releases itself once, then `horizon:terminate`; `horizon:terminate`
  during a running 2 s job; the same with the receiver offline.
* `php artisan horizon` and `horizon:supervisor` with Redis unreachable:
  same exit code as without the package, nothing sent.

Only Horizon 5.52.0 was tested. Older versions (5.51 and earlier also
install on Laravel 12 and 13) and newer ones, a real Redis server, Redis
Cluster, Predis and PHP versions other than 8.4.23 were *not tested*.
See [support-matrix.md](support-matrix.md).

## Install

Install and configure the package first (README [Install](../README.md#install)),
then Horizon as its documentation describes:

```sh
composer require "laravel/horizon:^5.52"
php artisan horizon:install
```

`^5.52` is the constraint this package was tested with; only 5.52.0 was
tested.

There is nothing else to install or register: when `laravel/horizon` is
present, the package listens for Horizon's commands on its own. Restart
Horizon after installing or changing the config (a running process keeps
the code and config it started with):

```sh
php artisan horizon:terminate   # your process manager starts `php artisan horizon` again
```

## Configuration

| Config key | Variable | Default | Meaning |
|---|---|---|---|
| `queue.horizon` | `BUGCAPSULE_QUEUE_HORIZON` | `true` | `true`: Horizon workers get the queue support, tagged `queue.runner=horizon`. `false`: the package is off in **every** Horizon process (master, supervisors, `horizon:listen` and workers); nothing is captured or sent from them. Web processes, artisan commands and `queue:work` are unchanged |
| `queue.enabled`, `queue.tracing`, `queue.propagate` | see [queue.md](queue.md#configuration) | `true` | Apply to Horizon workers and producers as to `queue:work` |
| `traces_sample_rate` | `BUGCAPSULE_TRACES_SAMPLE_RATE` | `0` | Share of transactions sent (requests and job attempts). Errors are always sent |
| `close_timeout` | `BUGCAPSULE_CLOSE_TIMEOUT` | `0.5` | Seconds a worker may spend sending after a job and when it stops |

`queue.horizon` accepts `true`, `false`, `1`, `0`, `on`, `off`, `yes`,
`no`; an empty value means the default. Any other value falls back to
`true` with the warning `queue.horizon must be a boolean; using true` in
`diagnostics()['warnings']` (the value is never repeated).

The master, supervisor and `horizon:listen` processes are always without
the package, whatever the switches say; `queue.horizon=false` adds the
workers. With `queue.enabled=false` a Horizon worker behaves like
`queue:work` with `queue.enabled=false` (no per-job scope; errors still
reported), plus the `queue.runner` tag on its events.

The config is read once per process. If you cache it, run
`php artisan config:cache` again, then restart Horizon.

## Minimal example

The job, route and CSRF exception of the queue
[Minimal example](queue.md#minimal-example), run by Horizon on Redis.
Synthetic values; the receiver is a local one, as in the README
[Quickstart](../README.md#quickstart-one-error-to-a-local-receiver).

1. Add `app/Jobs/SendReceipt.php`, the route in `routes/web.php` and the
   CSRF exception in `bootstrap/app.php` exactly as in the queue example.
2. Install Horizon (see [Install](#install)). `php artisan horizon:install`
   publishes `config/horizon.php`, whose `local` and `production`
   environments run `supervisor-1` on the `redis` connection and the
   `default` queue.
3. Set the environment and start Horizon and the app:

```sh
# .env (synthetic values; a local Redis on 127.0.0.1:6379)
BUGCAPSULE_INGEST_KEY=bc_test_synthetic_0001
BUGCAPSULE_SERVICE=shop
BUGCAPSULE_URL=http://127.0.0.1:8787
BUGCAPSULE_TRACES_SAMPLE_RATE=1
QUEUE_CONNECTION=redis
REDIS_CLIENT=phpredis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379

php artisan horizon &
php artisan serve &
curl -X POST http://127.0.0.1:8000/orders/7/receipt
```

`curl` prints nothing (HTTP 204). The `horizon` process prints its
worker's lines, `App\Jobs\SendReceipt ... RUNNING` and
`App\Jobs\SendReceipt ... DONE`. The
receiver gets the request transaction `POST /orders/{id}/receipt` with one
`queue.publish` span (status `ok`), and a transaction
`App\Jobs\SendReceipt` (op `queue.process`, tags `queue.connection`
`redis`, `queue.runner` `horizon`, `queue.outcome` `ok`) in the same
trace, whose parent is that span. Nothing arrives from the master or the
supervisor process.

Stop Horizon with `php artisan horizon:terminate`.

## Processes: master, supervisor, worker

The package decides per process, from the artisan command Laravel
announces (`Illuminate\Console\Events\CommandStarting`), before the
command runs:

| Process | Command | Package |
|---|---|---|
| Master | `php artisan horizon` | Off. It starts supervisors, reads commands from Redis, trims Horizon's records. Exceptions it reports in its loop go to your log as before, not to BugCapsule |
| Supervisor | `horizon:supervisor` (started by the master) | Off, as the master. It starts, scales and stops workers |
| Development watcher | `horizon:listen` | Off. It restarts `horizon` on file changes |
| Worker | `horizon:work` (started by a supervisor) | On (unless `queue.horizon=false`): the package's worker wrapper, as for `queue:work`. Horizon builds this command from the same `queue.worker` binding the package extends |
| Others | `horizon:status`, `horizon:terminate`, `horizon:pause`, `horizon:snapshot`, ... | Ordinary artisan commands (errors only, see [lifecycle.md](lifecycle.md#artisan-commands-and-the-scheduler)) |

"Off" means the package lets go of its client right at the start of the
command: no exception hook sends, `BugCapsule\BugCapsule::captureException()`
in your own code does nothing, and nothing is queued or sent at exit.
`diagnostics()` shows `active` `false`, `horizon.process` (`master`,
`supervisor`, `listen`) and a note. If your application created its own
client with `BugCapsule::init()`, the package only lets go of it; your own
calls on that client still send.

The command the process starts with decides, once. Commands run later
in the same process through `Artisan::call()` change nothing, Horizon
commands included: an app command (or a scheduled closure) that drains
the queue with `Artisan::call('horizon:work', [...])` stays an ordinary
artisan command (no `queue.runner` tag; its errors are sent, also with
`queue.horizon=false`), and a job calling `Artisan::call('horizon')`
does not switch a worker off. Tested in process and in a separate
process.

**`APP_ENV=testing`:** Laravel announces commands only outside unit tests
(`runningUnitTests()`). A Horizon started with `APP_ENV=testing` is not
recognised: its workers are traced like `queue:work` (without the
`queue.runner` tag) and the master and supervisors report errors like any
artisan command.

## Errors and traces

Everything in [queue.md](queue.md) applies to Horizon workers: names,
tags, outcomes (`ok`, `released`, `retry`, `dead_letter`, `failed`,
`timeout`, `cancelled`), one event per failing attempt, mechanism `job`
with `data.source` `queue`. In addition:

* `queue.runner` = `horizon` on every `queue.process` transaction of a
  Horizon worker, and on every event its client sends (also errors
  reported outside a job, such as a lost Redis connection; that case is
  *not tested*). `framework`
  stays `laravel`. Workers of `queue:work` have no `queue.runner` tag.
  With your own client (`BugCapsule::init()`), the tag is on attempt
  transactions and on events inside jobs only.
* **Producers:** Horizon's Redis queue calls Laravel's payload code first
  (so the package's payload callback runs), then adds `id`, `type`,
  `tags`, `silenced` and `pushedAt` (`JobPayload::prepare()`). The
  `bugcapsule` key is kept as written, for `push()` and for delayed jobs
  (`later()`), and `JobQueued` still ends the `queue.publish` span with
  status `ok`. Tested in process for both, and on the Redis test server
  for `push()`.
* **Horizon's own records:** the package does not write to them. Tested:
  Horizon's completed and failed job lists and the `failed_jobs` table
  got the same number of entries as without the package. Pending lists,
  tags and metrics were *not compared*. Horizon's dashboard shows the payload, which
  now includes `"bugcapsule": {"v": 1, "traceparent": "..."}` (ids only).
* **Retry from the dashboard** (*not tested*): Horizon pushes the failed
  payload again with a new id and keeps its other keys, so the retried
  attempt continues the original producer's trace as a child of its
  `queue.publish` span.
* Horizon's events (`JobPushed`, `JobReserved`, `JobDeleted`, ...), tags,
  metrics and notifications are not read or sent by the package.

## Privacy

The same rules as for `queue:work`
([queue.md](queue.md#privacy-what-is-read-and-what-is-sent)): only the
job's class name, connection, queue, attempt and max tries are read from a
job, and the package's own payload key. Not read or sent: job arguments
and properties, the serialized command, Horizon's `tags` (which may contain
model ids), `silenced`, `pushedAt`, supervisor and master names (Horizon
derives them from the host name), process ids, `argv` and the environment.
The command name is used only to choose the process role; it is not sent.

Tested with a secret canary in a job argument and a free-text display name
containing an e-mail address: neither reached the receiver, the
diagnostics or the payload key.

## Concurrency

Each Horizon worker is a separate PHP process with its own client, scope
and queue of events; supervisors start as many as `processes` /
`maxProcesses` say. Within one worker, jobs run one after another and each
gets a fresh scope (tags set in one job do not reach the next). Tested: two
`horizon:work` processes on one queue, 19 jobs (16 succeed, 3 fail twice):
exactly 22 attempt transactions with 22 distinct span ids, 6 error events,
the same `failed_jobs` rows as without the package.

## Shutdown, SIGTERM and horizon:terminate

* **`horizon:terminate`, deploys, scaling down:** the master tells its
  supervisors to stop, and they send `SIGTERM` to their workers. Laravel's
  worker lets the running job finish, then stops; the package sends at
  `WorkerStopping` (at most `close_timeout`) and the core sends what is
  left at exit (at most `close_timeout`). Tested: `horizon:terminate` while
  a 2 s job ran: the job completed, its attempt (`ok`) reached the receiver,
  and the master's exit code and Horizon's completed list were the same as
  without the package. `SIGTERM` sent directly to `horizon:work` during a
  job: same exit code and rows as without the package.
* **Worker timeout** (the supervisor's `timeout`, or the job's): as for
  `queue:work`, the attempt ends as `timeout` and is sent at
  `WorkerStopping` before Laravel kills its own process (tested with
  `--timeout=1` and a 5 s job).
* **`horizon:pause` / `horizon:continue`** (`SIGUSR2` / `SIGCONT` to the
  workers) are handled by Laravel's worker; the package is not involved
  (*not tested*).
* **`SIGKILL`** (a supervisor giving up on a worker, `horizon:purge
  --signal=SIGKILL`, the out-of-memory killer): nothing runs, so nothing
  from that attempt is sent.
* **`horizon.fast_termination`** (*not tested*): the master exits without
  waiting for its workers; each worker still stops and sends as above.

## Failure cases

* **BugCapsule unreachable or slow:** as for `queue:work`
  ([queue.md](queue.md#bugcapsule-down-or-slow)): at most one
  `close_timeout` per failing job, successful sampled jobs do not each pay
  one. Tested with the receiver offline: `horizon:work` exit code, rows and
  run time, and `horizon:terminate` time, as without the package (within
  the timing noise of the test machine).
* **Redis unreachable:** Horizon fails as without the package; the master
  and supervisors send nothing about it (tested with Redis unreachable at
  start-up). Errors a worker reports while polling (a lost connection) are
  captured like any worker error and tagged `queue.runner=horizon`
  (*not tested*).
* **Malformed or foreign `bugcapsule` keys** in a payload: the attempt
  starts a new trace, the job runs normally (tested with four kinds of
  invalid values).
* **The package disabled** (`BUGCAPSULE_ENABLED=false`) or Horizon off
  (`queue.horizon=false`): the same job results as without the package,
  nothing sent from Horizon processes.

## Performance

A Horizon worker is the same worker class as `queue:work`, so the per-job
cost is the one described in [queue.md](queue.md#performance); no separate
measurement was made for Horizon. The master and supervisors do no work
for the package after their first command. Timings measured on the Redis
test server do not represent a production Redis.

Horizon's dashboard (`/horizon`) polls its API while it is open (every 5 s
on the dashboard screen, from Horizon's front-end source). Those are
ordinary HTTP requests: they become request transactions at your
`traces_sample_rate`. To drop them, write a `before_send_transaction` hook
like [examples/DropHealthChecks.php](../examples/DropHealthChecks.php)
that returns `null` when the transaction name starts with `GET /horizon/`.

## Troubleshooting

**No `queue.runner` tag on Horizon attempts.**

* Horizon runs with `APP_ENV=testing` (see
  [Processes](#processes-master-supervisor-worker)).
* Horizon was started before the package was installed or configured:
  run `php artisan horizon:terminate` and let your process manager start
  it again.
* The job ran under `queue:work`, not Horizon.

**No `queue.process` transactions from Horizon.** The causes listed in
[queue.md](queue.md#troubleshooting) (sample rate 0, `queue.tracing` off,
your own worker class), or `BUGCAPSULE_QUEUE_HORIZON=false`.

**Errors from the Horizon master are missing.** By design: the master and
supervisors send nothing. Use Laravel's log for them, and monitor that
Horizon runs (`php artisan horizon:status`) with your process manager.

**The worker's trace is not linked to the producer.** See
[queue.md](queue.md#troubleshooting). With Horizon, also check that the
producer uses the `redis` connection that Horizon works.

## Verify it

1. Start a local receiver and point `BUGCAPSULE_URL` at it, with
   `BUGCAPSULE_TRACES_SAMPLE_RATE=1`.
2. Follow the [Minimal example](#minimal-example).
3. Check the received items: each `queue.process` transaction and each
   event from the worker has `queue.runner` `horizon`; nothing else was
   received besides the request transaction.
4. To check the switch, set `BUGCAPSULE_QUEUE_HORIZON=false`, restart
   Horizon and dispatch again: the request transaction still arrives (with
   its `queue.publish` span), nothing from the worker.
5. In `php artisan tinker`,
   `app(BugCapsule\Laravel\Integration::class)->diagnostics()['horizon']`
   shows `installed` (whether `laravel/horizon` is present), `enabled`
   (the `queue.horizon` value, reported even without Horizon, so
   `enabled` `true` alone does not mean Horizon is in use) and `process`
   (`null` in tinker; `worker`, `master`, `supervisor` or `listen` inside
   Horizon's processes).

## Disable, remove, roll back

* **Horizon processes only:** `BUGCAPSULE_QUEUE_HORIZON=false`, then
  `php artisan config:cache` (if you cache the config) and
  `php artisan horizon:terminate`. Web processes and `queue:work` keep the
  package.
* **All queue support, or the whole package:** see
  [queue.md](queue.md#disable-remove-roll-back) and the README
  [Disable](../README.md#disable).
* **Removing Horizon:** nothing to change in the package; without
  `laravel/horizon` it registers nothing for Horizon.
* **Removing or rolling back the package:** README
  [Uninstall](../README.md#uninstall) and [Rollback](../README.md#rollback).
  Jobs already in Redis keep a `bugcapsule` key they were given; Horizon
  and Laravel ignore it, so queued jobs keep working.

## Upgrade

From a version without Horizon support:

* `horizon:work` workers now get attempt transactions, tagged
  `queue.runner=horizon`, and errors that the Horizon master or a
  supervisor reports are no longer sent. Monitor Horizon with
  `php artisan horizon:status` or your process manager.
* A published `config/bugcapsule.php` without `queue.horizon` uses the
  default (`true`).
* Restart Horizon after upgrading (`php artisan horizon:terminate`; your
  process manager starts it again).

## Not covered

* Horizon's events, tags, metrics, wait-time alerts and notifications.
* Errors of the master and supervisor processes (see above).
* Redis Cluster, Predis, a real Redis server, Horizon versions other than
  5.52.0 (*not tested*).
* Span links for retried or long-delayed jobs (the core supports one
  parent).

## Changelog

See [CHANGELOG.md](../CHANGELOG.md).

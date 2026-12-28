# Lifecycle: when `bugcapsule/laravel` captures and sends

Checked: **2026-12-24** (queue and Octane sections: **2026-12-25**). Package status:
**experimental, local only, not published.** Statements marked *not tested* come from reading the Laravel
and Symfony source, not from a run.

## Contents

* [Boot](#boot)
* [One HTTP request](#one-http-request)
* [When events are sent](#when-events-are-sent)
* [PHP-FPM](#php-fpm) (experimental, tested locally)
* [`php artisan serve` and `php -S`](#php-artisan-serve-and-php--s)
* [Artisan commands and the scheduler](#artisan-commands-and-the-scheduler)
* [Queue workers](#queue-workers)
* [Octane and other long-running servers](#octane-and-other-long-running-servers) (details: [octane.md](octane.md))
* [Cancelled and timed-out requests](#cancelled-and-timed-out-requests)
* [Concurrency](#concurrency)

## Boot

`BugCapsule\Laravel\BugCapsuleServiceProvider` is auto-discovered.

* `register()` merges the package's default `config/bugcapsule.php` under the
  key `bugcapsule` and binds `BugCapsule\Laravel\Integration` as a
  singleton (alias `bugcapsule`).
* `boot()` creates the core client once from `config('bugcapsule')` and
  makes it the core's default client (`BugCapsule\BugCapsule`). The core is
  given an empty environment, so only the config file counts. The project
  root for stack frames is Laravel's base path.
* If the application already created an active default client with
  `BugCapsule::init()`, `boot()` reuses it instead (`clientSource:
  application` in `diagnostics()`): no second client, never closed by the
  package, and the package's client settings are ignored (README, "Your own
  client"). A disabled app client is adopted too; then no hooks are added.
* Only when the client is active does `boot()` add the request middleware,
  the exception-handler callback, the queue worker wrapper, the Horizon,
  database, artisan command and Octane listeners (as their settings and
  the installed packages allow) and
  the terminating callback (see the README, "How it hooks into Laravel"). Each
  is added once per application, however often the provider is registered
  or booted.
* Disabled or misconfigured: no client, nothing added. A configuration
  error never throws into the application.

## One HTTP request

```text
public/index.php
  $app->handleRequest($request)
    Kernel::handle()
      TraceRequests (outermost global middleware)
        startRequest: new scope; traceparent read only on trusted routes
        ... other middleware, router ...
        RouteMatched event -> name "METHOD /route/template", tag http.route
        ... controller ...
        exception -> handler report() -> reportable callback -> captureException
                  -> handler render() -> error response
        finally: finishRequest(status), request scope ends
    $response->send()          (FPM: fastcgi_finish_request(), response complete)
    Kernel::terminate()
      terminating callback -> no send under FPM, CGI, php -S, artisan serve
  (process or FPM request ends) -> core shutdown hook sends once, within close_timeout
```

* The transaction is named when the router matches a route (Laravel's
  `RouteMatched` event), so the name is already right if the request later
  dies (for example a timeout or a fatal error). The first match wins: a
  sub-request does not rename it. Without a match the core's name is kept
  (`GET <unmatched>` for a 404).
* The status recorded is the one in the response the middleware returns,
  so responses rendered from exceptions count (for example 500).
* The scope of the request (tags, contexts, breadcrumbs, user) ends in
  `finally`, also when a later middleware throws.
* A sub-request handled inside a request is not counted as a new request.

## When events are sent

Capturing never sends by itself. Sending happens:

1. **Web requests and artisan commands:** once, in the core's shutdown hook
   at the end of the FPM/CGI request or the PHP process, within one
   `close_timeout` (default 0.5 s, at most 2 s). The package's terminating
   callback does not send there.
2. **Queue workers:** right after a job run that queued a new event,
   within one `close_timeout` (see [Queue workers](#queue-workers)).
3. **Laravel Octane workers:** after the server has the response
   (Octane's `OperationReleased`), within one `close_timeout`, and once
   more at `WorkerStopping`; not in the terminating callback (see
   [octane.md](octane.md)).
4. **Another CLI process that serves HTTP requests itself** (test runners,
   other CLI application servers): in the terminating callback after each
   request.
5. Whenever your code calls `BugCapsule\BugCapsule::flush()`.

`app(BugCapsule\Laravel\Integration::class)->setFlushOnTerminate(true)`
forces a send in the terminating callback, `false` prevents it, `null`
restores the rule above. Forcing it under a web SAPI can make a request
wait up to two `close_timeout`s (terminating callback plus shutdown hook)
when BugCapsule is unreachable.

A slow or unreachable BugCapsule adds at most about one `close_timeout`
per request or job that has something to send (plus a small overshoot of
some tens of milliseconds). Where the client waits during that time depends
on the server, below.

## PHP-FPM

**Experimental (local).** Tested on PHP 8.4.23 FPM on macOS arm64, with a
FastCGI client on 127.0.0.1 and no real web server (nginx/Apache), with and
without OPcache, Laravel 13.49.0, `pm = static` with 2 workers and the
default `close_timeout` 0.5 s.

From the source of the versions used (laravel/framework 13.49.0,
symfony/http-foundation 7.4 and 8.2): `$app->handleRequest()` calls
`$response->send()` and then `Kernel::terminate()`. Symfony's
`Response::send()` calls `fastcgi_finish_request()` when the function
exists, which is the case under FPM. So under FPM the response is expected
to be complete for the client **before** the core's shutdown hook sends
events; the FPM worker stays busy for the send time (up to one
`close_timeout`). The package itself never calls
`fastcgi_finish_request()`.

What the FPM runs showed:

* **The response is released first, then one send.** The package's
  terminating callback sends nothing; the core's shutdown hook then sends
  exactly once. Events reached the receiver 1.7-7.9 ms after the client had
  the complete response.
* **Receiver hanging:** each failing request held its worker for one
  `close_timeout` (501-505 ms, one attempt per request). The client did not
  wait for it (at most 44 ms extra, which is noise on the loaded test
  machine). With 4 concurrent failing requests on 2 workers, the 3rd and 4th
  waited for a free worker (about 0.52-0.95 s).
* **Receiver down (connection refused):** the worker spent 0.6-475 ms in
  the send in these runs; the client at most about 22 ms extra. Status codes
  unchanged. The bound is **up to one `close_timeout` per failing request
  (retries within it)**: the core retries a network error after a random
  backoff inside the same `close_timeout`, so an unreachable BugCapsule can
  hold the worker for the whole budget, by design.
* **No leaks between requests:** tags stayed with their own request across
  60 requests on 2 reused workers.
* **`config:cache`** works under FPM. With OPcache and
  `opcache.validate_timestamps=0`, FPM keeps using the old cached config
  until it is reloaded: after `php artisan config:cache`, **reload FPM**
  (a graceful reload is enough).
* **Performance:** see
  [support-matrix.md](support-matrix.md#php-fpm-and-opcache-measured-local).
* **Proxy caveat:** the runs used a FastCGI client on 127.0.0.1, not nginx
  or Apache; "complete for the client" means FastCGI's end-of-request
  record. A web server that buffers, or an application that streams output
  with PHP's own `flush()`, can change when bytes reach the browser; not
  measured.

Keep `close_timeout` small (the default 0.5 s): it is time an FPM worker
cannot take the next request.

Not tested under FPM: `request_terminate_timeout` or `max_execution_time`
killing the worker during the send (no event is guaranteed then), a
`close_timeout` above 0.5 s up to the 2 s cap, a real nginx or Apache in
front, `pm = dynamic/ondemand`, Unix sockets, Linux, Laravel 12.

## `php artisan serve` and `php -S`

Tested with PHP 8.4.23 (`cli-server` SAPI), used as a stand-in for a web
SAPI. `fastcgi_finish_request()` does not exist there, so Symfony only
flushes the output: the client receives the body before the send, but the
connection closes only after the core's shutdown hook has sent (up to one
`close_timeout` when something is queued). Status, body and headers stay
the same when the receiver is down or never answers; only the time until
the connection closes grows. Measured with `close_timeout` 0.5 on Laravel
13 and 12, five failing requests each, compared with the same app without
the package: about 0.49-0.52 s longer with a receiver that accepts the
connection but never answers, at most 0.50 s longer with a refused
connection (package process tests). The real-application runs measured
0.50-0.54 s for the hanging receiver at a load average of 37; under heavy
machine load the extra time can grow by about 0.1 s.
`php artisan serve` starts `php -S` and, when `.env` exists, passes only a
short list of shell variables (such as `APP_ENV` and `PATH`) to it, so put
`BUGCAPSULE_*` in `.env` or use `--no-reload`.

## Artisan commands and the scheduler

* An exception that escapes an artisan command is reported by Laravel's
  console kernel to the exception handler and captured. The exit code and
  Laravel's output are unchanged. It carries the command transaction's
  trace (see [artisan.md](artisan.md#errors-and-tracing)).
* Events are sent once by the core's shutdown hook at process exit, within
  one `close_timeout`. The terminating callback at the end of the command
  (`$app->handleCommand()` calls `Kernel::terminate()`) does not send.
* Each command that is not excluded gets one `cli` transaction, from
  Laravel's `CommandStarting` event to the console kernel's terminating
  step (or PHP shutdown after `exit()`); nested `Artisan::call()` are child
  spans. Long-running commands (`queue:work`, `schedule:work`, ...) are
  excluded by default. There is no per-command scope: tags you set in a
  command stay on the process scope. Details:
  [artisan.md](artisan.md#command-transactions).
* `schedule:run` gets a transaction; scheduled closures run in its process
  and their errors are linked to it; commands scheduled with `command()`
  run in child processes, each with its own client and transaction.
  `schedule:work` was not tested.
* An untrapped SIGINT/SIGTERM, `kill -9` or `timeout` ends the process
  without shutdown code: nothing is sent (see
  [artisan.md](artisan.md#cancellation-limits)).

## Queue workers

Covered (base support), with `queue.enabled = true` (the default), for
`php artisan queue:work`. Package tests used the database driver with
SQLite in memory and `queue:work --stop-when-empty`, on Laravel 13 and 12;
the real-application runs used the database driver with a SQLite file.

* The provider extends the `queue.worker` binding. Only when the worker is
  exactly `Illuminate\Queue\Worker` does it swap in
  `BugCapsule\Laravel\Queue\IsolatingWorker`, a copy of the same worker
  that overrides only `runJob()`. Another worker class is left alone: it
  gets no per-job scope (tags stay on the worker scope, events have
  `data.source` `console`), its events are sent at the next `Looping` or
  `WorkerStopping`, and `diagnostics()['queue']` is `false` with a note
  naming the class. A `CallQueuedHandler` binding of your own is never
  touched.
* `runJob()` covers the `JobProcessing` event, the job, Laravel's failure
  handling and Laravel's own `report()` of the job's exception. The
  override runs all of it inside the core's `isolated()` scope, then sends
  within one `close_timeout`, but only when a new event was queued since
  the last attempt, a backlog is draining, or the retry interval is due
  (each such loop can cost up to one `close_timeout`).
* The only capture is the package's `reportable()` callback, which runs
  inside the job's scope. So Laravel alone decides what is reported:
  `dontReport`, `map()`, `throttle()` / lotteries, stop callbacks and an
  exception's own `report()` are honoured, and Laravel's own log lines are
  the same as without the package. Mechanism `job`, `data.source` `queue`.
* `Looping` and `WorkerStopping` send what Laravel reported outside a job,
  with the same rule: no send when nothing new is queued, no backlog is
  draining and the retry interval is not due.
* Retry semantics are unchanged (tested: `$tries = 2` gives the same
  attempts and failed-job result with and without the package; each
  reported attempt is one event).
* A 600-job run (every fifth job failing) sent 120 events and left the
  SDK's queue empty; memory grew about as much as without the package.
* `dispatch_sync()` / `sync` jobs outside a worker run in the caller's
  scope (for example the HTTP request).

### Send timing and cost with BugCapsule down or hanging

| Case | Per-job scope | When events are sent | Extra time with a dead or hanging receiver | `diagnostics()['queue']` |
|---|---|---|---|---|
| `queue:work`, Laravel's `Worker` | yes (mechanism `job`, `data.source` `queue`) | right after each job | at most one `close_timeout` per failing job; nothing per successful job; an idle worker holding events for retry pays at most one `close_timeout` per retry attempt (every 10 s), and each loop while a backlog drains can cost up to one `close_timeout`; other loops nothing | `true` |
| `queue:work` with your own worker class | no (tags stay on the worker scope; `data.source` `console`) | at the next `Looping` or `WorkerStopping` | same bound | `false`, with a note |
| `queue.enabled = false` | no | at process exit (the core's shutdown send) | at most one `close_timeout` at exit | `false` |
| `dispatch_sync()` / `sync` driver | the caller's (request or command) | with the caller (end of the request or process); no `queue.process` transaction and no payload key | as for HTTP or artisan | not applicable |
| Package inactive (disabled, no key, your disabled client) | none | nothing | none | `false` |

Measured in the package tests (in-process `queue:work`, a socket that never
accepts, `close_timeout` 0.5): 3 failing jobs took about 1.52 s with the
package against 0.004 s without it, also with a custom worker class; in 2 s
of idle loops after one failed job the worker ran 14-15 loops (19 without
the package). The core's shutdown send at process exit is not included in
those numbers.

### Retry and recovery

* **What counts as new.** The package sends after a job, a loop or
  `WorkerStopping` only when an event was captured since its last attempt
  (an ever-increasing count of captured events, so a failed send does not
  hide later events). After a send that makes progress, the next loops
  keep draining a backlog, one `close_timeout` batch per loop, so each of
  those loops can cost up to one `close_timeout`.
* **Repeats after a cut-off send.** When a send hits its `close_timeout`
  while the request is still in flight, the receiver may already have
  stored it; the core resends it with the **same eventId** (at-least-once).
  With a slow receiver and a large backlog this can happen once per loop.
* **Unknown core counters.** If the core's diagnostics do not have the
  counter shape the package expects, the worker flushes at every
  opportunity rather than stall (up to one `close_timeout` per loop while
  BugCapsule is unreachable).
* **Idle worker.** Events kept for retry are retried every **10 s** by an
  idle worker, at most one `close_timeout` per attempt.
  `app(BugCapsule\Laravel\Integration::class)->setRetainedRetryInterval($seconds)`
  changes the interval (clamped to 1-3600 s).
* **After BugCapsule is reachable again,** kept events go out with the next
  new event (right away), or on an idle worker at the first loop after the
  retry interval: up to about 10 s plus the worker's `--sleep` (default
  3 s). The core's own retry delay for an event can add its remaining wait.
* **Long outages lose early events.** The core keeps an event for at most 5
  send attempts and 120 s from its first attempt, then drops it
  (`transport_retry_budget_exhausted`). An outage longer than about 2
  minutes loses the events captured early in it.
* **Full queue.** When the core's queue holds 500 items or 5 MiB, new
  events are refused (`queue_full`) until a send frees room; right after
  recovery the first new event is still refused, and a backlog batch can
  wait for the next 10 s retry.
* **At worker exit.** Events kept for retry are sent by a later flush once
  their retry delay (random, up to 1 s after the first failure, longer
  after later failures) has passed. If the worker exits before that, for
  example with `--stop-when-empty`, `--max-jobs`, `--max-time` or a deploy
  restart, the exit flush sends only the events whose delay passes within
  `close_timeout`. The others are dropped. In the package's
  tests with `close_timeout` 0.5, one retried event was lost at exit in 4
  of 8 and 6 of 12 runs. A `close_timeout` of 1 s or more covers the first
  retry's delay (10 of 10 runs delivered); later retries are still not
  guaranteed at exit. Sending such events at exit needs a change in the
  core SDK.

### Job attempts and trace propagation

With `queue.tracing` on (the default), `runJob()` also runs each delivery
attempt as one `queue.process` transaction, finished exactly once with its
outcome (`ok`, `released`, `retry`, `dead_letter`, `failed`, `timeout`,
or `cancelled` when the process exits inside the job). With
`queue.propagate` on, jobs dispatched inside a trace carry `traceparent`
under the payload key `bugcapsule` and the attempt continues that trace.
Details: [queue.md](queue.md).

* **Send rule for transactions.** A sampled attempt queues a transaction.
  It counts as new (sent right after the job) only while the last send
  delivered something; after a send that delivered nothing it waits for the
  next new error event, the 10 s retry interval or the exit. With a hanging
  receiver and `close_timeout` 0.5, 10 sampled successful jobs took 0.51 s
  (one send attempt), and one failing job between two successful ones
  1.01 s. Error events keep the rule above (one `close_timeout` per
  failing job).
* **Worker timeout.** The attempt is finished in Laravel's `JobTimedOut`
  handler and sent at `WorkerStopping`, before Laravel kills its own
  process (tested in child processes; exit status and rows as without the
  package).
* **SIGTERM** lets the running job finish; its attempt is sent at
  `WorkerStopping` (tested).

`queue:listen` (one process per job) was not tested. Horizon workers
(`horizon:work`) use the same wrapped worker; the `horizon` master and
supervisor processes run without the package. See
[horizon.md](horizon.md#processes-master-supervisor-worker).

## Octane and other long-running servers

**Laravel Octane** is covered by the package's Octane integration, on by
default when `laravel/octane` 2.24 or later is installed (`BUGCAPSULE_OCTANE`, see
[octane.md](octane.md)). In each worker:

* every request, task and tick starts from the worker's clean scope, and
  leftovers of an aborted request are reset at the next one;
* events are sent after the server has the response (`OperationReleased`),
  within one `close_timeout`; after a failed send, new sends wait for the
  10 s retry interval, so an unreachable BugCapsule costs about one
  `close_timeout` per worker per 10 s;
* at `WorkerStopping` the package sends once within one `close_timeout`
  and closes its client.

Tested in-process against Octane 2.28.0's `Worker` with a fake server
client, on Laravel 13.49.0 and 12.78.0, and on real servers: RoadRunner
3.5.1 (Laravel 13.49.0 and 12.78.0) and FrankenPHP 1.14.3 (Laravel 13.49.0
only), one worker, more than 1000 requests per run. FrankenPHP with
Laravel 12 was not run; Swoole and OpenSwoole were not tested. An
exception thrown while a streamed response is sent is captured without the
request's tags and trace. `BUGCAPSULE_OCTANE=false` turns all of this
off, including the per-request scope reset.
See [support-matrix.md](support-matrix.md) and the
[limitations](octane.md#limitations).

**Other custom loops** that serve many HTTP requests in one process
(without Octane) are not supported and not tested: the application and the
package's singleton live across requests there, with no scope reset
between them.

## Cancelled and timed-out requests

* **Client disconnects** (tested under `php -S`: the client gave up after
  0.4 s on a 1.5 s request). PHP went on running the request. A request
  that then succeeded produced no event; one that then threw produced
  exactly one event. The server kept serving the next requests. PHP stops a
  script on abort only when it writes output and `ignore_user_abort` is
  off; then the core's shutdown hook finishes the open request.
* **`max_execution_time` reached** (tested by the package's process tests).
  Laravel turns the fatal error into
  `Symfony\Component\ErrorHandler\Error\FatalError` and reports it
  through its exception handler, so one error event is sent, linked to the
  request. The request transaction ends once, as `internal_error`, and the
  next request on the same server is unaffected. The package offers no
  `capture_fatal` option: Laravel already reports these errors, and the
  core's `captureFatal` would report the same fatal a second time.
* No event is guaranteed after SIGKILL, the out-of-memory killer, or an FPM
  timeout that kills the worker.

## Concurrency

Each PHP request runs in its own process or FPM worker, with its own
client and queue. An Octane worker handles one operation at a time and
keeps one client for all of them (see
[octane.md](octane.md#concurrency)). Under `php -S` with `PHP_CLI_SERVER_WORKERS=4`, 48
concurrent requests (16 failing) gave exactly 16 events, each with only its
own request's tags (see [support-matrix.md](support-matrix.md)).

## Experimental lazy client on PHP-FPM

For dedicated FPM pools with immutable configuration and the matching core SDK, set BUGCAPSULE_FPM_LAZY_CLIENT=true, cache the configuration again and restart the pool. Existing published config files need an explicit fpm_lazy_client boolean. Leave this option off on other servers. It has no effect in Artisan or Octane.

With a valid positive sampling rate the middleware makes one sampling decision. Selected requests start tracing immediately. On other requests the facade, error handler, query and queue hooks can initialize the client on demand. A route resolved before activation is looked up from the current Laravel request. No raw request path is used. The regular eager path is used with custom send hooks, trusted trace routes or an existing client. Client configuration errors may only appear on first use, so validate the deployment with the doctor command and a controlled exception. Verify database spans, queue propagation, matched templates and uncaught exceptions before rollout. Set the flag to false, rebuild config and restart to revert.

### Optional timing records for fixed route templates

Only use this mode with the lazy client above, matching PHP SDK, ext-sockets, a single project per pool and a trusted, supervised worker. It records request timings for selected templates without building a client on simple paths. It does not provide span details or inbound parent linkage for these timing records. Keep the default client for full distributed traces. Do not bind a custom transport in this mode.

In the application service provider's register method, bind an immutable deployment manifest. Keep the same route numbers on both sides and change socket paths when changing the mapping. Values represent matched Laravel templates with a leading slash. Never use a query, request URL, header or user identifier as configuration.

```php
$this->app->instance(\BugCapsule\Laravel\FpmTimings::class, new \BugCapsule\Laravel\FpmTimings(
    '/run/myapp/trace.sock', [1 => '/health', 2 => '/orders/{id}']
));
```

Run a separate CLI process with the same credentials, endpoint, service, environment, release, enabled flag and positive sampling rate as the application. Require vendor/autoload.php in the worker. Use an absolute, canonical directory owned by the service account with mode 0700 and a local socket with mode 0600. Start the worker before the pool.

```php
$running = true;
pcntl_async_signals(true);
$stop = static function () use (&$running) { $running = false; };
pcntl_signal(SIGTERM, $stop);
pcntl_signal(SIGINT, $stop);
[$sent, $lost] = \BugCapsule\FpmTrace::run(
    '/run/myapp/trace.sock', new \BugCapsule\Client(),
    [1 => '/health', 2 => '/orders/{id}'],
    static function () use (&$running) { return $running; }, true
);
exit($lost === 0 ? 0 : 1);
```

This example needs ext-pcntl. Monitor both counters and the worker's HTTP outcome. Local acceptance does not guarantee upload. The 22-byte datagram carries a format version, template ID, method code, status, start and duration. Socket failure or an unmapped route falls back to the standard client. Timings for late fallback can cover only the remainder of the request. A facade call, exception or instrumented operation can activate full tracing earlier. Closing the SDK cancels deferred submission. To roll back, remove the binding, restart the pool, drain pending records and stop the worker.

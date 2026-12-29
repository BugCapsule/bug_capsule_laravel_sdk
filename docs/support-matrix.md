# Support matrix: `bugcapsule/laravel`

Checked: **2026-12-24** (queue, Horizon and Octane rows: **2026-12-25**). Package status:
**0.1.0, signed Composer artifact.** The tables below record earlier validation results. Only the configurations tested for this release are covered. The optional FPM timing paths remain experimental.

The levels are the core's (see the core's `docs/support-matrix.md`):
**Proposed** (intended, not tested), **Experimental (local)** (tested
locally by this package's tests and a local Laravel project, no CI),
**Preview** (CI and an external project, after publishing is approved),
**Stable**.

## Requirements (from `composer.json`)

| Package | Constraint |
|---|---|
| `php` | `^8.3` |
| `bugcapsule/sdk` (core) | `^0.1.0` (install the exact `0.1.0`, see the README) |
| `illuminate/contracts`, `illuminate/http`, `illuminate/support`, `illuminate/console` | `^12.0 \|\| ^13.0` (`illuminate/console` added with the Artisan integration; part of `laravel/framework`) |
| `laravel/octane` | optional (`suggest` only, not required); when installed **2.24 or later** (`conflict` `<2.24`); tested 2.28.0, which needs laravel/framework `^12.69 \|\| ^13.30` |

The core requires PHP 8.3, so PHP 8.2 is excluded even though Laravel 12
allows it.

## What has actually been tested

| Laravel | PHP | SAPI | What ran | Level |
|---|---|---|---|---|
| laravel/framework **13.49.0** (symfony/http-foundation 7.4.27), with orchestra/testbench 11.5.1 | **8.4.23** (static CLI build, macOS arm64, no OPcache) | CLI, plus `php -S` and `artisan` child processes | The package's PHPUnit suite, 543 tests (3 of them need a local Redis-protocol test server and are skipped without one), in a Testbench application: provider discovery and `dont-discover`, config publish, `config:cache` without the environment, disabled and invalid config, hooks, HTTP transactions (success, 4xx, 5xx with and without exception, 404 unmatched, 405), exception reporting (`dontReport`, `report()`, manual capture then report counted once, two requests two occurrences), inbound `traceparent` on trusted and untrusted routes, an application-created client reused, a `max_execution_time` fatal reported once, a dead or hanging receiver adding at most one `close_timeout` per request, real `queue:work` runs (per-job scope and send, Laravel's `map()`, throttling and stop callbacks honoured, a custom worker class left alone, retries unchanged, `queue.enabled=false`, 600 jobs), an unrecognised `enabled` value turning the package off, a disabled app client adopted, a custom worker class (no per-job scope, send at the next loop, `diagnostics()['queue']` false), a dead receiver costing at most one `close_timeout` per failing job, idle retries of kept events every 10 s and delivery after the receiver recovers, removal with the core already gone compared with runs without the package; queue job attempts ([queue.md](queue.md)): one `queue.process` transaction per attempt for success, retry, release, dead letter (`failed_jobs` unchanged), worker timeout and SIGTERM in child processes, producer-to-worker `traceparent` through the payload key (in process and between separate producer and worker processes), malformed or foreign inbound keys, chains, batches and unique jobs, the `sync` driver, two concurrent workers, an offline or hanging receiver, secret canaries in job arguments, display names and exception messages, repeated provider boot, every switch off, and the same Laravel results as without the package; Laravel Horizon 5.52.0 ([horizon.md](horizon.md)) | Experimental (local) |
| A real application from `laravel/laravel` **13.11.0** with laravel/framework **13.49.0** (symfony/http-foundation 8.2.2) | **8.4.23** | `php -S` (cli-server) as a web-SAPI stand-in, and CLI (`artisan`) | Install from a local core zip and a package copy; provider discovery; baseline run without the package compared with the package on (status, body and headers unchanged); HTTP and artisan capture; client cancellation; 48 concurrent requests on 4 server workers; provider registered by hand and auto-discovered at once (no duplicates); `config:cache` and `route:cache`; `BUGCAPSULE_ENABLED=false`; receiver down and hanging; invalid settings; inbound `traceparent`; secret canaries in query, headers, cookies, bearer token and body (none found on the wire, in `storage/`, `bootstrap/cache` or logs); uninstall and reinstall from the lock file; `queue:work` on the database driver (per-job events, no tag leak, retries unchanged, `queue.enabled=false`); a client created by the application in `register()` and in `boot()`; a real `php artisan serve`; an unrecognised `BUGCAPSULE_ENABLED` value turning the package off; uninstall with one `composer remove` for both packages; canaries in exception messages; `queue:work` with a dead receiver (about 0.50 s per failing job); recovery after the outage; the 500-item cap and draining a backlog to a slow receiver (301 of 301 unique events delivered); install from built zips of both packages through an `artifact` repository. Queue job attempts and producer-to-worker traces ([queue.md](queue.md#tested-versions)), each compared with runs without the package: success, failure, retry, release, dead letter, worker timeout, SIGTERM, two concurrent workers, propagation from an HTTP producer, malformed `bugcapsule` keys, the `sync` driver, a secret canary in a job argument, receiver offline and hanging, `queue.tracing` / `queue.propagate` off, sample rate 0, invalid switches, disabled, removal; and the [queue Minimal example](queue.md#minimal-example) followed as written. All events checked against the shared contract | Experimental (local) |
| laravel/framework **13.49.0** and **12.78.0**, laravel/octane **2.28.0** (2026-12-25) | **8.4.23** | CLI, Octane's `Worker` driven in-process with a fake server client | The package suite (the same run as the rows above), of which 49 are Octane tests: send after `OperationReleased`, one event per error with `data.source` `http`/`task`/`tick`, worker errors outside the middleware, leftover request and job state reset, 1000 interleaved requests and tasks without scope leaks, a dead or hanging receiver costing one `close_timeout` per 10 s per worker, one bounded send at `WorkerStopping`, `BUGCAPSULE_OCTANE` values and opt-out, package disabled, redaction canaries, loading without Octane installed, scope set by `RequestReceived` listeners before the package's, streamed responses, an app-owned client at worker stop, an Octane without `OperationReleased` left unhandled. No real RoadRunner, FrankenPHP or Swoole server | Experimental (local), in-process only |
| A real application from `laravel/laravel` 13.11.0 (laravel/framework 13.49.0) and 12.12.2 (laravel/framework 12.78.0), laravel/octane **2.28.0** (2026-12-25) | **8.4.23** for RoadRunner workers; FrankenPHP 1.14.3 runs its embedded PHP 8.6.1 | RoadRunner 3.5.1 (Laravel 13 and 12), FrankenPHP 1.14.3 (Laravel 13), `octane:start --workers=1` on 127.0.0.1 | 19 checks per run, all passed: install from a local copy, delivery while the worker runs (0.001-0.002 s after the response), `data.source` `http`, no duplicates, no leak in 1000 tagged requests (1120 in total), no leak from a `RequestReceived` listener that changes the scope on the first request, diagnostics, send at `octane:stop`, `--max-requests` recycling, `BUGCAPSULE_ENABLED=false`, dead receiver (+0.001 to +0.027 s per request, `close_timeout` 0.5, load average 15-25), `composer remove`, unchanged host responses, canaries, loopback-only listeners, the shared event contract. Opt-out `BUGCAPSULE_OCTANE=false` ran on RoadRunner, Laravel 13: the previous behaviour comes back (+0.476 s per request with a hanging receiver, first-request listener leak). No transactions, one worker only | Experimental (local) |
| laravel/framework 13.x other than 13.49.0 | any | any | Nothing | Proposed |
| laravel/framework **12.78.0** (symfony/http-foundation 7.4.27), with orchestra/testbench 10.15.1 | **8.4.23** | CLI | The same package test suite as for 13.49.0 (543 tests, Horizon 5.52.0 included), and a real application from `laravel/laravel` **12.12.2** with laravel/framework 12.78.0 for the queue scenarios: install from the built archive, then the same queue job attempt and producer-to-worker scenarios as in the Laravel 13 real-application row above (including the HTTP producer under `php -S` and `composer remove`), each compared with runs without the package, and the [queue Minimal example](queue.md#minimal-example) followed as written | Experimental (local) |
| laravel/framework 12.x other than 12.78.0 | any | any | Nothing | Proposed |
| Laravel 10, 11 | | | End of life upstream. Not allowed by `composer.json` | Not targeted |

### Artisan integration (checked 2026-12-25)

| Laravel | PHP | What ran | Level |
|---|---|---|---|
| laravel/framework **13.49.0**, orchestra/testbench 11.5.1 | **8.4.23** (CLI, macOS arm64, `pcntl` loaded) | The package's PHPUnit suite, 543 tests (all package tests, Artisan included): command transactions (success, non-zero exit, exception linked and counted once, handled `report()`, nested `Artisan::call()` spans, `Artisan::call()` from HTTP and from a queue job, excluded and own commands, `console.enabled=false`, package off, sample rate 0, repeated boot), settings validation, `doctor` (text, JSON, never sends, never prints key or URL), `test` (flags, loopback rule, delivery results, `before_send` drop), `about`, `bugcapsule:test` refused when started from code (`Artisan::call()` array and string form, `Kernel::call()`, `$this->call()`, `$this->callSilent()`, a queue job, inside a command and with no command around, an HTTP request, a nested `Kernel::handle()`, lifecycle hooks after the command finished) and, with its own message, under `APP_ENV=testing`, and still working top-level afterwards; commands started from lifecycle hooks get no transaction or span, the command-name rule; artisan child processes with a loopback receiver: one transaction per command on the wire, `exit()`, a `set_time_limit` fatal, trapped and untrapped SIGINT/SIGTERM, 4 parallel processes, a hanging receiver costing at most one `close_timeout`, nested `bugcapsule:test` refused (array, string, `Kernel::call()`) with the outer command still recorded, `Schedule::command('bugcapsule:test --local')` sending from its `schedule:run` child process, argv/env/key canaries absent, exit codes and output the same as without the package | Experimental (local) |
| laravel/framework **12.78.0**, orchestra/testbench 10.15.1 | **8.4.23** | The same 543 tests. No real Laravel 12 application | Experimental (local), package tests only |
| A real application from `laravel/laravel` **13.11.0** with laravel/framework **13.49.0** | **8.4.23** | Install from the local core zip and a package copy; the [minimal example](artisan.md#minimal-example) (`doctor`, `test --local`, a passing and a failing command); `doctor --json`, `about --only=bugcapsule`, `about --json`; exit 3, nested calls, `exit()`, a handled `report()`; `APP_ENV=testing`; an unknown command; `schedule:run`; invalid URL, missing key, unrecognised `BUGCAPSULE_CONSOLE_ENABLED`; `BUGCAPSULE_ENABLED=false`; a hanging receiver; trapped SIGINT/SIGTERM and untrapped SIGTERM; `bugcapsule:test` refused when called inside a running command with `Artisan::call()` (array and string form), `Kernel::call()` and `$this->call()` (the outer command still recorded), then accepted when run directly; refused from an `app()->terminating()` callback and a `CommandFinished` listener (the command's transaction kept its status, no extra span); refused with the no-events message under `APP_ENV=testing`; `Schedule::command('bugcapsule:test --local')` under `schedule:run` delivering its event; doctor `Client: none` without a key and `Release: rejected` for an invalid release | Experimental (local) |

| SAPI / lifecycle | Level | Notes |
|---|---|---|
| CLI (`artisan` commands) | Experimental (local) | Errors, and one `cli` transaction per command. See [artisan.md](artisan.md) |
| `bugcapsule:doctor`, `bugcapsule:test`, `about` section | Experimental (local) | CLI only. See [artisan.md](artisan.md) |
| cli-server (`php -S`, `php artisan serve`) | Experimental (local) | The connection stays open during the final send |
| PHP-FPM | Experimental (local), tested on PHP 8.4.23 FPM on macOS arm64, 127.0.0.1 FastCGI, no real web server | Laravel 13.49.0, with and without OPcache: response released first, one shutdown send, receiver down and hanging, tag isolation, `config:cache`. See [lifecycle.md](lifecycle.md#php-fpm) and [PHP-FPM and OPcache](#php-fpm-and-opcache-measured-local) |
| Apache mod_php, CGI, LiteSpeed | Not tested | |
| `queue:work` (database driver) | Experimental (local) | Per-job scope, Laravel decides what is reported, one send after each job, job attempt transactions and producer-to-worker traces, including two workers at once: package tests and real applications on laravel/framework 13.49.0 and 12.78.0; see [queue.md](queue.md) |
| Laravel Horizon 5.52.0: `horizon:work` workers, Horizon's Redis queue, `horizon` master and `horizon:supervisor` | Experimental (local) | Package tests on laravel/framework 13.49.0 and 12.78.0 with laravel/horizon **5.52.0**: `horizon:work` on the database driver (success, retry, release, dead letter, timeout, SIGTERM, two workers, offline receiver, malformed keys, canaries, switches, disabled), Horizon's `RedisQueue` `push()`/`later()` and `JobPayload::prepare()` keeping the `bugcapsule` key, and a real `php artisan horizon` (master, supervisor, worker) with `horizon:terminate` on a local Redis-protocol test server, not a Redis server; each compared with runs without the package. See [horizon.md](horizon.md) |
| Other Horizon versions, a real Redis server, Redis Cluster, Predis | Not tested | Only 5.52.0 was tested. 5.51 and older also install on Laravel 12/13 and newer versions may appear: both untested |
| `queue:listen`, other queue drivers (Redis without Horizon, SQS, ...) | Not tested | |
| Octane, in-process (Octane's `Worker`, fake server client) | Experimental (local) | Package tests only. See [octane.md](octane.md) |
| Octane with RoadRunner 3.5.1 (Laravel 13.49.0 and 12.78.0) | Experimental (local) | Real server, one worker, laravel/octane 2.28.0, 19 of 19 checks. See [octane.md](octane.md#tested-versions) |
| Octane with FrankenPHP 1.14.3 (Laravel 13.49.0) | Experimental (local) | Real server, one worker, 19 of 19 checks. Laravel 12 not run. FrankenPHP listens on every interface unless your Caddyfile adds `bind`, see [octane.md](octane.md#install) |
| Octane with Swoole, OpenSwoole | **Not tested** | No Swoole extension was available. Coroutines inside a request are not supported |
| `schedule:run` | Experimental (local) | Real application only (Laravel 13.49.0): `schedule:run` transaction, a scheduled command's own transaction in its child process, a scheduled closure's error linked to `schedule:run`. See [artisan.md](artisan.md#scheduled-tasks) |
| `schedule:work` | Not tested | Excluded from command transactions by default |

## Database spans (`database.*`)

Checked: **2026-12-25**. See [database.md](database.md).

| Laravel | PHP / SAPI | Database | What ran | Level |
|---|---|---|---|---|
| laravel/framework **13.49.0**, orchestra/testbench 11.5.1 | 8.4.23, CLI plus `php -S` and `artisan` child processes | SQLite (file and in-memory) | The package's PHPUnit suite with the database tests (543 tests in total): spans and fields, timing against Laravel's own query time, failed queries (uncaught, caught, caught then a next query), rollbacks and savepoints, abandoned transactions, N+1 positive and negative, N+1 counts through child spans and nested app transactions, the 16-transaction bound (eviction, request kept), the 500-shape bound, a commit that fails without an event, the 100-span limit, model allow-list (labels, exact class only, `chunk()` guard), interleaved and nested transactions, `queue:work` jobs (1000 jobs, flat memory), repeated registration (no duplicate listeners), `close()`, every disabled path (no listener registered), unchanged host behaviour, offline receiver, redaction canaries, invalid config | Experimental (local) |
| laravel/framework **12.78.0**, orchestra/testbench 10.15.1 | 8.4.23, CLI | SQLite | The same package suite (543 tests). **No real Laravel 12 application** | Experimental (local), package tests only |
| A real `laravel/laravel` 13 application with laravel/framework **13.49.0** | 8.4.23, `php -S` (cli-server) and CLI (`artisan`, `queue:work` on the database driver) | SQLite 3.45.2 (file) | Install from the built package zip; Eloquent models and relations, N+1 and eager loading, writes in transactions, abandoned transaction, failed queries; comparison with the same app without the package and with the previous package version (responses, artisan output, exit codes unchanged); queue jobs and artisan commands with their own transaction; concurrent requests on 4 server workers; double registration; disabled paths; offline receiver; redaction canaries on the wire, in diagnostics and in files; `config:cache` and `route:cache`; removal | Experimental (local) |
| The same application (database spans only; the package-wide PHP-FPM row above is unchanged) | **PHP-FPM 8.4.23** with OPcache on, `pm=static`, 2 workers, requests sent by a FastCGI test client (no web server) | SQLite (file) | The HTTP request set (responses identical to the app without the package), concurrent requests, workers reused across requests without leaking state, listeners once per worker, the integration switched off in the same worker. Offline receiver, redaction and config-cache checks were **not** run under FPM | Experimental (local), FPM scope as listed |
| any | any | **MySQL, MariaDB, PostgreSQL, SQL Server** | Only the driver-name mapping (`db.system`), unit level. No query ran against a real server | **Not tested** |
| any | Octane (RoadRunner, FrankenPHP, Swoole) | any | Nothing ran with database spans under Octane. Octane requests go through the same request middleware, which resets database state at each request boundary as under PHP-FPM | **Not tested** |
| any | `queue:listen`, Horizon, queue drivers other than database | any | Nothing | Not tested |

**The tested PHP is not the latest patch.** php.net lists 8.4.29
(2026-12-17); 8.4.23 misses six releases. PHP 8.3, 8.5 and 8.6 are allowed
by the constraint but were **not run**.

## PHP-FPM and OPcache (measured, local)

Measured 2026-12-25. **Conditions:** PHP 8.4.23 FPM (static build; OPcache
is built in only in its "bulk" variant, so every row uses that binary with
`opcache.enable` 0 or 1, JIT off), macOS arm64, a FastCGI client on
127.0.0.1 and **no real web server**, `pm = static` with 2 workers, 2
requests in flight, 3 rounds of 8 s per case on a loaded shared machine
(1-minute load 22-39), Laravel 13.49.0, route `/ok`, loopback receiver,
`close_timeout` 0.5. Medians over the 3 rounds; deltas against "no package"
in the same round. Not production figures.

| Runtime | Variant | p50 ms | p95 ms | req/s | Worker RSS MiB | Δp95 ms | Δ req/s |
|---|---|---|---|---|---|---|---|
| FPM, no OPcache | no package | 67.61 | 97.34 | 28.0 | 31.4 | | |
| FPM, no OPcache | disabled | 80.59 | 109.59 | 23.9 | 33.9 | +16.84 | −14.6 % |
| FPM, no OPcache | enabled, traces 5 % | 73.78 | 139.76 | 24.2 | 34.4 | +47.50 | −13.6 % |
| FPM + OPcache | no package | 3.70 | 5.51 | 496 | 32.1 | | |
| FPM + OPcache | disabled | 4.20 | 7.22 | 421 | 32.0 | +1.91 | −15.0 % |
| FPM + OPcache | enabled, traces 5 % | 4.47 | 8.68 | 381 | 34.6 | +3.37 | −23.6 % |

* **Targets not met.** Against p95 overhead of at most max(2 ms, 5 %) and a
  throughput drop under 5 %: with OPcache the p95 target was met only with
  the package disabled (+1.91 ms median; one of three rounds was over), not
  when enabled, and the throughput target was not met in any variant.
  Without OPcache the rounds disagreed in sign, so those rows show noise
  more than cost.
* **The baseline varies by ±17 %** between rounds on this machine, so drops
  of 10-25 % show only a direction.
* **Absolute cost with OPcache** (p50): about +0.5 ms disabled and +0.8 ms
  at 5 % traces. This absolute cost is the stable figure; the req/s values
  and percentages depend on the load client (a single-threaded test client
  was the bottleneck). The p95 verdicts are marginal: an independent rerun
  measured +0.78 ms disabled and +2.10 ms at 5 % traces against the 2 ms
  limit.
* **Proxy caveat:** a FastCGI client on 127.0.0.1 was used, not nginx or
  Apache.
* **Memory:** about 0-3 MiB RSS per worker on a base of about 32 MiB.
* Use OPcache in production.

## Compatibility with the core

| `bugcapsule/laravel` | `bugcapsule/sdk` | Laravel | PHP |
|---|---|---|---|
| 0.1.0 | 0.1.0 | 12.x, 13.x | `^8.3` (tested 8.4.23) |

## Laravel versions (official)

Source: https://laravel.com/docs/13.x/releases, "Support Policy", read on
2026-12-24 ("bug fixes are provided for 18 months and security fixes are
provided for 2 years"). Latest releases from
https://repo.packagist.org/p2/laravel/framework.json, read the same day.

| Laravel | PHP (official) | Released | Bug fixes until | Security fixes until | Latest release | `bugcapsule/laravel` |
|---|---|---|---|---|---|---|
| 13 | 8.3 - 8.6 | 2026-03-17 | Q3 2027 | 2028-03-17 | 13.49.0 (2026-12-22) | Experimental (local), 13.49.0 only |
| 12 | 8.2 - 8.5 | 2025-02-24 | 2026-08-13 (ended) | 2027-02-24 | 12.78.0 (2026-12-22) | Experimental (local): package tests on 12.78.0, plus real `laravel/laravel` 12.12.2 applications (laravel/framework 12.78.0) for the queue scenarios and Octane on RoadRunner. Horizon, database spans and artisan commands: package tests only |
| 11 | 8.2 - 8.4 | 2024-03-12 | 2025-09-03 | 2026-03-12 (ended) | 11.57.2 | Not targeted |
| 10 | 8.1 - 8.3 | 2023-02-14 | 2024-08-06 | 2025-02-04 (ended) | 10.50.5 | Not targeted |

Laravel 14 is not released (yearly major releases, "~Q1").

## PHP versions (official)

Source: https://www.php.net/supported-versions.php and
https://www.php.net/releases/?json&version=8.N, read on 2026-12-24.

| PHP | Active support until | Security support until | Latest patch | `bugcapsule/laravel` |
|---|---|---|---|---|
| 8.6 | 2028-12-31 | 2030-12-31 | 8.6.1 (2026-12-17) | Proposed, untested |
| 8.5 | 2027-12-31 | 2029-12-31 | 8.5.14 (2026-12-17) | Proposed, untested |
| 8.4 | 2026-12-31 | 2028-12-31 | 8.4.29 (2026-12-17) | Experimental (local), 8.4.23 only |
| 8.3 | 2025-12-31 | 2027-12-31 | 8.3.38 (2026-12-17) | Proposed, untested (the package tests' lock file is resolved for PHP 8.3.0, but no PHP 8.3 runtime ran them) |
| 8.2 | ended | 2026-12-31 | | Not targeted |

## Packagist

On 2026-12-24, `bugcapsule/laravel` and `bugcapsule/sdk` returned "Package
not found" on packagist.org and the `bugcapsule` vendor had no packages.
The names are not reserved.

## Not included in this package version

Horizon's own events, tags and metrics, span links for queue jobs, queue drivers other than `database` (Redis only through Horizon), Laravel `Http` client spans,
log channels. Each is planned as a
separate integration and will get its own row here when tested.

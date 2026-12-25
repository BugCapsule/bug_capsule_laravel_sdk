# Support matrix: `bugcapsule/laravel`

Checked: **2026-12-24**. Package status: **experimental, local only, not
published.** Nothing on this page is a stable support claim.

The levels are the core's (see the core's `docs/support-matrix.md`):
**Proposed** (intended, not tested), **Experimental (local)** (tested
locally by this package's tests and a local Laravel project, no CI),
**Preview** (CI and an external project, after publishing is approved),
**Stable**.

## Requirements (from `composer.json`)

| Package | Constraint |
|---|---|
| `php` | `^8.3` |
| `bugcapsule/sdk` (core) | `^0.1.0-dev` (install the exact `0.1.0-dev`, see the README) |
| `illuminate/contracts`, `illuminate/http`, `illuminate/support` | `^12.0 \|\| ^13.0` |

The core requires PHP 8.3, so PHP 8.2 is excluded even though Laravel 12
allows it.

## What has actually been tested

| Laravel | PHP | SAPI | What ran | Level |
|---|---|---|---|---|
| laravel/framework **13.49.0** (symfony/http-foundation 7.4.27), with orchestra/testbench 11.5.1 | **8.4.23** (static CLI build, macOS arm64, no OPcache) | CLI, plus `php -S` and `artisan` child processes | The package's PHPUnit suite, 129 tests, in a Testbench application: provider discovery and `dont-discover`, config publish, `config:cache` without the environment, disabled and invalid config, hooks, HTTP transactions (success, 4xx, 5xx with and without exception, 404 unmatched, 405), exception reporting (`dontReport`, `report()`, manual capture then report counted once, two requests two occurrences), inbound `traceparent` on trusted and untrusted routes, an application-created client reused, a `max_execution_time` fatal reported once, a dead or hanging receiver adding at most one `close_timeout` per request, real `queue:work` runs (per-job scope and send, Laravel's `map()`, throttling and stop callbacks honoured, a custom worker class left alone, retries unchanged, `queue.enabled=false`, 600 jobs), an unrecognised `enabled` value turning the package off, a disabled app client adopted, a custom worker class (no per-job scope, send at the next loop, `diagnostics()['queue']` false), a dead receiver costing at most one `close_timeout` per failing job, idle retries of kept events every 10 s and delivery after the receiver recovers, removal with the core already gone compared with runs without the package | Experimental (local) |
| A real application from `laravel/laravel` **13.11.0** with laravel/framework **13.49.0** (symfony/http-foundation 8.2.2) | **8.4.23** | `php -S` (cli-server) as a web-SAPI stand-in, and CLI (`artisan`) | Install from a local core zip and a package copy; provider discovery; baseline run without the package compared with the package on (status, body and headers unchanged); HTTP and artisan capture; client cancellation; 48 concurrent requests on 4 server workers; provider registered by hand and auto-discovered at once (no duplicates); `config:cache` and `route:cache`; `BUGCAPSULE_ENABLED=false`; receiver down and hanging; invalid settings; inbound `traceparent`; secret canaries in query, headers, cookies, bearer token and body (none found on the wire, in `storage/`, `bootstrap/cache` or logs); uninstall and reinstall from the lock file; `queue:work` on the database driver (per-job events, no tag leak, retries unchanged, `queue.enabled=false`); a client created by the application in `register()` and in `boot()`; a real `php artisan serve`; an unrecognised `BUGCAPSULE_ENABLED` value turning the package off; uninstall with one `composer remove` for both packages; canaries in exception messages. All events checked against the shared contract | Experimental (local) |
| laravel/framework 13.x other than 13.49.0 | any | any | Nothing | Proposed |
| laravel/framework **12.78.0** (symfony/http-foundation 7.4.27), with orchestra/testbench 10.15.1 | **8.4.23** | CLI | The same package test suite as for 13.49.0 (129 tests). No real Laravel 12 application was run | Experimental (local), package tests only |
| laravel/framework 12.x other than 12.78.0 | any | any | Nothing | Proposed |
| Laravel 10, 11 | | | End of life upstream. Not allowed by `composer.json` | Not targeted |

| SAPI / lifecycle | Level | Notes |
|---|---|---|
| CLI (`artisan` commands) | Experimental (local) | Errors only, no transactions. See [lifecycle.md](lifecycle.md#artisan-commands-and-the-scheduler) |
| cli-server (`php -S`, `php artisan serve`) | Experimental (local) | The connection stays open during the final send |
| PHP-FPM | **Not tested** | No PHP-FPM runtime was available. Behaviour described from source only, see [lifecycle.md](lifecycle.md#php-fpm) |
| Apache mod_php, CGI, LiteSpeed | Not tested | |
| `queue:work` (database driver, one worker) | Experimental (local) | Per-job scope, Laravel decides what is reported, one send after each job. Package tests and a real application. No job transactions, retry metadata or producer trace yet |
| `queue:listen`, other queue drivers (Redis, SQS, ...), Horizon (`horizon:work`) | Not tested | |
| Octane (Swoole, RoadRunner, FrankenPHP) | **Not supported** | Turn the package off under Octane |
| `schedule:run`, `schedule:work` | Not tested | |

**The tested PHP is not the latest patch.** php.net lists 8.4.29
(2026-12-17); 8.4.23 misses six releases. PHP 8.3, 8.5 and 8.6 are allowed
by the constraint but were **not run**.

## Laravel versions (official)

Source: https://laravel.com/docs/13.x/releases, "Support Policy", read on
2026-12-24 ("bug fixes are provided for 18 months and security fixes are
provided for 2 years"). Latest releases from
https://repo.packagist.org/p2/laravel/framework.json, read the same day.

| Laravel | PHP (official) | Released | Bug fixes until | Security fixes until | Latest release | `bugcapsule/laravel` |
|---|---|---|---|---|---|---|
| 13 | 8.3 - 8.6 | 2026-03-17 | Q3 2027 | 2028-03-17 | 13.49.0 (2026-12-22) | Experimental (local), 13.49.0 only |
| 12 | 8.2 - 8.5 | 2025-02-24 | 2026-08-13 (ended) | 2027-02-24 | 12.78.0 (2026-12-22) | Experimental (local), package tests on 12.78.0 only |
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

Octane, Horizon, queue job transactions / retry metadata / producer-to-consumer
traces, the `bugcapsule:doctor` /
`bugcapsule:test` artisan commands and an `about` section, Eloquent and database spans, Laravel `Http` client spans,
log channels, transactions for artisan commands. Each is planned as a
separate integration and will get its own row here when tested.

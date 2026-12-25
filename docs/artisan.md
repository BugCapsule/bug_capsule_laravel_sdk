# Artisan integration

Checked: **2026-12-25**. Package status: **experimental, local only, not
published.** The command names, options and config keys below may still
change.

`bugcapsule/laravel` adds these for the console:

* **Command transactions**: one transaction per artisan command, with the
  command's name, duration, result and exit code. Errors raised in the
  command are linked to it.
* **`php artisan bugcapsule:doctor`**: shows the package's state. It never
  prints the ingest key or the URL and never sends anything.
* **`php artisan bugcapsule:test`**: sends one synthetic event, only when
  you ask for it with a flag.
* A **BugCapsule** section in `php artisan about`.

## Contents

* [Tested versions](#tested-versions)
* [Install](#install)
* [Configuration and defaults](#configuration-and-defaults)
* [Minimal example](#minimal-example)
* [`bugcapsule:doctor`](#bugcapsuledoctor)
* [`bugcapsule:test`](#bugcapsuletest)
* [`php artisan about`](#php-artisan-about)
* [Command transactions](#command-transactions)
* [Errors and tracing](#errors-and-tracing)
* [Privacy](#privacy)
* [Concurrency](#concurrency)
* [Shutdown and the send bound](#shutdown-and-the-send-bound)
* [Failure cases](#failure-cases)
* [Cancellation limits](#cancellation-limits)
* [Performance](#performance)
* [Troubleshooting](#troubleshooting)
* [Verify your setup](#verify-your-setup)
* [Disable, remove, roll back](#disable-remove-roll-back)
* [Upgrade](#upgrade)
* [Changelog](#changelog)

## Tested versions

| | Required | Tested (local, experimental) |
|---|---|---|
| PHP | `^8.3` | **8.4.23** only (CLI, macOS arm64) |
| Laravel | `illuminate/*` `^12.0 \|\| ^13.0`, now including `illuminate/console` | laravel/framework **13.49.0**: package tests and a real `laravel/laravel` 13.11.0 application. laravel/framework **12.78.0**: package tests only |

* PHP 8.3, 8.5 and 8.6 are allowed by the constraint but were **not run**.
* No real Laravel 12 application was run with the Artisan integration.
* Signal handling was tested on macOS with the `pcntl` extension loaded.
  Without `pcntl` (for example on Windows) commands cannot trap signals,
  see [Cancellation limits](#cancellation-limits).
* Artisan, `doctor`, `test` and `about` are CLI only. PHP-FPM does not
  apply to them.

Full table: [support-matrix.md](support-matrix.md).

## Install

Nothing extra. The commands and the command transactions are part of
`bugcapsule/laravel`; install the package as described in the
[README](../README.md#install). The package now requires
`illuminate/console` `^12.0 || ^13.0`, which every Laravel application
already has through `laravel/framework`.

The commands are registered only when PHP runs in the console. They are
there also when the package is disabled, so `doctor` can tell you why it is
off.

## Configuration and defaults

| Key | Variable | Default | Meaning |
|---|---|---|---|
| `console.enabled` | `BUGCAPSULE_CONSOLE_ENABLED` | `true` | `false`, `0`, `off` or `no` turns command transactions off; errors are still reported. An empty value keeps the default. Any other value keeps them **on**, with the warning `console.enabled must be a boolean; using true`. Note: this fails open, unlike `BUGCAPSULE_ENABLED`, where an unrecognised value turns the whole package **off**. `doctor`, `test` and `about` stay available either way |
| `console.exclude` | none (published config only) | see below | Commands that get no transaction |

The default `console` block in `config/bugcapsule.php`:

```php
'console' => [
    'enabled' => env('BUGCAPSULE_CONSOLE_ENABLED', true),
    'exclude' => [
        'queue:work', 'queue:listen', 'horizon', 'horizon:*', 'octane:*',
        'schedule:work', 'serve', 'tinker', 'pail', 'reverb:start',
    ],
],
```

These are commands that run for a long time; one transaction for the
whole life of a worker would not be useful.

* Entries are command-name patterns: `*` matches any characters, matching
  is case-sensitive (Laravel's `Str::is()`). A comma-separated string such
  as `"app:import,reports:*"` is accepted too.
* At most 100 entries (the rest are ignored with a warning), each 1-200
  characters of `A-Z a-z 0-9 : . _ - *`. An invalid entry is ignored with
  the warning `console.exclude[<i>] must be a command-name pattern;
  ignored`: the index only, never the value. A value that is neither a
  list nor a string falls back to the default list, with a warning.
* Your list **replaces** the default list. Keep the long-running commands
  in it.
* `[]` excludes nothing except the built-in rule: `bugcapsule:*` is always
  excluded, so `doctor` and `test` never create a transaction.
* A published `config/bugcapsule.php` from before this version has no
  `console` block; then the defaults above apply. To change them, add the
  block to your published file.

`traces_sample_rate` (default `0`) decides which command transactions are
sent, as for HTTP requests. With the default, only errors are sent; they
still carry the command's trace id. If your application created the client
itself with `BugCapsule::init()`, its own `tracesSampleRate` option applies
(0 when you leave it out), not `BUGCAPSULE_TRACES_SAMPLE_RATE`.

Every command that is not excluded is tracked, including Laravel's own
(`migrate`, `config:cache`, `about`, ...). With a sample rate of 1 each of
them sends a transaction.

After changing the config run `php artisan config:cache` again if you cache
it (see the README, [Config cache](../README.md#config-cache)).

## Minimal example

This needs no BugCapsule account and sends nothing out of your machine. It
uses the core's example receiver, which prints counts and eventIds only.

1. Append two synthetic commands to `routes/console.php` (a new Laravel
   app's file already imports `Artisan`; otherwise add
   `use Illuminate\Support\Facades\Artisan;` at the top):

   ```php
   Artisan::command('demo:ok', function () {
       $this->info('done');
   });

   Artisan::command('demo:fail', function () {
       throw new RuntimeException('synthetic demo error');
   });
   ```

2. In another terminal, from your project, start the receiver:

   ```sh
   php -S 127.0.0.1:8787 vendor/bugcapsule/sdk/examples/local-receiver.php
   ```

3. Add synthetic settings to your local `.env` (a made-up key, a loopback
   receiver):

   ```sh
   BUGCAPSULE_INGEST_KEY=bc_test_synthetic_0001
   BUGCAPSULE_SERVICE=checkout
   BUGCAPSULE_URL=http://127.0.0.1:8787
   BUGCAPSULE_TRACES_SAMPLE_RATE=1
   ```

   `APP_ENV` must not be `testing` (see
   [No transaction for a command](#no-transaction-for-a-command)).

4. Check the setup:

   ```sh
   php artisan config:clear
   php artisan bugcapsule:doctor
   ```

   Expected: exit code 0 and, among other lines:

   ```text
   BugCapsule doctor
   Status: healthy
   Ingest key: set
   URL: custom (loopback)
   Console commands: on
   ...
   Nothing was sent.
   ```

   `config:clear` is itself a command, so the receiver prints a line for its
   transaction (`items=1 types=transaction`). `doctor` sends nothing.

5. Send one test event:

   ```sh
   php artisan bugcapsule:test --local
   ```

   Expected: exit code 0,

   ```text
   Event ID: <uuid>
   Delivery: accepted
   ```

   and the receiver prints `items=1 types=event ... eventIds=<the same uuid>`.

6. Run the demo commands:

   ```sh
   php artisan demo:ok; echo "exit $?"
   php artisan demo:fail; echo "exit $?"
   ```

   Expected: `done` and `exit 0`, then Laravel's usual error output for
   `RuntimeException` and `exit 1`, exactly as without the package. The
   receiver prints `items=1 types=transaction` for `demo:ok` and
   `items=2 types=event,transaction` for `demo:fail`: the error event and
   the command's transaction, sent together when the process ends.

Remove the demo commands and the four `.env` lines afterwards.

## `bugcapsule:doctor`

```sh
php artisan bugcapsule:doctor
php artisan bugcapsule:doctor --json
```

It only reads the package's state: no flush, no network, nothing sent.
Exit code `0` when the package is enabled, the client is active and there
are no errors (warnings do not change it); `1` when it is off or has
problems.

Example (synthetic settings as in the [Minimal example](#minimal-example)):

```text
BugCapsule doctor
Status: healthy
Enabled: yes
Active: yes
Client: package
Service: set
Environment: set
Release: not set
Ingest key: set
URL: custom (loopback)
HTTP requests: on
Exceptions: on
Queue workers: on
Console commands: on
Traces sample rate: 1
Queue: 0 items, 0 bytes
Counters: captured 0, queued 0, sent 0, rejected 0, dropped 0
Transport: http (active)
Versions: PHP 8.4.23, Laravel 13.49.0, bugcapsule/laravel 0.1.0-dev, bugcapsule/sdk 0.1.0-dev
Warnings: none
Errors: none
Notes: none
Nothing was sent.
```

| Line | Values | Meaning |
|---|---|---|
| `Status` | `healthy`, `off`, `problems` | |
| `Enabled` | `yes`, `no` | `BUGCAPSULE_ENABLED` |
| `Active` | `yes`, `no` | A client exists and can capture |
| `Client` | `package`, `application`, `none` | Who created the active client (see the README, [Your own client](../README.md#your-own-client)); `none` when no client is active, also when one exists but is inactive (for example the key is missing) |
| `Service`, `Environment`, `Release` | `set`, `not set`; `Release` also `rejected` | Never the value. `Environment` is `set` also when it comes from `APP_ENV`. `Release` `rejected`: configured, but dropped by the core as invalid (see `Warnings`); this alone does not make the status unhealthy |
| `Ingest key` | `set`, `not set`, `rejected` | `rejected`: the core refuses its format. Never the value |
| `URL` | `default`, `custom (loopback)`, `custom (remote)`, `rejected` | Never the value. `default` is BugCapsule's own URL. Loopback is `127.0.0.0/8`, `localhost` and `[::1]`. `rejected`: the core refuses it (for example plain `http` to a remote host) |
| `HTTP requests`, `Exceptions`, `Queue workers`, `Console commands` | `on`, `off` | Whether each part is actually active |
| `Traces sample rate` | number | |
| `Queue`, `Counters` | numbers | Of the `doctor` process itself, so normally 0. They are not the counters of your web or worker processes |
| `Transport` | kind and state, or `none` | |
| `Versions` | PHP, Laravel, `bugcapsule/laravel`, `bugcapsule/sdk` | |
| `Warnings`, `Errors`, `Notes` | `none`, or one `- <text>` line each | Config key names, never values, for example `ingestKey is missing (option or BUGCAPSULE_INGEST_KEY)` or `url must use https (plain http is allowed only for loopback hosts)` |

`--json` prints one JSON object with the same information: `status`,
`healthy`, `enabled`, `active`, `clientSource`, `service`, `environment`,
`release` (`set`, `not set` or `rejected`), `ingestKey`, `url`, `integrations` (`http`, `reportExceptions`,
`queue`, `console`), `tracesSampleRate`, `queue` (`items`, `bytes`),
`counters` (`captured`, `queued`, `sent`, `rejected`, `dropped`),
`transport` (`kind`, `state`, or `null`), `warnings`, `errors`, `notes`,
`versions` (`php`, `laravel`, `package`, `sdk`) and `sent` (always
`false`).

`doctor` does not test the connection; use `bugcapsule:test` for that.

## `bugcapsule:test`

```sh
php artisan bugcapsule:test --local   # only to a loopback URL
php artisan bugcapsule:test --send    # to the configured URL, including BugCapsule itself
```

| Invocation | Result | Exit |
|---|---|---|
| no flag, or both flags | usage text, `Nothing was sent.` | `2` |
| not the process's own top-level command: started from code with `Artisan::call()` (array or string form), `Kernel::call()`, `$this->call()` or `$this->callSilent()`, from another command, an HTTP request, a queue job, tinker or a test's `$this->artisan()`; a nested `Kernel::handle()`; or a lifecycle hook after the command finished (a `CommandFinished` or `Terminating` listener, an `app()->terminating()` callback, a `whenCommandLifecycleIsLongerThan()` handler) | `Refused: bugcapsule:test runs only as its own command (php artisan bugcapsule:test --local\|--send), not from code or from another command. Nothing was sent.` Nothing is captured or flushed, and the client stays open | `1` |
| the console kernel runs a command, but Laravel sent no command events (always under `APP_ENV=testing`, also for a direct `php artisan bugcapsule:test`) | `Refused: bugcapsule:test cannot confirm that it runs as its own command, because Laravel sent no command events (it sends none under APP_ENV=testing). Run it with another APP_ENV. Nothing was sent.` | `1` |
| package disabled, client not active, or core missing | `BugCapsule is off (<reason>). Nothing was sent.` | `1` |
| `--local`, and the URL is not loopback (BugCapsule's default URL or a remote one) | `Refused: --local sends only to a loopback URL (127.0.0.0/8, ::1, localhost); the configured URL is <default or custom (remote)>. Nothing was sent.` | `1` |
| `--local` with a loopback URL, or `--send` | one event is sent, waiting at most `close_timeout` | `0` when accepted, else `1` |

After sending it prints:

```text
Event ID: <uuid>
Delivery: accepted
```

or `Delivery: failed (<reason>)`, where the reason is one of:

* `dropped: <reason>`: the core did not queue the event, for example
  because your `before_send` returned `null`;
* `rejected by the receiver`;
* `not delivered: <transport reason>`, for example `network` or `timeout`;
* `not delivered: kept for a retry, which bugcapsule:test does not wait
  for`: the event was still waiting for a retry when the command stopped
  (for example the receiver refused the connection or did not answer
  within `close_timeout`).

The event is synthetic: exception type
`BugCapsule\Laravel\Console\TestEvent`, message
`BugCapsule test event (bugcapsule:test)` (sent as `[filtered]` like every
exception message), mechanism `manual` (handled), tag
`bugcapsule.test=true`. Your `before_send` hook runs on it as on any event.

Run it as its own command (`php artisan bugcapsule:test ...`). Started
from code (any `Artisan::call()` or `Kernel::call()` form, `$this->call()`,
a request, a job, tinker) or from a lifecycle hook after the command
finished, it refuses, so it never closes the client while a command runs.
Under `APP_ENV=testing` Laravel sends no command events, so it cannot
confirm a direct run and refuses; run it with another `APP_ENV`. As a scheduled command (`Schedule::command('bugcapsule:test
--local')`) it runs normally, because `schedule:run` starts it as its own
process.

After the attempt the package's client is closed and nothing is retried at
exit, so an unreachable receiver costs at most one `close_timeout`. If your
application created the client itself, the command does not close it; the
core may then retry a failed event once more at exit (one more
`close_timeout`).

`--send` sends to whatever URL is configured. When `BUGCAPSULE_URL` is not
set that is BugCapsule itself, with your real ingest key; use it on purpose
only.

## `php artisan about`

`about` gets a **BugCapsule** section with the rows `Active`, `Client`,
`Console commands`, `Enabled`, `Exceptions`, `HTTP requests`,
`Ingest key`, `Queue workers`, `Traces sample rate`, `URL` and `Version`
(Laravel prints them sorted). The values are the same states as in
`doctor`, never the key or the URL. The section is computed only when
`about` runs; it creates no client and sends nothing.

```sh
php artisan about --only=bugcapsule
php artisan about --json
```

`--json` puts the section under the key `bug_capsule` (Laravel snake-cases
section names), with the keys `enabled`, `active`, `client`, `ingest_key`,
`url`, `http_requests`, `exceptions`, `queue_workers`, `console_commands`,
`traces_sample_rate` and `version`.

`about` is a normal command, so it gets a command transaction itself.

## Command transactions

### When a command gets one

A command gets a transaction only when all of these hold:

* the package is active and `console.enabled` is on;
* PHP runs in the console;
* the command is not excluded (`console.exclude`, or `bugcapsule:*`);
* it is not run inside an HTTP request handled by the package;
* it is not run inside a `queue:work` job.

The package listens to Laravel's `CommandStarting` and `CommandFinished`
events and to the console kernel's terminating step. Laravel does **not**
fire the command events while `APP_ENV=testing`, so then no command gets a
transaction; exceptions are still reported, without a trace.

A command that does not exist fires no event and gets no transaction.
Laravel still reports its `CommandNotFoundException`, as without the
package, and that event has no trace.

### What it contains

| Field | Value |
|---|---|
| name | The resolved command name, for example `migrate` or `app:sync-orders`, after Symfony has resolved abbreviations and aliases. A name outside `[A-Za-z0-9][A-Za-z0-9:._-]{0,99}` becomes `<unknown>` |
| op | `cli` |
| status | `ok` for exit code 0; `internal_error` when an exception escaped the command or a fatal error happened; `unknown` for any other non-zero exit code; `cancelled` when the process left the command early (`exit()` inside the command, or a trapped signal whose handler calls `exit()`). A trapped signal whose handler only returns lets the command finish, and the status follows its exit code |
| tag `cli.exit_code` | The exit code as a string. Missing when the process left before the command returned (`exit()`, a trapped signal, a fatal error) |
| tag `framework` | `laravel`, as on HTTP request transactions |
| tag `service.name` | From your config |
| duration | From `CommandStarting` to the end below |

There are no other tags: never the arguments, options or environment.
Nested child spans carry no tags.

### When it ends

* `php artisan <command>`: at the console kernel's terminating step, after
  Laravel has reported an escaping exception.
* `Artisan::call()` outside a running command (from a script, for example):
  at `CommandFinished`. If that command throws, the transaction is
  `unknown` with `cli.exit_code` `1`, not `internal_error`.
* `exit()` inside the command, or a trapped signal that exits: at PHP
  shutdown, as `cancelled`, before the core's final send.

### Nested calls

* `Artisan::call()` or `Artisan::callSilent()` inside a tracked command
  gives no second transaction. Each nested call is one child span with op
  `cli`, the nested command's name as description, and status `ok` or
  `unknown`.
* `$this->call()` / `$this->callSilent()` inside a command do not go
  through Laravel's command events: nothing is recorded for them.
* Nested calls inside an excluded or untracked command get nothing.
* Commands started by a lifecycle hook after the command finished
  (`CommandFinished` or `Terminating` listeners, terminating callbacks)
  get no transaction or span of their own; the command's transaction keeps
  its status.

### Where it does not apply

* **Long-running commands** in `console.exclude`: by default `queue:work`,
  `queue:listen`, Horizon, Octane, `schedule:work`, `serve`, `tinker`,
  `pail` and `reverb:start`. `queue:work` jobs keep their per-job scope
  (README, [Queue workers](../README.md#queue-workers)).
* **`Artisan::call()` from an HTTP request**: no command transaction and no
  span; only the request's transaction.
* **`Artisan::call()` from a `queue:work` job**: no command transaction and
  no span, also when you remove `queue:work` from `console.exclude`.

### Scheduled tasks

* `schedule:run` is a command and gets a transaction (unless you exclude
  it). Its status is `ok` when it finished, even if a task failed.
* Commands scheduled with `Schedule::command()` run in child processes:
  each gets its own transaction there, with its own trace, not linked to
  `schedule:run`.
* Closures and jobs scheduled with `Schedule::call()` / `job()` run inside
  `schedule:run`: no transaction of their own; their errors are linked to
  the `schedule:run` transaction. When a scheduled command fails, Laravel
  itself reports an exception in `schedule:run`, so you get that event
  linked to `schedule:run` too.
* `schedule:work` is excluded by default (it runs `schedule:run` in child
  processes every minute, and those are tracked).
* Detecting a missed schedule needs an external monitor; the SDK cannot see
  a run that never started.

## Errors and tracing

* An exception that escapes a command is reported by Laravel's console
  kernel to the exception handler and captured **once**, with
  `mechanism.data.source` `console` (mechanism type `middleware`, as
  explained in the README). The exit code and Laravel's error output are
  unchanged.
* From `CommandStarting` until the kernel terminates, every event captured
  in the process carries the command transaction's `contexts.trace`
  (`traceId`, `spanId`): the escaping exception, `report($e)` calls and
  your own `BugCapsule::captureException()`. A `report($e)` that you handle
  inside the command does not change the command's status.
* Events captured after the command ended are not linked to it.
* With `traces_sample_rate` 0 the transaction is not sent, but its trace id
  is still on the errors.
* The command transaction is **not** the core's *active span*:
  `BugCapsule::startSpan()` and `BugCapsule::getTraceparent()` inside a
  command do not see it, so spans you start yourself are not its children,
  and outgoing requests from the command do not carry its trace.

### Your own transaction inside a command

If the command's code opens its own transaction (`BugCapsule::startJob()`
or `BugCapsule::startTransaction()`, for example to get database spans in
a command), the command sends **two transactions, in separate traces**:

* your transaction, which holds the database query spans;
* the package's `cli` transaction for the command, with no spans.

An error that escapes your transaction (reported by Laravel's console
kernel) is linked to the package's `cli` transaction (its trace id);
errors you `report()` or capture while your transaction is open are
linked to yours. With a sample rate above 0 this doubles the transactions
of those commands. To get one transaction:

* add the command to `console.exclude`, so only your transaction is sent;
  an error that escapes your transaction is then sent without a trace (see
  [The error has no trace](#the-error-has-no-trace));
* or remove your own transaction and rely on the package's (it has the
  name, status and exit code, but no query spans).

Linking the two (your transaction joining the command's trace) is planned
for a later version.

## Privacy

Command transactions record the command name, timing, status and exit code
only. They never read or send:

* argv, arguments, options or their values, interactive input;
* environment variables;
* the command's output.

This was checked with canary values in an option, an argument, an
environment variable and the ingest key: none appeared in what was sent,
in `diagnostics()`, or in `doctor`, `about` and `test` output.

`doctor` and `about` print states (`set`, `not set`, `rejected`,
`default`, `custom (loopback)`, ...), never the ingest key, the URL or the
service, environment and release values. Warnings name config keys and
indexes, never values. Exception messages are sent as `[filtered]` by the
core, as everywhere else.

## Concurrency

Every artisan process has its own client, queue and transaction; parallel
`php artisan` processes share nothing. In the package tests, four failing
commands started in parallel gave exactly four transactions with four
different trace ids and four events, each linked to its own command.
Sequential commands in one process (for example several `Artisan::call()`
from a script) each get their own trace.

## Shutdown and the send bound

There is no send per command. The core's shutdown hook sends once when the
PHP process ends, within one `close_timeout` (default 0.5 s, at most 2 s,
`BUGCAPSULE_CLOSE_TIMEOUT`). A slow or unreachable BugCapsule therefore adds
at most about one `close_timeout` to the end of an artisan process. The
exit code and output stay the same.

Measured with a receiver that accepts connections but never answers and
`close_timeout` 0.5: a successful, a failing and a nested command each
ended about 0.49-0.51 s later than without the package (package tests,
Laravel 13 and 12). `bugcapsule:test --local` reported
`Delivery: failed (not delivered: kept for a retry, which bugcapsule:test
does not wait for)` after about one `close_timeout`. `doctor` did not wait for the receiver.

## Failure cases

| Case | What happens |
|---|---|
| Receiver unreachable or hanging | Exit code and output unchanged; the process ends at most about one `close_timeout` later. `bugcapsule:test` prints `Delivery: failed (...)` and exits 1 |
| Invalid settings (missing key or service, invalid URL, unresolvable hook) | No client; commands run as without the package. `doctor` shows `Status: problems` and the reason under `Errors`, exit 1. `bugcapsule:test` exits 1 with `BugCapsule is off (the client is not active; run bugcapsule:doctor)` |
| `BUGCAPSULE_ENABLED=false` | Nothing is captured or sent. `doctor` shows `Status: off`, exit 1. `bugcapsule:test` exits 1 with `BugCapsule is off (the package is disabled)` |
| `BUGCAPSULE_CONSOLE_ENABLED=false` | No command transactions; errors in commands are still reported (without a trace). `doctor` shows `Console commands: off` |
| Unrecognised `BUGCAPSULE_CONSOLE_ENABLED` value | Transactions stay on; warning `console.enabled must be a boolean; using true` |
| Invalid `console.exclude` entry | Ignored, with a warning naming its index |

## Cancellation limits

* **SIGINT (Ctrl+C) and SIGTERM, not trapped by the command:** Laravel
  turns off Symfony's console signal handling, so PHP's default action ends
  the process at once and no shutdown code runs. The command transaction
  and any events still waiting are **lost**. The exit code and output are
  the same as without the package; the package installs no signal handler.
* **Signals the command traps** (Laravel's `$this->trap()`, which needs the
  `pcntl` extension) **and then exits:** the transaction ends as
  `cancelled`, without `cli.exit_code`, and is sent at shutdown. The exit
  code is the one your handler chose (tested: `exit(128 + $signal)` gave
  130 for SIGINT and 143 for SIGTERM, as without the package).
* **Signals the command traps and then returns from** (the handler only
  sets a flag, and the command stops and returns its own code): the
  command ends normally, so the status follows the exit code, for example
  `unknown` with `cli.exit_code` `130`.
* **`timeout(1)`** sends SIGTERM by default: as above, nothing is sent
  unless the command traps it. With `timeout -k` (or `-s KILL`) the
  process gets SIGKILL, which cannot be trapped.
* **`kill -9` and the out-of-memory killer:** nothing is sent.
* **`exit()` inside a command:** the transaction ends at shutdown as
  `cancelled`, without `cli.exit_code`; the exit code is kept.
* **`max_execution_time` / `set_time_limit()` reached** (it is unlimited for
  the CLI by default): Laravel reports the fatal error once, the event is
  linked to the command, and the transaction is `internal_error`.
* If your application created its own core client **before** the
  package's provider registered (rare), a transaction left open by `exit()`
  is lost.

## Performance

* Per command: three event listeners (`CommandStarting`, `CommandFinished`
  and the kernel's terminating step), one transaction object kept in memory,
  and child spans for nested `Artisan::call()`. Nothing is sent during the
  command.
* At the end of the process: one send, only when something was captured
  or a transaction was sampled, bounded by `close_timeout`. With the
  default `traces_sample_rate` 0 a successful command sends nothing.
* A fast command that runs very often (for example from cron every few
  seconds) pays that final send every time when sampled. Lower
  `traces_sample_rate` or exclude the command.
* The overhead with a healthy receiver was not benchmarked. Only the
  bound with a hanging receiver was measured (see
  [Shutdown and the send bound](#shutdown-and-the-send-bound)).

## Troubleshooting

### No transaction for a command

1. `php artisan bugcapsule:doctor`: `Status` must be `healthy` and
   `Console commands` `on`.
2. `traces_sample_rate` is 0 (the default): transactions are not sent.
3. The command matches `console.exclude`, or is a `bugcapsule:*` command.
4. `APP_ENV=testing`: Laravel fires no command events (and
   `bugcapsule:test` refuses, with its own message).
5. The command was run with `$this->call()` from another command (no
   events), from an HTTP request or from a queue job.
6. The command does not exist (`CommandNotFoundException`).
7. The process was killed by a signal it did not trap, `kill -9` or
   `timeout`.
8. A cached config holds old values: `php artisan config:clear`.

### The error has no trace

The command was excluded, `console.enabled` is off, `APP_ENV` is
`testing`, or the command does not exist.

### Spans I start in a command are not under the command

Expected: the command transaction is not the core's active span (see
[Errors and tracing](#errors-and-tracing)). A transaction you open
yourself is sent as a second transaction in its own trace; see
[Your own transaction inside a command](#your-own-transaction-inside-a-command).

### `bugcapsule:test --local` is refused

`BUGCAPSULE_URL` is not set (so BugCapsule's default URL applies) or is not
a loopback URL. Point it at your local receiver, or use `--send` to send to
the configured URL on purpose.

### `bugcapsule:test` says `not delivered: kept for a retry...`

The receiver did not answer in time or refused the connection. Check that it runs and that the URL
and port are right; `doctor` shows whether the URL is `custom (loopback)`.

### The same error appears twice

See the README, [Troubleshooting](../README.md#troubleshooting).

## Verify your setup

1. `php artisan bugcapsule:doctor`: exit 0 and `Status: healthy`.
2. With a local receiver: `php artisan bugcapsule:test --local`: exit 0,
   `Delivery: accepted`, and the receiver shows the same eventId.
3. `php artisan about --only=bugcapsule` shows the section without the key
   or the URL.
4. Run a failing demo command with `BUGCAPSULE_TRACES_SAMPLE_RATE=1`: the
   receiver gets one event and one transaction in one envelope.
5. In CI, keep `BUGCAPSULE_ENABLED=false`; `doctor` then exits 1 with
   `Status: off`, so do not use it as a CI gate there.

## Disable, remove, roll back

* **Command transactions only:** `BUGCAPSULE_CONSOLE_ENABLED=false` (errors
  are still reported), or add the command to `console.exclude`.
* **The whole package:** `BUGCAPSULE_ENABLED=false`. The `bugcapsule:*`
  commands stay registered; `doctor` then says `Status: off`.
* Run `php artisan config:cache` again if you cache the config; restart
  long-running workers.
* **Remove:** see the README, [Uninstall](../README.md#uninstall). After
  `composer remove`, the `bugcapsule:*` commands and the `about` section
  are gone; remove calls to them from your scripts, CI and deploy hooks
  first.
* **Roll back to the version without Artisan support:** see the README,
  [Rollback](../README.md#rollback). A `console` block left in your
  published config is ignored by older versions.

## Upgrade

From the version without Artisan support:

* Command transactions are **on** by default. They are sent only when
  `traces_sample_rate` is above 0, but with a rate above 0 every artisan
  command (`migrate`, `config:cache`, cron jobs, ...) now sends a
  transaction. Set `BUGCAPSULE_CONSOLE_ENABLED=false` first if you do not
  want that.
* If your commands already open their own transaction, each run now sends
  two transactions in separate traces; an error that escapes your
  transaction links to the package's one. See
  [Your own transaction inside a command](#your-own-transaction-inside-a-command).
* Errors raised in commands now carry `contexts.trace`, whatever the
  sample rate. A `before_send` hook that looks at the trace sees it.
* A published `config/bugcapsule.php` without a `console` block uses the
  defaults.
* `illuminate/console` `^12.0 || ^13.0` is now required (part of
  `laravel/framework`).

## Changelog

See [CHANGELOG.md](../CHANGELOG.md) (Unreleased: Artisan command
transactions, `bugcapsule:doctor`, `bugcapsule:test`, `about`).

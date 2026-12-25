<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Console;

use BugCapsule\Client;
use BugCapsule\Laravel\Integration;
use BugCapsule\Scope;
use BugCapsule\Tracing\Span;
use BugCapsule\Tracing\Transaction;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Str;

/**
 * One "cli" transaction per top-level artisan command, driven by
 * Laravel's CommandStarting / CommandFinished events and the console
 * kernel's Terminating event.
 *
 * Laravel's kernel reports a command's exception only after CommandFinished
 * (Symfony dispatches its terminate event, then rethrows to the kernel,
 * which reports and renders). So a command run by the kernel (handle())
 * stays open until the kernel's terminate(); its trace id and span id sit
 * in the scope's trace context from CommandStarting on, which links every
 * event captured meanwhile (including that late report) to it. The core
 * SDK cannot make a span active without a callback, so this transaction is
 * not the core's active span (startSpan()/getTraceparent() inside a command
 * do not see it).
 *
 * Nested Artisan::call() inside a tracked command: one child span (op
 * "cli", description = command name), never a second transaction.
 *
 * Collected: the command name (as resolved by Symfony), the exit code, the
 * duration. Never argv, arguments, options, input values or environment.
 *
 * The process can leave a command without CommandFinished: exit() inside
 * it (also from a signal handler the command installed with trap() or
 * SignalableCommandInterface), or a fatal error. A shutdown function,
 * registered once per process before the core SDK's own (see
 * registerShutdown()), ends such a transaction ("cancelled", or
 * "internal_error" after a fatal error) so it is part of the core's final
 * flush. Laravel turns Symfony's default signal handling off, so a plain
 * SIGINT/SIGTERM ends PHP without shutdown functions: that transaction is
 * lost, as is anything else still queued (the same without this package).
 * Nothing here installs signal handlers, flushes, or changes exit codes;
 * nothing throws into the host.
 *
 * @internal Listener target of the service provider.
 */
final class CommandTransactions
{
    public const OP = 'cli';
    public const UNKNOWN = '<unknown>';
    public const EXIT_CODE_TAG = 'cli.exit_code';
    /** Always excluded: the package's own commands (doctor, test) never create a transaction. */
    public const OWN_COMMANDS = 'bugcapsule:*';
    private const NAME = '/^[A-Za-z0-9][A-Za-z0-9:._-]{0,99}$/D';
    private const FATAL = \E_ERROR | \E_PARSE | \E_CORE_ERROR | \E_COMPILE_ERROR | \E_USER_ERROR;

    /** @var \WeakMap<self, true>|null trackers ended at shutdown */
    private static ?\WeakMap $live = null;
    private static bool $shutdownRegistered = false;

    private ?Transaction $tx = null;
    private ?Client $client = null;
    /** @var array{traceId: string, spanId: string}|null the scope's trace context before the command */
    private ?array $previousTrace = null;
    /**
     * Open CommandStarting frames, outermost first: the transaction, a
     * nested call's span, or "skip" (excluded / untracked, and everything
     * nested in it).
     * @var list<array{kind: 'tx'|'span'|'skip', span: ?Span}>
     */
    private array $frames = [];
    /** CommandFinished came; waiting for the kernel's terminate (the kernel's report comes in between). */
    private bool $pending = false;
    /** The kernel reported an exception for the command (status internal_error). */
    private bool $failed = false;
    private ?int $exitCode = null;
    /** commandStartedAt of the kernel handle() that started the transaction. */
    private ?object $handle = null;

    public function __construct(private readonly Integration $integration, private readonly Container $app)
    {
        self::live()[$this] = true;
    }

    /**
     * Registers the process-wide shutdown function, once. Called from the
     * provider's register(), i.e. before the core SDK's client (and its
     * shutdown hook) exists, so this runs first at exit.
     */
    public static function registerShutdown(): void
    {
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'onShutdown']);
        }
    }

    /** @internal shutdown function */
    public static function onShutdown(): void
    {
        foreach (self::live() as $tracker => $_) {
            $tracker->shutdown();
        }
    }

    /** CommandStarting. */
    public function starting(mixed $command): void
    {
        try {
            if ($this->frames === [] && $this->tx !== null) {
                if ($this->pending && $this->handle !== null && $this->handle === RunningCommands::handleStartedAt($this->app)) {
                    // Started by a lifecycle hook of the command that just
                    // finished (CommandFinished or Terminating listener,
                    // terminating callback): it belongs to that command,
                    // whose transaction waits for the kernel's report.
                    $this->frames[] = ['kind' => 'skip', 'span' => null];

                    return;
                }
                // The previous command was never terminated by the kernel
                // (handle() without terminate()): end it first.
                $this->end(null);
            }
            $name = self::name($command);
            if ($this->frames !== []) {
                $parent = $this->frames[\count($this->frames) - 1];
                // A call from a queue job or an HTTP request run inside a
                // tracked command (e.g. an un-excluded queue:work) belongs
                // to that job or request, not to the command.
                if ($parent['kind'] === 'skip' || $this->tx === null || $this->integration->inJob() || $this->integration->inRequest()) {
                    $this->frames[] = ['kind' => 'skip', 'span' => null];

                    return;
                }
                $this->frames[] = ['kind' => 'span', 'span' => $this->tx->startChild(self::OP, $name)];

                return;
            }
            $client = $this->integration->client();
            if ($client === null || !$client->isEnabled() || !$this->tracks($name)) {
                $this->frames[] = ['kind' => 'skip', 'span' => null];

                return;
            }
            // Same framework tag as the HTTP request transactions (TraceRequests).
            $tx = $client->startTransaction(['name' => $name, 'op' => self::OP, 'tags' => ['framework' => Integration::FRAMEWORK_TAG]]);
            $this->previousTrace = $client->currentScope()->snapshot()['trace'];
            $client->configureScope(static function (Scope $scope) use ($tx): void {
                $scope->setTraceContext($tx->traceId, $tx->linkId());
            });
            $this->tx = $tx;
            $this->client = $client;
            $this->handle = RunningCommands::handleStartedAt($this->app);
            $this->pending = false;
            $this->failed = false;
            $this->exitCode = null;
            $this->frames[] = ['kind' => 'tx', 'span' => $tx];
        } catch (\Throwable) {
            // never break the command
        }
    }

    /** CommandFinished. */
    public function finished(mixed $command, mixed $exitCode): void
    {
        try {
            $frame = array_pop($this->frames);
            if ($frame === null || $frame['kind'] === 'skip') {
                return;
            }
            $code = \is_int($exitCode) ? $exitCode : null;
            if ($frame['kind'] === 'span') {
                $frame['span']?->setStatus($code === 0 ? 'ok' : 'unknown');
                $frame['span']?->finish();

                return;
            }
            $this->exitCode = $code;
            if ($code !== null) {
                $this->tx?->setTag(self::EXIT_CODE_TAG, (string) $code);
            }
            if ($this->kernelIsHandling()) {
                // The kernel may still report the command's exception: end at terminate.
                $this->pending = true;
            } else {
                // Artisan::call() outside the kernel's handle(): nothing more comes.
                $this->end(null);
            }
        } catch (\Throwable) {
            // never break the command
        }
    }

    /** The console kernel's Terminating event (after its report of the exception). */
    public function terminating(): void
    {
        if ($this->tx !== null) {
            $this->end(null);
        }
    }

    /** Called by Integration::reportException() for every exception the handler reports. */
    public function exceptionReported(\Throwable $e): void
    {
        // Between CommandFinished and terminate, only the kernel reports: the
        // command's own exception. Reports while it runs were handled by the
        // command and do not fail it.
        if ($this->tx !== null && $this->pending) {
            $this->failed = true;
        }
    }

    /** Integration::close(): ends an open transaction before the client goes. */
    public function abandon(): void
    {
        if ($this->tx !== null) {
            $this->end($this->pending ? null : 'cancelled');
        }
    }

    /** True while a command transaction is open (for diagnostics and tests). */
    public function isOpen(): bool
    {
        return $this->tx !== null;
    }

    /** @internal */
    public function shutdown(): void
    {
        if ($this->tx === null) {
            return;
        }
        if ($this->pending) {
            $this->end(null);

            return;
        }
        // Left while the command ran: exit() inside it, or a fatal error.
        $last = error_get_last();
        $this->end($last !== null && ($last['type'] & self::FATAL) !== 0 ? 'internal_error' : 'cancelled');
    }

    /** The transaction name: the resolved command name, or "<unknown>". Never argv text. */
    public static function name(mixed $command): string
    {
        return \is_string($command) && preg_match(self::NAME, $command) === 1 ? $command : self::UNKNOWN;
    }

    /** Whether a top-level command gets a transaction (see interface: enabled, console, not in a request or job, not excluded). */
    private function tracks(string $name): bool
    {
        $settings = $this->integration->settings();
        if (!$settings->consoleEnabled || $this->integration->inRequest() || $this->integration->inJob()) {
            return false;
        }
        if (!$this->app instanceof Application || !$this->app->runningInConsole()) {
            return false;
        }

        return !Str::is([self::OWN_COMMANDS, ...$settings->consoleExclude], $name);
    }

    private function end(?string $status): void
    {
        $tx = $this->tx;
        $client = $this->client;
        $previous = $this->previousTrace;
        $this->tx = null;
        $this->client = null;
        $this->previousTrace = null;
        $this->frames = [];
        $this->pending = false;
        if ($tx === null) {
            return;
        }
        try {
            $code = $this->exitCode;
            $status ??= $this->failed ? 'internal_error' : ($code === 0 ? 'ok' : ($code === null ? 'cancelled' : 'unknown'));
            $tx->setStatus($status);
            $tx->finish(); // still-open nested spans are closed as "cancelled" by the core
        } catch (\Throwable) {
            // best effort
        } finally {
            $this->failed = false;
            $this->exitCode = null;
            try {
                $client?->configureScope(static function (Scope $scope) use ($previous): void {
                    $scope->setTraceContext($previous['traceId'] ?? null, $previous['spanId'] ?? null);
                });
            } catch (\Throwable) {
                // best effort
            }
        }
    }

    /** True when the kernel's handle() runs (its report of the command's exception is still to come). */
    private function kernelIsHandling(): bool
    {
        $contract = 'Illuminate\\Contracts\\Console\\Kernel';
        if (!$this->app->bound($contract) || !$this->app->resolved($contract)) {
            return false;
        }
        $kernel = $this->app->make($contract);

        return method_exists($kernel, 'commandStartedAt') && $kernel->commandStartedAt() !== null;
    }

    /** @return \WeakMap<self, true> */
    private static function live(): \WeakMap
    {
        return self::$live ??= new \WeakMap();
    }
}

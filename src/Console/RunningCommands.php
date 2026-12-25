<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Console;

use Illuminate\Contracts\Container\Container;
use Symfony\Component\Console\Input\InputInterface;

/**
 * The artisan commands running in this process, as the console kernel
 * reports them (CommandStarting / CommandFinished), innermost last. Kept
 * whenever the package runs in the console, also when it is disabled.
 *
 * bugcapsule:test uses it to run only as the process's own top-level
 * command: it closes the client when it is done, which must never happen
 * while another command, a request, a job, tinker or a lifecycle hook of the
 * command (CommandFinished, Terminating, terminating callbacks) still runs.
 *
 * @internal
 */
final class RunningCommands
{
    /** The command was started by the console kernel's handle() and is the only one running. */
    public const TOP_LEVEL = 'top-level';
    /** Started from code, inside or after another command. */
    public const NOT_TOP_LEVEL = 'not-top-level';
    /** The kernel runs a command but Laravel sent no command events for it (it sends none under APP_ENV=testing). */
    public const NO_EVENTS = 'no-events';

    /** @var list<InputInterface> */
    private array $inputs = [];
    /** commandStartedAt of the kernel handle() whose first command is $first. */
    private ?object $handle = null;
    private ?InputInterface $first = null;

    public function __construct(private readonly Container $app)
    {
    }

    public function starting(InputInterface $input): void
    {
        $handle = self::handleStartedAt($this->app);
        if ($handle !== null && $handle !== $this->handle) {
            // The first command of this kernel handle() run.
            $this->handle = $handle;
            $this->first = $input;
        }
        $this->inputs[] = $input;
    }

    public function finished(InputInterface $input): void
    {
        for ($i = \count($this->inputs) - 1; $i >= 0; --$i) {
            if ($this->inputs[$i] === $input) {
                array_splice($this->inputs, $i);

                return;
            }
        }
    }

    public function depth(): int
    {
        return \count($this->inputs);
    }

    /**
     * TOP_LEVEL only for the first command the console kernel's handle() runs
     * (`php artisan <command>`), while it runs, with no other command around
     * it. NOT_TOP_LEVEL for Artisan::call() (array or string form),
     * Kernel::call(), $this->call(), $this->callSilent(), calls from a
     * request, a queue job or tinker, and calls after that first command
     * finished (its CommandFinished or Terminating listeners, terminating
     * callbacks). NO_EVENTS when the kernel runs a command but Laravel sent
     * no command events for it (it does not under APP_ENV=testing), so a
     * direct run cannot be told from a nested one.
     */
    public static function classify(Container $app, InputInterface $input): string
    {
        $handle = self::handleStartedAt($app);
        if ($handle === null || !$app->bound(self::class)) {
            return self::NOT_TOP_LEVEL;
        }
        $running = $app->make(self::class);
        if ($running->handle !== $handle) {
            // Laravel sent no CommandStarting for this handle() run.
            return self::NO_EVENTS;
        }

        // The first command of this handle() run, still running (on the
        // stack), and alone: any later command has another input object.
        return $running->first === $input && $running->inputs === [$input]
            ? self::TOP_LEVEL
            : self::NOT_TOP_LEVEL;
    }

    /** The kernel's commandStartedAt while its handle() runs (until terminate() ends); null otherwise. */
    /** @internal */
    public static function handleStartedAt(Container $app): ?object
    {
        $contract = 'Illuminate\\Contracts\\Console\\Kernel';
        if (!$app->bound($contract) || !$app->resolved($contract)) {
            return null;
        }
        $kernel = $app->make($contract);
        if (!method_exists($kernel, 'commandStartedAt')) {
            return null;
        }
        $startedAt = $kernel->commandStartedAt();

        return \is_object($startedAt) ? $startedAt : null;
    }
}

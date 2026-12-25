<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use BugCapsule\Laravel\Integration;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Artisan commands run through the framework's console kernel as the
 * `artisan` script does (handle, then terminate), with Laravel's command
 * events wired as they are outside APP_ENV=testing.
 */
abstract class ConsoleTestCase extends TestCase
{
    protected bool $withProvider = true;

    protected function getPackageProviders($app): array
    {
        return $this->withProvider ? parent::getPackageProviders($app) : [];
    }

    /** Testbench's own console kernel rethrows exceptions; use the framework's (as `artisan` does). */
    protected function resolveApplicationConsoleKernel($app): void
    {
        $app->singleton(ConsoleKernel::class, \Illuminate\Foundation\Console\Kernel::class);
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app->booted(function ($app): void {
            // Laravel routes Symfony's command events to CommandStarting /
            // CommandFinished except when runningUnitTests() (APP_ENV=testing).
            // A real `php artisan` run does this in the kernel's constructor.
            $app->make(ConsoleKernel::class)->rerouteSymfonyCommandEvents();
            ConsoleFixtures::defineBase();
            ConsoleFixtures::define();
        });
    }

    /**
     * @param list<string> $argv
     * @return array{int, string}
     */
    protected function runArtisan(array $argv): array
    {
        $kernel = $this->app->make(ConsoleKernel::class);
        $input = new ArgvInput(['artisan', ...$argv]);
        $output = new BufferedOutput();
        $status = $kernel->handle($input, $output);
        $kernel->terminate($input, $status);

        return [$status, $output->fetch()];
    }

    /** In-process runs never exit: send what the core's shutdown hook would send. */
    protected function sendQueued(): void
    {
        $this->app->make(Integration::class)->flush(0.5);
    }

    /** @return list<array<string, mixed>> */
    protected function cliTransactions(): array
    {
        return array_values(array_filter($this->transactions(), static fn (array $t): bool => ($t['op'] ?? null) === 'cli'));
    }

    /** Every byte that went to the transport. */
    protected function wire(): string
    {
        return implode("\n", $this->memory->bodies());
    }
}

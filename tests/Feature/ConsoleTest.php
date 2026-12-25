<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Tests\Support\FixtureException;
use BugCapsule\Laravel\Tests\Support\TestCase;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Artisan commands run through the console kernel exactly as the `artisan`
 * script does (handle, then terminate): the exception is reported through
 * Laravel's handler and the exit code is Laravel's own.
 */
final class ConsoleTest extends TestCase
{
    private bool $withProvider = true;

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
        $app->booted(function (): void {
            Artisan::command('fixture:ok', fn (): int => 0);
            Artisan::command('fixture:exit3', fn (): int => 3);
            Artisan::command('fixture:fail {--token=}', function (): never {
                throw new FixtureException('command failed for ' . 'CANARY-cli-secret');
            });
        });
    }

    /** @return iterable<string, array{list<string>, int, int}> */
    public static function commands(): iterable
    {
        yield 'success' => [['fixture:ok'], 0, 0];
        yield 'exit code 3' => [['fixture:exit3'], 3, 0];
        yield 'exception' => [['fixture:fail', '--token=CANARY-cli-secret'], 1, 1];
        // Laravel's handler reports CommandNotFoundException (it is not in
        // its dontReport list), so it is captured like Laravel logs it.
        yield 'unknown command' => [['fixture:nope'], 1, 1];
    }

    /** @param list<string> $argv */
    #[\PHPUnit\Framework\Attributes\DataProvider('commands')]
    public function testExitCodeAndOutputAreUnchangedAndErrorsAreReported(array $argv, int $exit, int $events): void
    {
        [$status, $output] = $this->artisanRun($argv);
        self::assertSame($exit, $status);
        // An artisan process ends right after terminate: the core SDK's
        // shutdown hook sends within one close_timeout (child-process test
        // WebAndConsoleProcessTest). In this in-process run nothing exits, so
        // the event is still queued here.
        $integration = $this->app->make(\BugCapsule\Laravel\Integration::class);
        self::assertFalse($integration->flushesOnTerminate());
        self::assertSame(0, $this->memory->sendCount());
        self::assertSame($events, $integration->client()?->diagnostics()['queue']['items']);
        $integration->flush(0.2);
        self::assertCount($events, $this->events());
        $serialized = implode("\n", $this->memory->bodies());
        self::assertStringNotContainsString('CANARY-cli-secret', $serialized, 'no argv, no message');
        self::assertStringNotContainsString('fixture:nope', $serialized);
        if ($events === 1) {
            self::assertSame($argv[0] === 'fixture:nope' ? \Symfony\Component\Console\Exception\CommandNotFoundException::class : FixtureException::class, $this->events()[0]['exception']['values'][0]['type']);
            self::assertSame('laravel', $this->events()[0]['tags']['framework']);
            // The contract has no console mechanism type (core MECHANISMS).
            self::assertSame(['type' => 'middleware', 'handled' => false, 'data' => ['framework' => 'laravel', 'source' => 'console']], $this->events()[0]['exception']['values'][0]['mechanism']);
        }

        $this->withProvider = false;
        BugCapsule::close(0.0);
        $this->refreshApplication();
        [$baseStatus, $baseOutput] = $this->artisanRun($argv);
        self::assertSame($baseStatus, $status);
        self::assertSame($baseOutput, $output);
    }

    /**
     * @param list<string> $argv
     * @return array{int, string}
     */
    private function artisanRun(array $argv): array
    {
        $kernel = $this->app->make(ConsoleKernel::class);
        $input = new ArgvInput(['artisan', ...$argv]);
        $output = new BufferedOutput();
        $status = $kernel->handle($input, $output);
        $kernel->terminate($input, $status);

        return [$status, $output->fetch()];
    }
}

<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use Illuminate\Support\Facades\Artisan;

/**
 * Fixture artisan commands for the command-transaction tests (in-process and
 * the child-process app). Command output never contains argv or env values.
 */
final class ConsoleFixtures
{
    public const ENV_CANARY = 'CANARY-env-5b1e-SECRET';
    public const ARGV_CANARY = 'CANARY-argv-9d2c-SECRET';

    /** Exit code and output of the bugcapsule:test a lifecycle hook ran (fixture:hook-test). */
    public static ?int $hookExit = null;
    public static string $hookOutput = '';

    /** The three commands of the base suite (also defined by app.php itself). */
    public static function defineBase(): void
    {
        Artisan::command('fixture:ok', fn (): int => 0);
        Artisan::command('fixture:exit3', fn (): int => 3);
        Artisan::command('fixture:fail {--token=}', function (): never {
            throw new FixtureException('command failed ' . Routes::CANARY);
        });
    }

    /** The console fixtures (nested calls, exit(), signals, fatal timeout). */
    public static function define(): void
    {
        Artisan::command('fixture:nested', function (): int {
            Artisan::call('fixture:ok');
            Artisan::call('fixture:exit3', [], new \Symfony\Component\Console\Output\NullOutput());

            return 0;
        });
        Artisan::command('fixture:nested-fail', function (): int {
            Artisan::call('fixture:fail', ['--token' => ConsoleFixtures::ARGV_CANARY]);

            return 0;
        });
        Artisan::command('fixture:report', function (): int {
            // A handled error inside the command: reported, the command still succeeds.
            report(new FixtureException('handled inside the command'));

            return 0;
        });
        Artisan::command('fixture:env {value?} {--token=} {--flag}', function (): int {
            // Reads its input and an environment variable, prints neither.
            $read = [$this->argument('value'), $this->option('token'), getenv('FIXTURE_CANARY')];
            $this->line('read ' . \count(array_filter($read)) . ' values');

            return 0;
        });
        Artisan::command('fixture:print', function (): int {
            $this->line('fixture output line');
            $this->error('fixture error line');

            return 5;
        });
        Artisan::command('fixture:exit-now', function (): never {
            // Leaves the process from inside the command (no CommandFinished).
            exit(4);
        });
        Artisan::command('fixture:sleep', function (): int {
            // For signal tests: says it is ready, then waits up to 10 s.
            fwrite(STDOUT, "ready\n");
            fflush(STDOUT);
            $until = microtime(true) + 10;
            while (microtime(true) < $until) {
                usleep(20_000);
            }

            return 0;
        });
        Artisan::command('fixture:trap-exit', function (): int {
            // A command that handles SIGINT/SIGTERM itself and exits (the catchable path).
            $this->trap([\SIGINT, \SIGTERM], function (int $signal): never {
                exit(128 + $signal);
            });
            fwrite(STDOUT, "ready\n");
            fflush(STDOUT);
            $until = microtime(true) + 10;
            while (microtime(true) < $until) {
                usleep(20_000);
            }

            return 0;
        });
        Artisan::command('fixture:close', function (): int {
            // The package is closed while the command runs (Integration::close()).
            app(\BugCapsule\Laravel\Integration::class)->close(0.5);

            return 0;
        });
        Artisan::command('fixture:nested-test {mode=array}', function (string $mode): never {
            // bugcapsule:test started from code inside a running command, then a later error.
            \BugCapsule\BugCapsule::captureMessage('app message before the nested test');
            $code = match ($mode) {
                'array' => Artisan::call('bugcapsule:test', ['--local' => true]),
                'string' => Artisan::call('bugcapsule:test --local'),
                'kernel' => app(\Illuminate\Contracts\Console\Kernel::class)->call('bugcapsule:test --local'),
                'call' => $this->call('bugcapsule:test', ['--local' => true]),
                'silent' => $this->callSilent('bugcapsule:test', ['--local' => true]),
                'handle' => app(\Illuminate\Contracts\Console\Kernel::class)->handle(new \Symfony\Component\Console\Input\ArgvInput(['artisan', 'bugcapsule:test', '--local']), new \Symfony\Component\Console\Output\BufferedOutput()),
                'job' => (static function (): ?int {
                    dispatch_sync(new ArtisanJob('bugcapsule:test --local'));

                    return ArtisanJob::$lastExit;
                })(),
                default => throw new \InvalidArgumentException($mode),
            };
            $this->line('nested exit ' . $code);
            throw new FixtureException('after the nested bugcapsule:test');
        });
        Artisan::command('fixture:hook-test {hook}', function (string $hook): never {
            // bugcapsule:test from a lifecycle hook that runs after this command finished.
            $run = static function (): void {
                ConsoleFixtures::$hookExit = Artisan::call('bugcapsule:test --local');
                ConsoleFixtures::$hookOutput = Artisan::output();
                fwrite(\STDERR, 'hook exit ' . ConsoleFixtures::$hookExit . "\n");
            };
            $events = app(\Illuminate\Contracts\Events\Dispatcher::class);
            match ($hook) {
                'finished' => $events->listen(\Illuminate\Console\Events\CommandFinished::class, static function (\Illuminate\Console\Events\CommandFinished $e) use ($run): void {
                    if ($e->command === 'fixture:hook-test') {
                        $run();
                    }
                }),
                'terminating' => $events->listen(\Illuminate\Foundation\Events\Terminating::class, $run),
                'app-terminating' => app()->terminating($run),
                default => throw new \InvalidArgumentException($hook),
            };
            throw new FixtureException('command failed before the hook');
        });
        if (getenv('FIXTURE_SCHEDULE_TEST') === '1') {
            // schedule:run starts the scheduled command as a child process (its own top-level command).
            \Illuminate\Support\Facades\Schedule::command('bugcapsule:test --local')->everyMinute();
        }
        Artisan::command('fixture:timeout', function (): int {
            set_time_limit(1);
            $x = 0;
            while (true) {
                $x++;
            }
        });
    }
}

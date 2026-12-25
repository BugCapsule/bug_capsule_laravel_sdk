<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Process;

use BugCapsule\Laravel\Tests\Support\ConsoleFixtures;
use BugCapsule\Laravel\Tests\Support\FixtureException;
use BugCapsule\Laravel\Tests\Support\Processes;
use BugCapsule\Laravel\Tests\Support\Routes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Real artisan-style processes (tests/Support/app.php artisan,
 * APP_ENV=production so Laravel dispatches its command events) sending to a
 * loopback receiver. Every run is compared with the same run without the
 * package (FIXTURE_PROVIDER=none).
 */
final class ArtisanProcessTest extends TestCase
{
    private const KEY = 'proc-CANARY-key-41c7-not-real';

    private Processes $p;

    protected function setUp(): void
    {
        $this->p = new Processes();
    }

    protected function tearDown(): void
    {
        $this->p->cleanup();
    }

    /** @return array<string, string> */
    private static function env(string $url, array $extra = []): array
    {
        return $extra + [
            'BUGCAPSULE_INGEST_KEY' => self::KEY,
            'BUGCAPSULE_SERVICE' => 'laravel-proc',
            'BUGCAPSULE_URL' => $url,
            'BUGCAPSULE_TRACES_SAMPLE_RATE' => '1',
            'BUGCAPSULE_CLOSE_TIMEOUT' => '0.3',
            'FIXTURE_CANARY' => ConsoleFixtures::ENV_CANARY,
        ];
    }

    /** @return list<array<string, mixed>> */
    private static function payloads(array $envelopes, string $type): array
    {
        $out = [];
        foreach ($envelopes as $e) {
            foreach ($e['items'] as $item) {
                if ($item['type'] === $type) {
                    $out[] = $item['payload'];
                }
            }
        }

        return $out;
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string, seconds: float}
     */
    private function sameAsBaseline(array $args, array $env): array
    {
        $base = $this->p->artisan($args, $env + ['FIXTURE_PROVIDER' => 'none']);
        $run = $this->p->artisan($args, $env);
        self::assertSame($base['exit'], $run['exit'], implode(' ', $args) . ': ' . $run['stderr']);
        self::assertSame($base['stdout'], $run['stdout'], implode(' ', $args));
        self::assertSame(self::normalize($base['stderr']), self::normalize($run['stderr']), implode(' ', $args));

        return $run;
    }

    /** Stderr of a fatal error names the line, which is the same; nothing else is normalised. */
    private static function normalize(string $s): string
    {
        return $s;
    }

    private function assertNoCanary(string $extra = ''): void
    {
        $all = $this->p->receivedRaw() . $extra;
        foreach ([ConsoleFixtures::ARGV_CANARY, ConsoleFixtures::ENV_CANARY, Routes::CANARY, self::KEY, '--token'] as $canary) {
            self::assertStringNotContainsString($canary, $all, $canary);
        }
    }

    /** @return iterable<string, array{list<string>, int, string}> */
    public static function commands(): iterable
    {
        yield 'success' => [['fixture:ok'], 0, 'ok'];
        yield 'exit 3' => [['fixture:exit3'], 3, 'unknown'];
        yield 'exception' => [['fixture:fail', '--token=' . ConsoleFixtures::ARGV_CANARY], 1, 'internal_error'];
        yield 'argv and env read' => [['fixture:env', ConsoleFixtures::ARGV_CANARY, '--token=' . ConsoleFixtures::ARGV_CANARY, '--flag'], 0, 'ok'];
        yield 'output and exit 5' => [['fixture:print'], 5, 'unknown'];
    }

    /** @param list<string> $args */
    #[DataProvider('commands')]
    public function testOneTransactionPerCommandOverTheWire(array $args, int $exit, string $status): void
    {
        $recv = $this->p->receiver();
        $run = $this->sameAsBaseline($args, self::env($recv));
        self::assertSame($exit, $run['exit']);
        $received = $this->p->received(1);
        $txs = self::payloads($received, 'transaction');
        self::assertCount(1, $txs);
        self::assertSame($args[0], $txs[0]['name']);
        self::assertSame('cli', $txs[0]['op']);
        self::assertSame($status, $txs[0]['status']);
        self::assertSame((string) $exit, $txs[0]['tags']['cli.exit_code']);
        self::assertSame('laravel', $txs[0]['tags']['framework']);
        self::assertSame(['service.name', 'framework', 'cli.exit_code'], array_keys($txs[0]['tags']), 'no other tags (no argv)');
        $events = self::payloads($received, 'event');
        if ($status === 'internal_error') {
            self::assertCount(1, $events);
            self::assertSame(FixtureException::class, $events[0]['exception']['values'][0]['type']);
            self::assertSame($txs[0]['traceId'], $events[0]['contexts']['trace']['traceId']);
            self::assertSame($txs[0]['spanId'], $events[0]['contexts']['trace']['spanId']);
        } else {
            self::assertSame([], $events);
        }
        // The host prints its own exception message (as without the package); only the wire is checked.
        $this->assertNoCanary();
    }

    public function testNestedCallsAreOneTransactionWithChildSpans(): void
    {
        $recv = $this->p->receiver();
        $this->sameAsBaseline(['fixture:nested'], self::env($recv));
        $txs = self::payloads($this->p->received(1), 'transaction');
        self::assertCount(1, $txs);
        self::assertSame(['fixture:ok', 'fixture:exit3'], array_column($txs[0]['spans'], 'description'));
    }

    public function testExitInsideTheCommandIsCancelledAndKeepsTheExitCode(): void
    {
        $recv = $this->p->receiver();
        $run = $this->sameAsBaseline(['fixture:exit-now'], self::env($recv));
        self::assertSame(4, $run['exit']);
        $txs = self::payloads($this->p->received(1), 'transaction');
        self::assertCount(1, $txs);
        self::assertSame('cancelled', $txs[0]['status']);
        self::assertArrayNotHasKey('cli.exit_code', $txs[0]['tags']);
    }

    public function testFatalTimeoutIsInternalErrorAndTheFatalEventIsLinked(): void
    {
        $recv = $this->p->receiver();
        $base = $this->p->artisan(['fixture:timeout'], self::env($recv, ['FIXTURE_PROVIDER' => 'none']));
        $run = $this->p->artisan(['fixture:timeout'], self::env($recv));
        self::assertSame($base['exit'], $run['exit']);
        self::assertSame($base['stdout'], $run['stdout']);
        $received = $this->p->received(1);
        $txs = self::payloads($received, 'transaction');
        $events = self::payloads($received, 'event');
        self::assertCount(1, $txs);
        self::assertSame('internal_error', $txs[0]['status']);
        self::assertCount(1, $events);
        self::assertSame($txs[0]['traceId'], $events[0]['contexts']['trace']['traceId']);
    }

    /** @return iterable<string, array{int}> */
    public static function signals(): iterable
    {
        yield 'SIGTERM' => [15];
        yield 'SIGINT' => [2];
    }

    /**
     * A command that traps the signal and exits (trap(), the catchable
     * path): the transaction ends as "cancelled", the exit code is the
     * command's own.
     */
    #[DataProvider('signals')]
    public function testTrappedSignalEndsTheTransactionAsCancelledAndKeepsTheExitCode(int $signal): void
    {
        $recv = $this->p->receiver();
        $base = $this->interrupt('fixture:trap-exit', self::env($recv, ['FIXTURE_PROVIDER' => 'none']), $signal);
        $run = $this->interrupt('fixture:trap-exit', self::env($recv), $signal);
        self::assertSame(128 + $signal, $base['exit'], $base['stderr']);
        self::assertSame($base['exit'], $run['exit'], 'exit code unchanged: ' . $run['stderr']);
        self::assertSame($base['stdout'], $run['stdout']);
        self::assertLessThan(5.0, $run['seconds'], 'the signal ended the command (it would wait 10 s)');
        $txs = self::payloads($this->p->received(1), 'transaction');
        self::assertCount(1, $txs);
        self::assertSame('fixture:trap-exit', $txs[0]['name']);
        self::assertSame('cancelled', $txs[0]['status']);
        self::assertArrayNotHasKey('cli.exit_code', $txs[0]['tags']);
    }

    /**
     * A command that does not handle signals: Laravel turns Symfony's signal
     * events off, so PHP's default action ends the process at once, without
     * shutdown functions. The package installs no handler: the outcome is
     * exactly the baseline's, and the transaction is not delivered (documented
     * limitation, like kill -9).
     */
    #[DataProvider('signals')]
    public function testUntrappedSignalIsLeftToPhpAndChangesNothing(int $signal): void
    {
        $recv = $this->p->receiver();
        $base = $this->interrupt('fixture:sleep', self::env($recv, ['FIXTURE_PROVIDER' => 'none']), $signal);
        $run = $this->interrupt('fixture:sleep', self::env($recv), $signal);
        self::assertSame($base['exit'], $run['exit']);
        self::assertSame($base['stdout'], $run['stdout']);
        self::assertSame($base['stderr'], $run['stderr']);
        self::assertLessThan(5.0, $run['seconds']);
        self::assertSame([], $this->p->received(0, 0.5), 'nothing can be sent after a default signal death');
    }

    /** @return iterable<string, array{string}> */
    public static function nestedModes(): iterable
    {
        yield 'Artisan::call array form' => ['array'];
        yield 'Artisan::call string form' => ['string'];
        yield 'Kernel::call' => ['kernel'];
    }

    /** In a real process a nested bugcapsule:test is refused and does not close the client. */
    #[\PHPUnit\Framework\Attributes\DataProvider('nestedModes')]
    public function testNestedTestCommandKeepsTheOuterTransactionAndLaterErrors(string $mode): void
    {
        $recv = $this->p->receiver();
        $run = $this->p->artisan(['fixture:nested-test', $mode], self::env($recv));
        self::assertSame(1, $run['exit']);
        self::assertStringContainsString('nested exit 1', $run['stdout']);
        $received = $this->p->received(1);
        usleep(300_000);
        $received = $this->p->received(1);
        $txs = self::payloads($received, 'transaction');
        $events = self::payloads($received, 'event');
        self::assertCount(1, $txs);
        self::assertSame('internal_error', $txs[0]['status']);
        $types = array_map(static fn (array $e): string => $e['exception']['values'][0]['type'] ?? 'message', $events);
        sort($types);
        self::assertSame([FixtureException::class, 'message'], $types);
    }

    /** schedule:run starts bugcapsule:test as its own process: it runs there, and schedule:run keeps its transaction. */
    public function testScheduledTestCommandRunsInItsChildProcess(): void
    {
        $recv = $this->p->receiver();
        $run = $this->p->artisan(['schedule:run'], self::env($recv, ['FIXTURE_SCHEDULE_TEST' => '1']));
        self::assertSame(0, $run['exit'], $run['stdout'] . $run['stderr']);
        $received = $this->p->received(1);
        usleep(300_000);
        $received = $this->p->received(1);
        $events = self::payloads($received, 'event');
        self::assertSame([\BugCapsule\Laravel\Console\TestEvent::class], array_map(static fn (array $e): string => $e['exception']['values'][0]['type'] ?? 'message', $events));
        self::assertSame(['schedule:run'], array_column(self::payloads($received, 'transaction'), 'name'), 'the parent keeps its own transaction');
    }

    /** bugcapsule:test from a CommandFinished listener of a failing command: refused; the exception and the transaction still arrive. */
    public function testTestCommandFromAFinishedListenerIsRefused(): void
    {
        $recv = $this->p->receiver();
        $run = $this->p->artisan(['fixture:hook-test', 'finished'], self::env($recv));
        self::assertSame(1, $run['exit']);
        self::assertStringContainsString('hook exit 1', $run['stderr']);
        $received = $this->p->received(1);
        usleep(300_000);
        $received = $this->p->received(1);
        $txs = self::payloads($received, 'transaction');
        self::assertCount(1, $txs);
        self::assertSame('internal_error', $txs[0]['status']);
        self::assertSame([FixtureException::class], array_map(static fn (array $e): string => $e['exception']['values'][0]['type'] ?? 'message', self::payloads($received, 'event')));
    }

    /** APP_ENV=testing: no command events, so even a direct run is refused, with that reason; nothing is sent. */
    public function testDirectRunUnderAppEnvTestingIsRefusedWithTheCause(): void
    {
        $recv = $this->p->receiver();
        $run = $this->p->artisan(['bugcapsule:test', '--local'], self::env($recv, ['APP_ENV' => 'testing']));
        self::assertSame(1, $run['exit']);
        self::assertStringContainsString(\BugCapsule\Laravel\Console\TestCommand::REFUSED_NO_EVENTS, $run['stdout']);
        usleep(300_000);
        self::assertSame([], $this->p->received(0));
    }

    public function testParallelProcessesEachGetTheirOwnTransactionAndEvent(): void
    {
        $recv = $this->p->receiver();
        $runs = [];
        for ($i = 0; $i < 4; $i++) {
            $runs[] = $this->p->spawnArtisan(['fixture:fail', '--token=' . ConsoleFixtures::ARGV_CANARY], self::env($recv));
        }
        foreach ($runs as $run) {
            self::assertSame(1, Processes::finishArtisan($run)['exit']);
        }
        $received = $this->p->received(8);
        $txs = self::payloads($received, 'transaction');
        $events = self::payloads($received, 'event');
        self::assertCount(4, $txs);
        self::assertCount(4, $events, 'no duplicates');
        $traces = array_column($txs, 'traceId');
        self::assertCount(4, array_unique($traces));
        foreach ($events as $e) {
            self::assertContains($e['contexts']['trace']['traceId'], $traces);
        }
        $this->assertNoCanary();
    }

    public function testConsoleDisabledByEnvironment(): void
    {
        $recv = $this->p->receiver();
        $run = $this->p->artisan(['fixture:fail'], self::env($recv, ['BUGCAPSULE_CONSOLE_ENABLED' => 'false']));
        self::assertSame(1, $run['exit']);
        $received = $this->p->received(1);
        self::assertSame([], self::payloads($received, 'transaction'));
        self::assertCount(1, self::payloads($received, 'event'));
    }

    public function testPackageDisabledSendsNothing(): void
    {
        $recv = $this->p->receiver();
        $this->sameAsBaseline(['fixture:fail'], self::env($recv, ['BUGCAPSULE_ENABLED' => 'false']));
        self::assertSame([], $this->p->received(0, 0.5));
    }

    /** A dead receiver costs at most one close_timeout per command (one flush, at exit). */
    public function testDeadReceiverAddsAtMostOneCloseTimeout(): void
    {
        $env = self::env($this->p->hangingReceiver(), ['BUGCAPSULE_CLOSE_TIMEOUT' => '0.5']);
        foreach ([['fixture:ok'], ['fixture:fail'], ['fixture:nested']] as $args) {
            $base = $this->p->artisan($args, $env + ['FIXTURE_PROVIDER' => 'none']);
            $run = $this->p->artisan($args, $env);
            self::assertSame($base['exit'], $run['exit']);
            $extra = $run['seconds'] - $base['seconds'];
            fwrite(STDERR, \sprintf("[hanging receiver] %s extra seconds: %.3f\n", $args[0], $extra));
            self::assertLessThan(0.8, $extra, $args[0] . ': at most one close_timeout (0.5) + margin');
        }
    }

    public function testDoctorSendsNothingAndDoesNotWaitForAHangingReceiver(): void
    {
        $recv = $this->p->receiver();
        $run = $this->p->artisan(['bugcapsule:doctor'], self::env($recv));
        self::assertSame(0, $run['exit'], $run['stdout'] . $run['stderr']);
        self::assertStringContainsString('Status: healthy', $run['stdout']);
        self::assertStringContainsString('Nothing was sent.', $run['stdout']);
        self::assertSame([], $this->p->received(0, 0.5), 'the receiver got nothing');
        $this->assertNoCanary($run['stdout'] . $run['stderr']);
        self::assertStringNotContainsString('127.0.0.1', $run['stdout']);

        $hang = self::env($this->p->hangingReceiver(), ['BUGCAPSULE_CLOSE_TIMEOUT' => '0.5']);
        $base = $this->p->artisan(['fixture:ok'], $hang + ['FIXTURE_PROVIDER' => 'none']);
        $doctor = $this->p->artisan(['bugcapsule:doctor', '--json'], $hang);
        self::assertSame(0, $doctor['exit']);
        self::assertFalse(json_decode($doctor['stdout'], true, 16, JSON_THROW_ON_ERROR)['sent']);
        self::assertLessThan(0.3, $doctor['seconds'] - $base['seconds'], 'no flush, no transport I/O');
    }

    public function testDoctorExplainsWhyThePackageIsOff(): void
    {
        $run = $this->p->artisan(['bugcapsule:doctor'], self::env('http://127.0.0.1:' . Processes::freePort(), ['BUGCAPSULE_ENABLED' => 'false']));
        self::assertSame(1, $run['exit']);
        self::assertStringContainsString('Status: off', $run['stdout']);
        self::assertStringContainsString('the package is disabled', $run['stdout']);
    }

    public function testTestCommandSendsExactlyOneEventToTheLoopbackReceiver(): void
    {
        $recv = $this->p->receiver();
        $none = $this->p->artisan(['bugcapsule:test'], self::env($recv));
        self::assertSame(2, $none['exit']);
        self::assertSame([], $this->p->received(0, 0.5), 'no flag: nothing sent');

        $run = $this->p->artisan(['bugcapsule:test', '--local'], self::env($recv));
        self::assertSame(0, $run['exit'], $run['stdout'] . $run['stderr']);
        self::assertStringContainsString('Delivery: accepted', $run['stdout']);
        $received = $this->p->received(1);
        usleep(300_000);
        $received = $this->p->received(1);
        self::assertCount(1, $received, 'one envelope');
        $events = self::payloads($received, 'event');
        self::assertCount(1, $events);
        self::assertSame([], self::payloads($received, 'transaction'));
        self::assertSame('true', $events[0]['tags']['bugcapsule.test']);
        self::assertStringContainsString($events[0]['eventId'], $run['stdout']);
        $this->assertNoCanary($run['stdout'] . $run['stderr']);
    }

    public function testTestCommandWithAHangingReceiverFailsWithinOneCloseTimeout(): void
    {
        $env = self::env($this->p->hangingReceiver(), ['BUGCAPSULE_CLOSE_TIMEOUT' => '0.5']);
        $base = $this->p->artisan(['fixture:ok'], $env + ['FIXTURE_PROVIDER' => 'none']);
        $run = $this->p->artisan(['bugcapsule:test', '--local'], $env);
        self::assertSame(1, $run['exit'], $run['stdout']);
        self::assertStringContainsString('Delivery: failed', $run['stdout']);
        fwrite(STDERR, \sprintf("[hanging receiver] bugcapsule:test extra seconds: %.3f\n", $run['seconds'] - $base['seconds']));
        self::assertLessThan(0.85, $run['seconds'] - $base['seconds'], 'one close_timeout, no second wait at exit');
    }

    public function testAboutSectionHasNoSecrets(): void
    {
        $recv = $this->p->receiver();
        $run = $this->p->artisan(['about', '--only=bugcapsule'], self::env($recv));
        self::assertSame(0, $run['exit'], $run['stderr']);
        self::assertStringContainsString('BugCapsule', $run['stdout']);
        self::assertStringContainsString('Ingest key', $run['stdout']);
        self::assertStringNotContainsString('127.0.0.1', $run['stdout']);
        $this->assertNoCanary($run['stdout'] . $run['stderr']);
    }

    /**
     * Runs $command, waits until it is ready, sends $signal to that
     * process (our own child, by its handle) and collects the result.
     * @param array<string, string> $env
     * @return array{exit: int, stdout: string, stderr: string, seconds: float}
     */
    private function interrupt(string $command, array $env, int $signal): array
    {
        $run = $this->p->spawnArtisan([$command], $env);
        $line = (string) fgets($run['pipes'][1]);
        self::assertSame("ready\n", $line);
        usleep(100_000);
        proc_terminate($run['proc'], $signal);

        return Processes::finishArtisan($run, $line);
    }
}

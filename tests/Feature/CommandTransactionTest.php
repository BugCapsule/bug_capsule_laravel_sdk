<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\ConsoleFixtures;
use BugCapsule\Laravel\Tests\Support\ConsoleTestCase;
use BugCapsule\Laravel\Tests\Support\FixtureException;
use BugCapsule\Laravel\Tests\Support\Routes;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;

/** One `cli` transaction per top-level artisan command. */
final class CommandTransactionTest extends ConsoleTestCase
{
    protected function defineRoutes($router): void
    {
        parent::defineRoutes($router);
        $router->get('/artisan-call', static function () {
            Artisan::call('fixture:ok');

            return response('called', 200, ['Content-Type' => 'text/plain']);
        });
    }

    public function testLaravelDispatchesCommandEventsInThisHarness(): void
    {
        $seen = [];
        Event::listen(CommandStarting::class, static function (CommandStarting $e) use (&$seen): void {
            $seen[] = $e->command;
        });
        $this->runArtisan(['fixture:ok']);
        self::assertSame(['fixture:ok'], $seen, 'sanity: the fixture wiring fires CommandStarting');
    }

    public function testSuccessIsOneOkTransactionNamedAfterTheCommand(): void
    {
        [$status] = $this->runArtisan(['fixture:ok']);
        self::assertSame(0, $status);
        $this->sendQueued();
        $txs = $this->cliTransactions();
        self::assertCount(1, $txs);
        self::assertSame('fixture:ok', $txs[0]['name']);
        self::assertSame('cli', $txs[0]['op']);
        self::assertSame('ok', $txs[0]['status']);
        self::assertSame('0', $txs[0]['tags']['cli.exit_code']);
        // Same framework tag as HTTP transactions; otherwise only the service and the exit code.
        self::assertSame(['service.name' => 'laravel-fixture', 'framework' => 'laravel', 'cli.exit_code' => '0'], $txs[0]['tags']);
        self::assertSame([], $txs[0]['spans']);
        self::assertCount(1, $this->transactions(), 'no other transaction');
        self::assertSame([], $this->events());
    }

    public function testNonZeroExitIsUnknownWithTheExitCodeTag(): void
    {
        [$status] = $this->runArtisan(['fixture:exit3']);
        self::assertSame(3, $status);
        $this->sendQueued();
        $tx = $this->cliTransactions()[0] ?? null;
        self::assertNotNull($tx);
        self::assertSame('unknown', $tx['status']);
        self::assertSame('3', $tx['tags']['cli.exit_code']);
    }

    public function testExceptionIsCapturedOnceAndLinkedToTheCommandTransaction(): void
    {
        [$status] = $this->runArtisan(['fixture:fail', '--token=' . ConsoleFixtures::ARGV_CANARY]);
        self::assertSame(1, $status);
        $this->sendQueued();
        $txs = $this->cliTransactions();
        self::assertCount(1, $txs);
        self::assertSame('fixture:fail', $txs[0]['name']);
        self::assertSame('internal_error', $txs[0]['status']);
        self::assertSame('1', $txs[0]['tags']['cli.exit_code']);

        $events = $this->events();
        self::assertCount(1, $events, 'captured exactly once');
        self::assertSame(FixtureException::class, $events[0]['exception']['values'][0]['type']);
        self::assertSame($txs[0]['traceId'], $events[0]['contexts']['trace']['traceId']);
        self::assertSame($txs[0]['spanId'], $events[0]['contexts']['trace']['spanId']);
        self::assertSame(0, $this->app->make(Integration::class)->client()?->diagnostics()['counters']['dropped']['duplicate'] ?? 0);
        $this->assertNoCanary();
    }

    public function testHandledReportInsideTheCommandIsLinkedButDoesNotFailIt(): void
    {
        [$status] = $this->runArtisan(['fixture:report']);
        self::assertSame(0, $status);
        $this->sendQueued();
        $tx = $this->cliTransactions()[0] ?? null;
        self::assertNotNull($tx);
        self::assertSame('ok', $tx['status']);
        self::assertCount(1, $this->events());
        self::assertSame($tx['traceId'], $this->events()[0]['contexts']['trace']['traceId']);
    }

    public function testEventsAfterTheCommandAreNotLinkedToIt(): void
    {
        $this->runArtisan(['fixture:ok']);
        BugCapsule::captureMessage('after the command');
        $this->sendQueued();
        $tx = $this->cliTransactions()[0] ?? null;
        self::assertNotNull($tx);
        $trace = $this->events()[0]['contexts']['trace']['traceId'] ?? null;
        self::assertNotSame($tx['traceId'], $trace);
    }

    public function testNestedArtisanCallsAreChildSpansNotTransactions(): void
    {
        [$status, $out] = $this->runArtisan(['fixture:nested']);
        self::assertSame(0, $status, $out);
        $this->sendQueued();
        $txs = $this->cliTransactions();
        self::assertCount(1, $txs, 'no second transaction for nested calls');
        self::assertSame('fixture:nested', $txs[0]['name']);
        self::assertSame('ok', $txs[0]['status']);
        $spans = array_map(static fn (array $s): array => [$s['op'], $s['description'] ?? null, $s['status']], $txs[0]['spans']);
        self::assertSame([['cli', 'fixture:ok', 'ok'], ['cli', 'fixture:exit3', 'unknown']], $spans);
        foreach ($txs[0]['spans'] as $span) {
            self::assertSame($txs[0]['spanId'], $span['parentSpanId']);
        }
    }

    public function testExceptionFromANestedCallIsCapturedOnceAndLinkedToTheOuterTransaction(): void
    {
        [$status] = $this->runArtisan(['fixture:nested-fail']);
        self::assertSame(1, $status);
        $this->sendQueued();
        $txs = $this->cliTransactions();
        self::assertCount(1, $txs);
        self::assertSame('fixture:nested-fail', $txs[0]['name']);
        self::assertSame('internal_error', $txs[0]['status']);
        self::assertCount(1, $txs[0]['spans']);
        self::assertSame('fixture:fail', $txs[0]['spans'][0]['description']);
        self::assertCount(1, $this->events());
        self::assertSame($txs[0]['traceId'], $this->events()[0]['contexts']['trace']['traceId']);
        $this->assertNoCanary();
    }

    public function testArtisanCallOutsideTheKernelEndsAtCommandFinished(): void
    {
        self::assertSame(0, Artisan::call('fixture:ok'));
        $this->sendQueued();
        $txs = $this->cliTransactions();
        self::assertCount(1, $txs);
        self::assertSame('fixture:ok', $txs[0]['name']);
        BugCapsule::captureMessage('later');
        $this->sendQueued();
        self::assertNotSame($txs[0]['traceId'], $this->events()[0]['contexts']['trace']['traceId'] ?? null);
    }

    public function testArtisanCallFromAnHttpRequestCreatesNoConsoleTransaction(): void
    {
        $this->get('/artisan-call')->assertOk();
        $this->sendQueued();
        self::assertSame([], $this->cliTransactions());
        $http = array_values(array_filter($this->transactions(), static fn (array $t): bool => $t['op'] === 'http.server'));
        self::assertCount(1, $http);
        self::assertSame([], $http[0]['spans'], 'nothing added to the request transaction');
    }

    public function testRepeatedRegisterAndBootAddsListenersOnce(): void
    {
        $events = $this->app->make(\Illuminate\Contracts\Events\Dispatcher::class);
        $counts = static fn (): array => array_map(static fn (string $e): int => \count($events->getListeners($e)), [CommandStarting::class, \Illuminate\Console\Events\CommandFinished::class, \Illuminate\Foundation\Events\Terminating::class]);
        $before = $counts();
        $this->app->register(BugCapsuleServiceProvider::class, true);
        $this->app->register(BugCapsuleServiceProvider::class, true);
        self::assertSame($before, $counts(), 'no listener added twice');
        $this->runArtisan(['fixture:ok']);
        $this->sendQueued();
        self::assertCount(1, $this->cliTransactions());
        self::assertSame([], $this->cliTransactions()[0]['spans'], 'a doubled listener would add a span of the command itself');
        $this->runArtisan(['fixture:fail']);
        $this->sendQueued();
        self::assertCount(2, $this->cliTransactions());
        self::assertCount(1, $this->events());
    }

    /** Integration::close() during a command ends its transaction before the client goes. */
    public function testCloseDuringACommandEndsItsTransactionFirst(): void
    {
        [$status] = $this->runArtisan(['fixture:close']);
        self::assertSame(0, $status);
        $txs = $this->cliTransactions();
        self::assertCount(1, $txs, 'sent by the flush of close()');
        self::assertSame('fixture:close', $txs[0]['name']);
        self::assertSame('cancelled', $txs[0]['status']);
        self::assertNull($this->app->make(Integration::class)->client());
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function names(): iterable
    {
        yield 'plain' => ['migrate', 'migrate'];
        yield 'namespaced' => ['app:sync-orders', 'app:sync-orders'];
        yield 'dots and underscores' => ['a.b_c:d-e', 'a.b_c:d-e'];
        yield '100 chars' => [str_repeat('a', 100), str_repeat('a', 100)];
        yield '101 chars' => [str_repeat('a', 101), '<unknown>'];
        yield 'space' => ['migrate --force', '<unknown>'];
        yield 'newline' => ["migrate\nx", '<unknown>'];
        yield 'trailing newline' => ["migrate\n", '<unknown>'];
        yield 'leading colon' => [':migrate', '<unknown>'];
        yield 'equals (argv-like)' => ['--token=CANARY', '<unknown>'];
        yield 'empty' => ['', '<unknown>'];
        yield 'null' => [null, '<unknown>'];
        yield 'int' => [42, '<unknown>'];
    }

    /** The name rule and its <unknown> fallback. */
    #[\PHPUnit\Framework\Attributes\DataProvider('names')]
    public function testCommandNameRule(mixed $command, string $name): void
    {
        self::assertSame($name, \BugCapsule\Laravel\Console\CommandTransactions::name($command));
    }

    public function testInvalidCommandNameBecomesUnknownOnTheWire(): void
    {
        $commands = $this->app->make(Integration::class)->commandTransactions();
        $commands->starting('bad name --token=' . ConsoleFixtures::ARGV_CANARY);
        $commands->finished('bad name', 0);
        $this->sendQueued();
        self::assertSame(['<unknown>'], array_column($this->cliTransactions(), 'name'));
        $this->assertNoCanary();
    }

    /** A command started after handle() without terminate() is a new transaction; the old one is ended first. */
    public function testNextHandleAfterAMissingTerminateStartsANewTransaction(): void
    {
        $kernel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
        self::assertSame(0, $kernel->handle(new \Symfony\Component\Console\Input\ArgvInput(['artisan', 'fixture:ok']), new \Symfony\Component\Console\Output\BufferedOutput()));
        $this->runArtisan(['fixture:exit3']);
        $this->sendQueued();
        self::assertSame(['fixture:ok', 'fixture:exit3'], array_column($this->cliTransactions(), 'name'));
    }

    /** A command a CommandFinished listener starts belongs to the finished command: no transaction of its own, and the failure still counts. */
    public function testCommandFromAFinishedListenerKeepsTheFinishedCommandsTransaction(): void
    {
        $this->app['events']->listen(\Illuminate\Console\Events\CommandFinished::class, static function (\Illuminate\Console\Events\CommandFinished $e): void {
            if ($e->command === 'fixture:fail') {
                Artisan::call('fixture:ok');
            }
        });
        $this->runArtisan(['fixture:fail']);
        $this->sendQueued();
        $txs = $this->cliTransactions();
        self::assertSame(['fixture:fail'], array_column($txs, 'name'));
        self::assertSame('internal_error', $txs[0]['status']);
        self::assertSame([], $txs[0]['spans']);
    }

    public function testSequentialCommandsGetSeparateTraces(): void
    {
        $this->runArtisan(['fixture:fail']);
        $this->runArtisan(['fixture:ok']);
        $this->runArtisan(['fixture:fail']);
        $this->sendQueued();
        $txs = $this->cliTransactions();
        self::assertCount(3, $txs);
        self::assertCount(3, array_unique(array_column($txs, 'traceId')));
        $events = $this->events();
        self::assertCount(2, $events);
        self::assertSame($txs[0]['traceId'], $events[0]['contexts']['trace']['traceId']);
        self::assertSame($txs[2]['traceId'], $events[1]['contexts']['trace']['traceId']);
    }

    public function testArgvEnvAndKeyCanariesNeverLeave(): void
    {
        putenv('FIXTURE_CANARY=' . ConsoleFixtures::ENV_CANARY);
        try {
            [$status, $output] = $this->runArtisan(['fixture:env', ConsoleFixtures::ARGV_CANARY, '--token=' . ConsoleFixtures::ARGV_CANARY, '--flag']);
        } finally {
            putenv('FIXTURE_CANARY');
        }
        self::assertSame(0, $status);
        self::assertSame("read 3 values\n", $output);
        $this->runArtisan(['fixture:fail', '--token=' . ConsoleFixtures::ARGV_CANARY]);
        $this->sendQueued();
        self::assertCount(2, $this->cliTransactions());
        $this->assertNoCanary();
        $diag = json_encode($this->app->make(Integration::class)->diagnostics(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(ConsoleFixtures::ARGV_CANARY, $diag);
        self::assertStringNotContainsString(self::KEY, $diag);
    }

    public function testExitCodesAndOutputAreTheSameWithoutThePackage(): void
    {
        $argvs = [['fixture:ok'], ['fixture:exit3'], ['fixture:fail'], ['fixture:nested'], ['fixture:nested-fail'], ['fixture:print'], ['fixture:nope']];
        $with = [];
        foreach ($argvs as $argv) {
            $with[] = $this->runArtisan($argv);
        }
        $this->withProvider = false;
        BugCapsule::close(0.0);
        $this->refreshApplication();
        foreach ($argvs as $i => $argv) {
            self::assertSame($this->runArtisan($argv), $with[$i], implode(' ', $argv));
        }
    }

    private function assertNoCanary(): void
    {
        $wire = $this->wire();
        foreach ([ConsoleFixtures::ARGV_CANARY, ConsoleFixtures::ENV_CANARY, Routes::CANARY, self::KEY, '--token', '--flag'] as $canary) {
            self::assertStringNotContainsString($canary, $wire, $canary);
        }
    }
}

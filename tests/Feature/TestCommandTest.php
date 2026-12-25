<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Console\TestCommand;
use BugCapsule\Laravel\Tests\Support\ConsoleTestCase;
use BugCapsule\Laravel\Tests\Support\DropEverything;
use BugCapsule\Transport\TransportResult;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `php artisan bugcapsule:test --local | --send`. Every send here
 * goes to the injected in-memory transport (the configured URLs are a
 * loopback discard port or a never-resolved .invalid host).
 */
final class TestCommandTest extends ConsoleTestCase
{
    /** @return iterable<string, array{list<string>}> */
    public static function usage(): iterable
    {
        yield 'no flag' => [[]];
        yield 'both flags' => [['--local', '--send']];
    }

    /** @param list<string> $flags */
    #[DataProvider('usage')]
    public function testWithoutExactlyOneFlagNothingIsSent(array $flags): void
    {
        [$status, $out] = $this->runArtisan(['bugcapsule:test', ...$flags]);
        self::assertSame(2, $status);
        self::assertStringContainsString('Nothing was sent.', $out);
        self::assertStringContainsString('--local', $out);
        self::assertStringContainsString('--send', $out);
        self::assertSame(0, $this->memory->sendCount());
        self::assertSame(0, $this->app->make(\BugCapsule\Laravel\Integration::class)->client()?->diagnostics()['counters']['captured']);
    }

    public function testLocalSendsExactlyOneEventToALoopbackUrl(): void
    {
        [$status, $out] = $this->runArtisan(['bugcapsule:test', '--local']);
        self::assertSame(0, $status, $out);
        $events = $this->events();
        self::assertCount(1, $events);
        self::assertSame(\BugCapsule\Laravel\Console\TestEvent::class, $events[0]['exception']['values'][0]['type']);
        self::assertSame('true', $events[0]['tags']['bugcapsule.test']);
        self::assertSame('manual', $events[0]['exception']['values'][0]['mechanism']['type']);
        self::assertMatchesRegularExpression('/^Event ID: [0-9a-f-]{36}$/m', $out);
        self::assertStringContainsString($events[0]['eventId'], $out);
        self::assertStringContainsString('Delivery: accepted', $out);
        self::assertSame([], $this->cliTransactions(), 'no command transaction for bugcapsule:test');
        self::assertCount(1, $this->memory->envelopes(), 'one envelope, nothing else');
    }

    /** @return iterable<string, array{?string, string}> */
    public static function nonLoopback(): iterable
    {
        yield 'remote https' => ['https://ingest.example.invalid', 'custom (remote)'];
        yield 'look-alike host' => ['https://127.0.0.1.example.invalid', 'custom (remote)'];
        yield 'localhost suffix' => ['https://localhost.example.invalid', 'custom (remote)'];
    }

    #[DataProvider('nonLoopback')]
    public function testLocalRefusesANonLoopbackUrlAndSendsNothing(?string $url, string $described): void
    {
        $this->reconfigure(['url' => $url]);
        [$status, $out] = $this->runArtisan(['bugcapsule:test', '--local']);
        self::assertSame(1, $status, $out);
        self::assertStringContainsString('Refused: --local sends only to a loopback URL', $out);
        self::assertStringContainsString('the configured URL is ' . $described, $out);
        self::assertStringNotContainsString('example.invalid', $out);
        self::assertSame(0, $this->memory->sendCount());
        self::assertSame(0, $this->app->make(\BugCapsule\Laravel\Integration::class)->client()?->diagnostics()['counters']['captured']);
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function endpoints(): iterable
    {
        yield 'default hosted' => ['https://api.bugcapsule.com/v1/envelope', false];
        yield 'none' => [null, false];
        yield '127.0.0.1' => ['http://127.0.0.1:8080/v1/envelope', true];
        yield '127.x' => ['http://127.3.4.5/v1/envelope', true];
        yield 'localhost' => ['http://localhost:9/v1/envelope', true];
        yield '::1' => ['http://[::1]:9/v1/envelope', true];
        yield 'https loopback' => ['https://localhost/v1/envelope', true];
        yield 'remote' => ['https://ingest.example.com/v1/envelope', false];
        yield 'look-alike' => ['https://127.0.0.1.nip.example/v1/envelope', false];
        yield '0.0.0.0' => ['http://0.0.0.0/v1/envelope', false];
    }

    #[DataProvider('endpoints')]
    public function testLoopbackRule(?string $endpoint, bool $loopback): void
    {
        self::assertSame($loopback, TestCommand::isLoopbackEndpoint($endpoint));
    }

    public function testSendUsesTheConfiguredUrl(): void
    {
        $this->reconfigure(['url' => 'https://ingest.example.invalid']);
        [$status, $out] = $this->runArtisan(['bugcapsule:test', '--send']);
        self::assertSame(0, $status, $out);
        self::assertCount(1, $this->events());
        self::assertStringContainsString('Delivery: accepted', $out);
    }

    /** @return iterable<string, array{TransportResult, string}> */
    public static function failures(): iterable
    {
        yield 'network drop' => [TransportResult::failed('network'), 'not delivered: network'];
        yield 'receiver rejects' => [TransportResult::outcome(0, ['rejected:invalid' => 1]), 'rejected by the receiver'];
        yield 'retry left queued' => [TransportResult::outcome(0, [], [0], 30.0), 'not delivered: kept for a retry, which bugcapsule:test does not wait for'];
    }

    #[DataProvider('failures')]
    public function testFailedDeliveryExitsOneWithinOneCloseTimeout(TransportResult $result, string $reason): void
    {
        $this->memory->failWith($result);
        $start = hrtime(true);
        [$status, $out] = $this->runArtisan(['bugcapsule:test', '--local']);
        $seconds = (hrtime(true) - $start) / 1e9;
        self::assertSame(1, $status, $out);
        self::assertStringContainsString('Delivery: failed (' . $reason . ')', $out);
        self::assertMatchesRegularExpression('/^Event ID: [0-9a-f-]{36}$/m', $out);
        self::assertLessThan(0.2 + 0.5, $seconds, 'close_timeout 0.2 plus margin');
        // The client is closed afterwards: nothing is retried at exit.
        $client = $this->app->make(\BugCapsule\Laravel\Integration::class)->client();
        self::assertNull($client);
    }

    public function testDroppedByBeforeSendIsReported(): void
    {
        $this->reconfigure(['before_send' => DropEverything::class]);
        [$status, $out] = $this->runArtisan(['bugcapsule:test', '--local']);
        self::assertSame(1, $status);
        self::assertStringContainsString('Delivery: failed (dropped: before_send)', $out);
        self::assertSame(0, $this->memory->sendCount());
    }

    public function testRefusesWhenThePackageIsOff(): void
    {
        $this->reconfigure(['enabled' => false]);
        foreach (['--local', '--send'] as $flag) {
            [$status, $out] = $this->runArtisan(['bugcapsule:test', $flag]);
            self::assertSame(1, $status);
            self::assertStringContainsString('BugCapsule is off (the package is disabled). Nothing was sent.', $out);
        }
        $this->reconfigure(['ingest_key' => null]);
        [$status, $out] = $this->runArtisan(['bugcapsule:test', '--local']);
        self::assertSame(1, $status);
        self::assertStringContainsString('BugCapsule is off (the client is not active; run bugcapsule:doctor). Nothing was sent.', $out);
        self::assertSame(0, $this->memory->sendCount());
    }

    /** @return iterable<string, array{string}> */
    public static function nestedModes(): iterable
    {
        yield 'Artisan::call array form' => ['array'];
        yield 'Artisan::call string form' => ['string'];
        yield 'Kernel::call' => ['kernel'];
        yield '$this->call()' => ['call'];
        yield '$this->callSilent()' => ['silent'];
        yield 'from a queue job' => ['job'];
        yield 'nested Kernel::handle()' => ['handle'];
    }

    /** From inside a running command it refuses, sends nothing and leaves the client open. */
    #[DataProvider('nestedModes')]
    public function testNestedRunIsRefusedAndTheOuterCommandIsStillRecorded(string $mode): void
    {
        [$status, $out] = $this->runArtisan(['fixture:nested-test', $mode]);
        self::assertSame(1, $status);
        self::assertStringContainsString('nested exit 1', $out);
        $integration = $this->app->make(\BugCapsule\Laravel\Integration::class);
        self::assertTrue($integration->isActive(), 'client not closed');
        $this->sendQueued();
        $types = array_map(static fn (array $e): string => $e['exception']['values'][0]['type'] ?? 'message', $this->events());
        self::assertSame(['message', \BugCapsule\Laravel\Tests\Support\FixtureException::class], $types, 'app message and the later exception; no test event');
        $txs = $this->cliTransactions();
        self::assertCount(1, $txs);
        self::assertSame('fixture:nested-test', $txs[0]['name']);
        self::assertSame('internal_error', $txs[0]['status']);
        self::assertSame($txs[0]['traceId'], $this->events()[1]['contexts']['trace']['traceId']);
    }

    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function outsideACommand(): iterable
    {
        yield 'Artisan::call array form' => [static fn (): int => \Illuminate\Support\Facades\Artisan::call('bugcapsule:test', ['--send' => true])];
        yield 'Artisan::call string form' => [static fn (): int => \Illuminate\Support\Facades\Artisan::call('bugcapsule:test --send')];
        yield 'Kernel::call' => [static fn (): int => app(\Illuminate\Contracts\Console\Kernel::class)->call('bugcapsule:test --local')];
        yield 'from a queue job' => [static function (): ?int {
            dispatch_sync(new \BugCapsule\Laravel\Tests\Support\ArtisanJob('bugcapsule:test --local'));

            return \BugCapsule\Laravel\Tests\Support\ArtisanJob::$lastExit;
        }];
    }

    /** Started from code with no kernel-run command around it (scripts, tests, tinker-like): refused. */
    #[DataProvider('outsideACommand')]
    public function testArtisanCallIsRefused(\Closure $run): void
    {
        self::assertSame(1, $run());
        self::assertStringContainsString(TestCommand::REFUSED_NESTED, \Illuminate\Support\Facades\Artisan::output());
        self::assertSame(0, $this->memory->sendCount());
        self::assertSame(0, $this->app->make(\BugCapsule\Laravel\Integration::class)->client()?->diagnostics()['counters']['captured']);
        self::assertTrue($this->app->make(\BugCapsule\Laravel\Integration::class)->isActive());
    }

    public function testFromAnHttpRequestIsRefused(): void
    {
        $this->app['router']->get('/fixture/nested-test', static fn (): string => 'exit ' . \Illuminate\Support\Facades\Artisan::call('bugcapsule:test --local') . ' ' . \Illuminate\Support\Facades\Artisan::output());
        $response = $this->get('/fixture/nested-test');
        $response->assertOk();
        self::assertStringStartsWith('exit 1 ' . TestCommand::REFUSED_NESTED, (string) $response->getContent());
        $integration = $this->app->make(\BugCapsule\Laravel\Integration::class);
        self::assertTrue($integration->isActive(), 'client not closed');
        self::assertSame(0, $integration->client()?->diagnostics()['counters']['captured']);
    }

    public function testTopLevelRunStillWorksAfterARefusedNestedOne(): void
    {
        $this->runArtisan(['fixture:nested-test', 'string']);
        $this->memory->reset();
        [$status, $out] = $this->runArtisan(['bugcapsule:test', '--local']);
        self::assertSame(0, $status, $out);
        self::assertStringContainsString('Delivery: accepted', $out);
    }

    /** @return iterable<string, array{string}> */
    public static function lifecycleHooks(): iterable
    {
        yield 'CommandFinished listener' => ['finished'];
        yield 'Terminating listener' => ['terminating'];
        yield 'app()->terminating() callback' => ['app-terminating'];
    }

    /** After the top-level command finished (its own lifecycle hooks) it refuses; the command's exception still arrives. */
    #[DataProvider('lifecycleHooks')]
    public function testFromALifecycleHookAfterTheCommandIsRefused(string $hook): void
    {
        \BugCapsule\Laravel\Tests\Support\ConsoleFixtures::$hookExit = null;
        [$status] = $this->runArtisan(['fixture:hook-test', $hook]);
        self::assertSame(1, $status);
        self::assertSame(1, \BugCapsule\Laravel\Tests\Support\ConsoleFixtures::$hookExit, 'the hook ran bugcapsule:test');
        self::assertStringContainsString(TestCommand::REFUSED_NESTED, \BugCapsule\Laravel\Tests\Support\ConsoleFixtures::$hookOutput);
        $integration = $this->app->make(\BugCapsule\Laravel\Integration::class);
        self::assertTrue($integration->isActive(), 'client not closed');
        $this->sendQueued();
        $types = array_map(static fn (array $e): string => $e['exception']['values'][0]['type'] ?? 'message', $this->events());
        self::assertSame([\BugCapsule\Laravel\Tests\Support\FixtureException::class], $types, 'the exception; no test event');
        $txs = $this->cliTransactions();
        self::assertCount(1, $txs);
        self::assertSame('internal_error', $txs[0]['status']);
    }

    /** Without command events (Laravel sends none under APP_ENV=testing) it cannot tell a direct run from a nested one: refused, with that reason. */
    public function testWithoutCommandEventsTheRefusalNamesTheCause(): void
    {
        // A tracker that receives no events, as under APP_ENV=testing.
        $this->app->instance(\BugCapsule\Laravel\Console\RunningCommands::class, new \BugCapsule\Laravel\Console\RunningCommands($this->app));
        [$status, $out] = $this->runArtisan(['bugcapsule:test', '--local']);
        self::assertSame(1, $status);
        self::assertStringContainsString(TestCommand::REFUSED_NO_EVENTS, $out);
        self::assertStringNotContainsString(TestCommand::REFUSED_NESTED, $out);
        self::assertSame(0, $this->memory->sendCount());
        self::assertTrue($this->app->make(\BugCapsule\Laravel\Integration::class)->isActive());
    }

    public function testSecondTopLevelRunInTheSameProcessAfterTheFirstStillWorks(): void
    {
        // Each kernel handle() starts anew (in-process runs; a real process has one).
        $this->runArtisan(['fixture:ok']);
        [$status, $out] = $this->runArtisan(['bugcapsule:test', '--local']);
        self::assertSame(0, $status, $out);
    }

    public function testKeyNeverPrinted(): void
    {
        [, $out] = $this->runArtisan(['bugcapsule:test', '--local']);
        self::assertStringNotContainsString(self::KEY, $out);
        self::assertStringNotContainsString(self::KEY, implode('', $this->memory->bodies()));
    }

    /** @param array<string, mixed> $config */
    private function reconfigure(array $config): void
    {
        $this->bugcapsule = $config;
        BugCapsule::close(0.0);
        $this->refreshApplication();
    }
}

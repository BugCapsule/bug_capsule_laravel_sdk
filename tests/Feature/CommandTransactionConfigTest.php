<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Settings;
use BugCapsule\Laravel\Tests\Support\ConsoleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** console.enabled, console.exclude, package off, sampling. */
final class CommandTransactionConfigTest extends ConsoleTestCase
{
    public const DEFAULT_EXCLUDE = ['queue:work', 'queue:listen', 'horizon', 'horizon:*', 'octane:*', 'schedule:work', 'serve', 'tinker', 'pail', 'reverb:start'];

    public function testDefaultsAreOnWithTheLongRunningCommandsExcluded(): void
    {
        $s = Settings::fromConfig(require __DIR__ . '/../../config/bugcapsule.php');
        self::assertTrue($s->consoleEnabled);
        self::assertSame(self::DEFAULT_EXCLUDE, $s->consoleExclude);
        self::assertSame([], $s->warnings);
        // An older published config without the console key: same defaults.
        $old = require __DIR__ . '/../../config/bugcapsule.php';
        unset($old['console']);
        $s = Settings::fromConfig($old);
        self::assertTrue($s->consoleEnabled);
        self::assertSame(self::DEFAULT_EXCLUDE, $s->consoleExclude);
        $s = Settings::fromConfig(['console' => ['enabled' => true]]);
        self::assertSame(self::DEFAULT_EXCLUDE, $s->consoleExclude);
    }

    /** @return iterable<string, array{mixed, bool, list<string>, int}> */
    public static function consoleValues(): iterable
    {
        yield 'off (string)' => [['enabled' => 'false'], false, self::DEFAULT_EXCLUDE, 0];
        yield 'off (0)' => [['enabled' => '0'], false, self::DEFAULT_EXCLUDE, 0];
        yield 'empty env = default' => [['enabled' => ''], true, self::DEFAULT_EXCLUDE, 0];
        yield 'invalid flag' => [['enabled' => 'sometimes'], true, self::DEFAULT_EXCLUDE, 1];
        yield 'comma string' => [['exclude' => 'app:*, migrate'], true, ['app:*', 'migrate'], 0];
        yield 'empty list' => [['exclude' => []], true, [], 0];
        yield 'not a list' => [['exclude' => 42], true, self::DEFAULT_EXCLUDE, 1];
        yield 'bad entries' => [['exclude' => ['ok:*', '', 'has space', "ctl\x01", 7, str_repeat('a', 201)]], true, ['ok:*'], 5];
        yield 'not an array' => ['nope', true, self::DEFAULT_EXCLUDE, 1];
    }

    /** @param list<string> $exclude */
    #[DataProvider('consoleValues')]
    public function testConsoleSettingsAreValidatedWithNameOnlyWarnings(mixed $console, bool $enabled, array $exclude, int $warnings): void
    {
        $s = Settings::fromConfig(['console' => $console]);
        self::assertSame($enabled, $s->consoleEnabled);
        self::assertSame($exclude, $s->consoleExclude);
        self::assertCount($warnings, $s->warnings, implode('; ', $s->warnings));
        foreach ($s->warnings as $w) {
            self::assertStringStartsWith('console', $w);
            self::assertStringNotContainsString('has space', $w, 'names only, never values');
            self::assertStringNotContainsString('sometimes', $w);
        }
    }

    public function testExcludeListIsBounded(): void
    {
        $s = Settings::fromConfig(['console' => ['exclude' => array_map(static fn (int $i): string => 'c' . $i, range(1, 150))]]);
        self::assertCount(100, $s->consoleExclude);
        self::assertSame(['console.exclude has more than 100 entries; the rest are ignored'], $s->warnings);
    }

    public function testExcludedCommandsGetNoTransactionButErrorsAreStillReported(): void
    {
        $this->reconfigure(['console' => ['enabled' => true, 'exclude' => ['fixture:f*']]]);
        [$status] = $this->runArtisan(['fixture:fail']);
        self::assertSame(1, $status);
        $this->runArtisan(['fixture:ok']);
        $this->sendQueued();
        self::assertSame(['fixture:ok'], array_column($this->cliTransactions(), 'name'));
        self::assertCount(1, $this->events());
    }

    public function testNestedCallsInsideAnExcludedCommandGetNothing(): void
    {
        $this->reconfigure(['console' => ['enabled' => true, 'exclude' => ['fixture:nested']]]);
        $this->runArtisan(['fixture:nested']);
        $this->sendQueued();
        self::assertSame([], $this->cliTransactions());
    }

    public function testOwnCommandsAreAlwaysExcluded(): void
    {
        $this->reconfigure(['console' => ['enabled' => true, 'exclude' => []]]);
        $this->runArtisan(['bugcapsule:doctor']);
        $this->runArtisan(['bugcapsule:doctor', '--json']);
        $this->sendQueued();
        self::assertSame([], $this->cliTransactions());
    }

    public function testConsoleDisabledCreatesNoTransactionAndKeepsReporting(): void
    {
        $this->reconfigure(['console' => ['enabled' => false]]);
        [$status] = $this->runArtisan(['fixture:fail']);
        self::assertSame(1, $status);
        $this->sendQueued();
        self::assertSame([], $this->cliTransactions());
        self::assertCount(1, $this->events());
        self::assertArrayNotHasKey('trace', $this->events()[0]['contexts'] ?? []);
        self::assertFalse($this->app->make(Integration::class)->diagnostics()['console']);
    }

    public function testPackageOffCreatesNothing(): void
    {
        $this->reconfigure(['enabled' => false]);
        [$status] = $this->runArtisan(['fixture:fail']);
        self::assertSame(1, $status);
        $this->runArtisan(['fixture:ok']);
        self::assertSame(0, $this->memory->sendCount());
        self::assertNull($this->app->make(Integration::class)->client());
    }

    public function testSampleRateZeroSendsNoTransactionButStillLinksTheTrace(): void
    {
        $this->reconfigure(['traces_sample_rate' => 0]);
        $this->runArtisan(['fixture:ok']);
        $this->runArtisan(['fixture:fail']);
        $this->sendQueued();
        self::assertSame([], $this->transactions());
        self::assertCount(1, $this->events());
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $this->events()[0]['contexts']['trace']['traceId'] ?? '');
    }

    public function testDiagnosticsShowTheConsoleState(): void
    {
        self::assertTrue($this->app->make(Integration::class)->diagnostics()['console']);
    }

    /** @param array<string, mixed> $config */
    private function reconfigure(array $config): void
    {
        $this->bugcapsule = $config;
        \BugCapsule\BugCapsule::close(0.0);
        $this->refreshApplication();
    }
}

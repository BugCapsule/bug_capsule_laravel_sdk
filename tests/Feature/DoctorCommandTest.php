<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\ConsoleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** `php artisan bugcapsule:doctor [--json]`. */
final class DoctorCommandTest extends ConsoleTestCase
{
    public const KEY_CANARY = 'CANARY-key-3e8f-SECRET';
    public const URL_CANARY = 'canary-host-77.example.invalid';

    public function testHealthyTextReportAndExitZero(): void
    {
        [$status, $out] = $this->runArtisan(['bugcapsule:doctor']);
        self::assertSame(0, $status, $out);
        $lines = explode("\n", trim($out));
        self::assertSame('BugCapsule doctor', $lines[0]);
        $labels = array_map(static fn (string $l): string => explode(':', $l, 2)[0], \array_slice($lines, 1));
        self::assertSame(['Status', 'Enabled', 'Active', 'Client', 'Service', 'Environment', 'Release', 'Ingest key', 'URL', 'HTTP requests', 'Exceptions', 'Queue workers', 'Console commands', 'Traces sample rate', 'Queue', 'Counters', 'Transport', 'Versions', 'Warnings', 'Errors', 'Notes', 'Nothing was sent.'], $labels);
        self::assertContains('Status: healthy', $lines);
        self::assertContains('Ingest key: set', $lines);
        self::assertContains('URL: custom (loopback)', $lines);
        self::assertContains('Console commands: on', $lines);
        self::assertContains('Release: not set', $lines);
        self::assertContains('Service: set', $lines);
        self::assertStringNotContainsString(self::KEY, $out);
        self::assertStringNotContainsString('127.0.0.1', $out);
        self::assertStringNotContainsString('laravel-fixture', $out, 'service value not printed');
    }

    public function testJsonReport(): void
    {
        $d = $this->doctorJson();
        self::assertSame('healthy', $d['status']);
        self::assertTrue($d['healthy']);
        self::assertTrue($d['enabled']);
        self::assertTrue($d['active']);
        self::assertSame('package', $d['clientSource']);
        self::assertSame('set', $d['ingestKey']);
        self::assertSame('custom (loopback)', $d['url']);
        self::assertSame(['http' => true, 'reportExceptions' => true, 'queue' => true, 'console' => true], $d['integrations']);
        self::assertSame(1.0, (float) $d['tracesSampleRate']);
        self::assertSame(['items' => 0, 'bytes' => 0], $d['queue']);
        self::assertSame(['captured', 'queued', 'sent', 'rejected', 'dropped'], array_keys($d['counters']));
        self::assertSame(['php', 'laravel', 'package', 'sdk'], array_keys($d['versions']));
        self::assertSame(PHP_VERSION, $d['versions']['php']);
        self::assertSame($this->app->version(), $d['versions']['laravel']);
        self::assertSame(\BugCapsule\Client::VERSION, $d['versions']['sdk']);
        self::assertFalse($d['sent']);
    }

    public function testDoctorNeverFlushesOrSends(): void
    {
        // Something is queued: a flush would send it.
        BugCapsule::captureMessage('queued before doctor');
        $client = $this->app->make(Integration::class)->client();
        self::assertSame(1, $client?->diagnostics()['queue']['items']);
        $this->runArtisan(['bugcapsule:doctor']);
        $d = $this->doctorJson();
        self::assertSame(0, $this->memory->sendCount(), 'no transport I/O');
        self::assertSame(0, $this->memory->closeCount());
        self::assertSame(1, $client->diagnostics()['queue']['items'], 'not flushed');
        self::assertSame(1, $d['queue']['items']);
        self::assertSame(0, $d['counters']['sent']);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string, string}> */
    public static function problems(): iterable
    {
        yield 'package disabled' => [['enabled' => false], 'off', 'Ingest key: set', 'Active: no'];
        yield 'key not set' => [['ingest_key' => null], 'problems', 'Ingest key: not set', 'Active: no'];
        yield 'key rejected' => [['ingest_key' => 'short ' . self::KEY_CANARY], 'problems', 'Ingest key: rejected', 'Errors:'];
        yield 'url rejected' => [['url' => 'http://' . self::URL_CANARY . '/x'], 'problems', 'URL: rejected', 'Active: no'];
        yield 'url with credentials' => [['url' => 'https://user:' . self::KEY_CANARY . '@' . self::URL_CANARY], 'problems', 'URL: rejected', 'Active: no'];
        yield 'bad hook' => [['before_send' => 'not a class'], 'problems', 'Client: none', 'Errors:'];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('problems')]
    public function testProblemsExitOneAndNeverEchoValues(array $config, string $state, string $line1, string $line2): void
    {
        $this->reconfigure($config);
        [$status, $out] = $this->runArtisan(['bugcapsule:doctor']);
        self::assertSame(1, $status, $out);
        self::assertStringContainsString('Status: ' . $state, $out);
        self::assertStringContainsString($line1, $out);
        self::assertStringContainsString($line2, $out);
        [$jsonStatus, $json] = $this->runArtisan(['bugcapsule:doctor', '--json']);
        self::assertSame(1, $jsonStatus);
        self::assertSame($state, json_decode($json, true, 16, JSON_THROW_ON_ERROR)['status']);
        foreach ([self::KEY_CANARY, self::URL_CANARY, 'not a class', 'short'] as $canary) {
            self::assertStringNotContainsString($canary, $out . $json, $canary);
        }
        self::assertSame(0, $this->memory->sendCount());
    }

    public function testRemoteUrlIsNamedButNotPrinted(): void
    {
        $this->reconfigure(['url' => 'https://' . self::URL_CANARY]);
        $d = $this->doctorJson();
        self::assertSame('custom (remote)', $d['url']);
        self::assertTrue($d['healthy']);
        self::assertStringNotContainsString(self::URL_CANARY, json_encode($d, JSON_THROW_ON_ERROR));
    }

    public function testDisabledPackageExplainsWhyAndConsoleOff(): void
    {
        $this->reconfigure(['enabled' => false]);
        $d = $this->doctorJson();
        self::assertSame('off', $d['status']);
        self::assertFalse($d['enabled']);
        self::assertSame('none', $d['clientSource']);
        self::assertSame(['http' => false, 'reportExceptions' => false, 'queue' => false, 'console' => false], $d['integrations']);
        self::assertContains('the package is disabled (bugcapsule.enabled, BUGCAPSULE_ENABLED); nothing is captured or sent', $d['notes']);
    }

    /** Effective state, not the raw config. */
    public function testReleaseTheCoreDroppedIsRejectedAndAnInactiveClientIsNone(): void
    {
        $this->reconfigure(['release' => 'not a release']);
        $d = $this->doctorJson();
        self::assertSame('rejected', $d['release']);
        self::assertTrue($d['healthy'], 'a dropped release is a warning');
        $this->reconfigure(['release' => 'laravel-fixture@1.2.0']);
        self::assertSame('set', $this->doctorJson()['release']);
        $this->reconfigure(['ingest_key' => null]);
        $d = $this->doctorJson();
        self::assertFalse($d['active']);
        self::assertSame('none', $d['clientSource'], 'no active client');
    }

    public function testConsoleOffIsShown(): void
    {
        $this->reconfigure(['console' => ['enabled' => false]]);
        $d = $this->doctorJson();
        self::assertFalse($d['integrations']['console']);
        self::assertTrue($d['healthy'], 'console off is a choice, not a problem');
    }

    public function testWarningsAreListedByNameOnly(): void
    {
        $this->reconfigure(['console' => ['enabled' => 'sometimes', 'exclude' => ['ok', 'bad entry']]]);
        [$status, $out] = $this->runArtisan(['bugcapsule:doctor']);
        self::assertSame(0, $status, 'warnings alone keep it healthy');
        self::assertStringContainsString("Warnings:\n  - console.enabled must be a boolean; using true\n  - console.exclude[1] must be a command-name pattern; ignored", $out);
        self::assertStringNotContainsString('bad entry', $out);
        self::assertStringNotContainsString('sometimes', $out);
    }

    /** @return array<string, mixed> */
    private function doctorJson(): array
    {
        [, $json] = $this->runArtisan(['bugcapsule:doctor', '--json']);

        return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $config */
    private function reconfigure(array $config): void
    {
        $this->bugcapsule = $config;
        BugCapsule::close(0.0);
        $this->refreshApplication();
    }
}

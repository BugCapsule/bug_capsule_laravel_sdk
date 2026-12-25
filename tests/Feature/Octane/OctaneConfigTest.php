<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature\Octane;

use BugCapsule\Laravel\Settings;
use BugCapsule\Laravel\Tests\Support\Octane\OctaneTestCase;
use BugCapsule\Laravel\Tests\Support\Routes;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * bugcapsule.octane.enabled (BUGCAPSULE_OCTANE): on by default under
 * Octane, an opt-out that restores the generic behaviour, invalid values,
 * the package switched off, diagnostics and redaction canaries.
 */
final class OctaneConfigTest extends OctaneTestCase
{
    /** @return iterable<string, array{0: mixed, 1: bool, 2: bool}> value, enabled, warning */
    public static function values(): iterable
    {
        yield 'default (null)' => [null, true, false];
        yield 'empty env' => ['', true, false];
        yield 'true' => [true, true, false];
        yield '"off"' => ['off', false, false];
        yield '"0"' => ['0', false, false];
        yield 'false' => [false, false, false];
        yield '"yes"' => ['yes', true, false];
        yield 'invalid "maybe"' => ['maybe', true, true];
        yield 'invalid 2' => [2, true, true];
        yield 'invalid list' => [['x'], true, true];
    }

    #[DataProvider('values')]
    public function testOctaneEnabledValues(mixed $value, bool $enabled, bool $warning): void
    {
        $base = require __DIR__ . '/../../../config/bugcapsule.php';
        $base['octane'] = ['enabled' => $value];
        $s = Settings::fromConfig($base);

        self::assertSame($enabled, $s->octaneEnabled);
        self::assertSame($warning ? ['octane.enabled must be a boolean; using true'] : [], $s->warnings);
    }

    public function testShorthandAndMissingKey(): void
    {
        $base = require __DIR__ . '/../../../config/bugcapsule.php';
        $base['octane'] = 'off';
        self::assertFalse(Settings::fromConfig($base)->octaneEnabled);
        unset($base['octane']);
        self::assertTrue(Settings::fromConfig($base)->octaneEnabled, 'config published before this version');
    }

    public function testConfigFileReadsBugcapsuleOctaneEnv(): void
    {
        $before = getenv('BUGCAPSULE_OCTANE');
        putenv('BUGCAPSULE_OCTANE=false');
        $_ENV['BUGCAPSULE_OCTANE'] = 'false';
        try {
            $config = require __DIR__ . '/../../../config/bugcapsule.php';
        } finally {
            unset($_ENV['BUGCAPSULE_OCTANE']);
            putenv($before === false ? 'BUGCAPSULE_OCTANE' : 'BUGCAPSULE_OCTANE=' . $before);
        }
        self::assertFalse(Settings::fromConfig($config)->octaneEnabled);
    }

    public function testDiagnosticsUnderOctane(): void
    {
        $w = $this->worker();
        $w->request('GET', '/boom');

        $d = self::integration($w)->diagnostics();
        self::assertSame(['enabled' => true, 'available' => true, 'active' => true, 'worker' => true, 'operation' => null, 'operations' => 1, 'recovered' => 0, 'flushesSkipped' => 0], $d['octane']);
        self::assertFalse($d['flushOnTerminate'], 'the generic terminate flush is off under Octane');
    }

    /** Opt-out: no Octane listeners; the generic behaviour (CLI terminate flush) stays. */
    public function testOptOutRestoresTheGenericBehaviour(): void
    {
        $w = $this->worker(['octane' => ['enabled' => false]]);
        $w->request('GET', '/boom');

        $d = self::integration($w)->diagnostics();
        self::assertFalse($d['octane']['active']);
        self::assertFalse($d['octane']['enabled']);
        self::assertSame(0, $d['octane']['operations']);
        self::assertTrue($d['flushOnTerminate']);
        self::assertCount(1, $this->events(), 'still captured, sent by the terminate flush');
    }

    public function testPackageDisabledHooksNothingUnderOctane(): void
    {
        $w = $this->worker(['enabled' => false]);
        $r = $w->request('GET', '/boom');
        $w->task(static fn (): int => 1);
        $w->stop();

        self::assertSame(500, $r['status'] ?? null);
        self::assertSame(0, $this->memory->sendCount());
        $d = self::integration($w)->diagnostics();
        self::assertFalse($d['active']);
        self::assertFalse($d['octane']['active']);
        self::assertSame(0, $d['octane']['operations']);
        self::assertNull($d['client']);
    }

    /** A fake secret in every request source and in the environment never reaches a payload or diagnostics. */
    public function testRedactionCanaries(): void
    {
        $canary = Routes::CANARY;
        $_ENV['BUGCAPSULE_FIXTURE_SECRET'] = $canary;
        putenv('BUGCAPSULE_FIXTURE_SECRET=' . $canary);
        try {
            $w = $this->worker();
            $r = $w->request(
                'POST',
                '/octane/canary?token=' . $canary,
                ['Authorization' => 'Bearer ' . $canary, 'X-Api-Key' => $canary, 'Cookie' => 'session_secret=' . $canary, 'traceparent' => '00-' . str_repeat('a', 32) . '-' . str_repeat('b', 16) . '-01', 'Content-Type' => 'application/x-www-form-urlencoded'],
                'password=' . $canary,
            );
            $w->request('GET', '/canary?token=' . $canary, ['X-Api-Key' => $canary]);
            $w->task(static function () use ($canary): never {
                throw new \RuntimeException('task with ' . $canary);
            });
            $w->stop();
            $diagnostics = json_encode(self::integration($w)->diagnostics(), JSON_THROW_ON_ERROR);
        } finally {
            unset($_ENV['BUGCAPSULE_FIXTURE_SECRET']);
            putenv('BUGCAPSULE_FIXTURE_SECRET');
        }

        self::assertSame(500, $r['status'] ?? null);
        self::assertCount(3, $this->events());
        $wire = implode("\n", $this->memory->bodies());
        self::assertNotSame('', $wire);
        foreach ([$wire, json_encode($this->memory->envelopes(), JSON_THROW_ON_ERROR), $diagnostics] as $text) {
            self::assertStringNotContainsString($canary, $text);
            self::assertStringNotContainsString('7f3a9c', $text);
            self::assertStringNotContainsString(str_repeat('a', 32), $text, 'untrusted traceparent not continued');
        }
    }
}

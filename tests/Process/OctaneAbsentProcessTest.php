<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Process;

use BugCapsule\Laravel\Tests\Support\Processes;
use PHPUnit\Framework\TestCase;

/**
 * laravel/octane is optional: an app without it (its classes cannot be
 * loaded) boots the package, registers no Octane listeners, and behaves as
 * before; the responses equal those of the app without the package. An
 * Octane older than 2.24 is not handled either.
 */
final class OctaneAbsentProcessTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function child(string $mode, string $script = 'octane-absent.php'): array
    {
        $proc = proc_open([Processes::php(), __DIR__ . '/../Support/' . $script, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, \dirname(__DIR__, 2));
        self::assertIsResource($proc);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        self::assertSame(0, $exit, $stdout . $stderr);
        self::assertSame('', $stderr);

        return json_decode(trim($stdout), true, 16, JSON_THROW_ON_ERROR);
    }

    public function testPackageWorksWithoutOctane(): void
    {
        $with = self::child('with-package');
        $without = self::child('without-package');

        self::assertFalse($with['octaneLoadable']);
        self::assertSame($without['responses'], $with['responses']);
        self::assertSame(200, $with['responses'][0][0]);
        self::assertSame(500, $with['responses'][1][0]);
        self::assertSame(1, $with['events']);
        self::assertSame(['enabled' => true, 'available' => false, 'active' => false, 'worker' => false, 'operation' => null, 'operations' => 0, 'recovered' => 0, 'flushesSkipped' => 0], $with['octane']);
    }

    /**
     * laravel/octane without OperationReleased (before 2.24, which
     * composer.json conflicts with): no Octane handling, the generic
     * behaviour (CLI terminate flush) instead of a degraded one.
     */
    public function testOctaneWithoutOperationReleasedIsNotHandled(): void
    {
        $out = self::child('', 'octane-pre-2.24.php');

        self::assertFalse($out['releaseLoadable']);
        self::assertSame(500, $out['status']);
        self::assertSame(['enabled' => true, 'available' => false, 'active' => false, 'worker' => false, 'operation' => null, 'operations' => 0, 'recovered' => 0, 'flushesSkipped' => 0], $out['octane']);
        self::assertTrue($out['flushOnTerminate']);
        self::assertSame(1, $out['eventsSent'], 'sent by the generic terminate flush');
    }
}

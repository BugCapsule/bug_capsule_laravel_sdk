<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Settings;
use BugCapsule\Laravel\Tests\Support\HorizonTestCase;
use BugCapsule\Laravel\Tests\Support\ProbeJob;

/**
 * queue.horizon=false (BUGCAPSULE_QUEUE_HORIZON=false): every Horizon
 * process (workers included) runs without the package; `queue:work` and
 * everything else are unchanged. Invalid values fall back to true.
 */
final class HorizonSwitchesTest extends HorizonTestCase
{
    protected function defineEnvironment($app): void
    {
        $name = $this->name();
        $this->bugcapsule = match ($name) {
            'testHorizonOffLeavesHorizonWorkersWithoutThePackage', 'testHorizonOffKeepsQueueWork', 'testHorizonOffKeepsANonHorizonCommandThatRunsHorizonWork' => ['queue' => ['enabled' => true, 'tracing' => true, 'propagate' => true, 'horizon' => false]],
            'testPackageDisabled' => ['enabled' => false],
            'testTracingOffKeepsTheRunnerTagOnEvents' => ['queue' => ['enabled' => true, 'tracing' => false, 'propagate' => true, 'horizon' => true]],
            'testQueueDisabledStillSilencesTheMaster' => ['queue' => ['enabled' => false, 'tracing' => true, 'propagate' => true, 'horizon' => true]],
            default => [],
        };
        parent::defineEnvironment($app);
    }

    public function testHorizonOffLeavesHorizonWorkersWithoutThePackage(): void
    {
        $r = QueueTracingBaselineTest::scenario($this, fn (): int => $this->horizonWork());
        self::assertSame(QueueTracingBaselineTest::EXPECTED, array_diff_key($r, ['payloadKeys' => 1]));
        self::assertSame(0, $this->memory->sendCount(), 'nothing captured or sent from horizon:work');
        $d = $this->integration()->diagnostics();
        self::assertFalse($d['active']);
        self::assertSame(['installed' => true, 'enabled' => false, 'process' => 'worker'], $d['horizon']);
    }

    public function testHorizonOffKeepsANonHorizonCommandThatRunsHorizonWork(): void
    {
        $this->startCommand('app:drain');
        ProbeJob::dispatch('ok');
        self::assertSame(0, $this->horizonWork());
        report(new \RuntimeException('after draining'));
        $this->integration()->flush();
        self::assertTrue($this->integration()->isActive(), 'the outer command keeps the package');
        self::assertSame(['installed' => true, 'enabled' => false, 'process' => null], $this->integration()->diagnostics()['horizon']);
        self::assertCount(1, $this->events(), 'the outer command\'s error is sent, as without Horizon support');
    }

    public function testHorizonOffKeepsQueueWork(): void
    {
        ProbeJob::dispatch('fail');
        self::assertSame(0, $this->work());
        self::assertCount(1, $this->attempts());
        self::assertCount(1, $this->events());
        self::assertArrayNotHasKey('queue.runner', $this->events()[0]['tags']);
    }

    public function testTracingOffKeepsTheRunnerTagOnEvents(): void
    {
        ProbeJob::dispatch('fail');
        self::assertSame(0, $this->horizonWork());
        self::assertSame([], $this->attempts());
        $events = $this->events();
        self::assertCount(1, $events);
        self::assertSame('horizon', $events[0]['tags']['queue.runner'] ?? null, 'from the worker process scope');
        self::assertArrayNotHasKey('queue.job', $events[0]['tags'], 'no attempt tags with tracing off');
        // An error reported outside a job (the worker loop) is tagged too.
        report(new \RuntimeException('worker loop'));
        $this->integration()->flush();
        self::assertSame('horizon', $this->events()[1]['tags']['queue.runner'] ?? null);
    }

    public function testQueueDisabledStillSilencesTheMaster(): void
    {
        $this->startCommand('horizon');
        report(new \RuntimeException('master'));
        $this->integration()->flush();
        self::assertSame(0, $this->memory->sendCount());
    }

    public function testPackageDisabled(): void
    {
        $r =QueueTracingBaselineTest::scenario($this, fn (): int => $this->horizonWork());
        self::assertSame(QueueTracingBaselineTest::EXPECTED, array_diff_key($r, ['payloadKeys' => 1]));
        self::assertNotContains('bugcapsule', $r['payloadKeys']);
        self::assertSame(0, $this->memory->sendCount());
        self::assertNull($this->integration()->diagnostics()['horizon']['process'] ?? null);
    }

    /** @return iterable<string, array{mixed, bool, bool}> */
    public static function values(): iterable
    {
        yield 'default' => [null, true, false];
        yield 'empty variable' => ['', true, false];
        yield 'false' => ['false', false, false];
        yield 'off' => ['off', false, false];
        yield '0' => [0, false, false];
        yield 'true' => ['true', true, false];
        yield 'invalid' => ['sometimes', true, true];
        yield 'array' => [['x'], true, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('values')]
    public function testSettingValues(mixed $value, bool $expected, bool $warned): void
    {
        $queue = $value === null ? [] : ['horizon' => $value];
        $s = Settings::fromConfig(['queue' => $queue]);
        self::assertSame($expected, $s->queueHorizon);
        $w = array_values(array_filter($s->warnings, static fn (string $m): bool => str_starts_with($m, 'queue.horizon')));
        self::assertSame($warned ? ['queue.horizon must be a boolean; using true'] : [], $w);
        if (\is_string($value)) {
            foreach ($s->warnings as $m) {
                self::assertStringNotContainsString('sometimes', $m, 'value never echoed');
            }
        }
    }
}

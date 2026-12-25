<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Queue\IsolatingWorker;
use BugCapsule\Laravel\Tests\Support\ProbeJob;
use BugCapsule\Laravel\Tests\Support\QueueTracingTestCase;
use Illuminate\Support\Facades\DB;

/**
 * Opt-out switches: queue.tracing, queue.propagate, queue.enabled and the
 * whole package. Off means no payload key and no attempt transaction.
 */
final class QueueTracingSwitchesTest extends QueueTracingTestCase
{
    private const VALID = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    protected function defineEnvironment($app): void
    {
        $this->bugcapsule = match ($this->name()) {
            'testTracingOffKeepsD10BehaviourAndStillPropagates' => ['queue' => ['enabled' => true, 'tracing' => false]],
            'testPropagationOffWritesNoKeyAndIgnoresInboundKeys' => ['queue' => ['enabled' => true, 'propagate' => false]],
            'testQueueSupportOffChangesNothing' => ['queue' => ['enabled' => false]],
            'testPackageDisabledChangesNothing' => ['enabled' => false],
            'testInvalidSwitchValuesFallBackToOnWithAWarning' => ['queue' => ['enabled' => true, 'tracing' => 'sometimes', 'propagate' => ['x']]],
            'testEnvironmentVariablesTurnTheSwitchesOff' => [],
            default => [],
        };
        parent::defineEnvironment($app);
    }

    private function produce(): void
    {
        $client = $this->integration()->client();
        if ($client === null) {
            ProbeJob::dispatch('fail', 2);

            return;
        }
        $client->startTransaction(['name' => 'producer', 'op' => 'test.producer'], static function (): void {
            ProbeJob::dispatch('fail', 2);
        });
    }

    public function testTracingOffKeepsD10BehaviourAndStillPropagates(): void
    {
        $this->produce();
        self::assertArrayHasKey('bugcapsule', $this->queuedPayloads()[0], 'producers still propagate');
        self::assertSame(0, $this->work());
        self::assertSame([], $this->attempts());
        self::assertCount(2, $this->events(), 'errors still reported per attempt');
        self::assertArrayNotHasKey('queue.attempt', $this->events()[0]['tags']);
        $d = $this->integration()->diagnostics();
        self::assertFalse($d['queueTracing']);
        self::assertTrue($d['queuePropagation']);
        self::assertTrue($d['queue']);
    }

    public function testPropagationOffWritesNoKeyAndIgnoresInboundKeys(): void
    {
        $this->produce();
        self::assertArrayNotHasKey('bugcapsule', $this->queuedPayloads()[0]);
        DB::table('jobs')->delete();
        $this->insertRawJob(['bugcapsule' => ['v' => 1, 'traceparent' => self::VALID]]);
        self::assertSame(0, $this->work());
        $tx = $this->attempts()[0];
        self::assertNotSame('4bf92f3577b34da6a3ce929d0e0e4736', $tx['traceId']);
        self::assertNull($tx['parentSpanId'] ?? null);
        self::assertFalse($this->integration()->diagnostics()['queuePropagation']);
    }

    public function testQueueSupportOffChangesNothing(): void
    {
        self::assertNotInstanceOf(IsolatingWorker::class, $this->app->make('queue.worker'));
        $this->produce();
        self::assertArrayNotHasKey('bugcapsule', $this->queuedPayloads()[0]);
        self::assertSame(0, $this->work());
        self::assertSame([], $this->attempts());
        $d = $this->integration()->diagnostics();
        self::assertFalse($d['queueTracing']);
        self::assertFalse($d['queuePropagation']);
    }

    public function testPackageDisabledChangesNothing(): void
    {
        $this->produce();
        self::assertArrayNotHasKey('bugcapsule', $this->queuedPayloads()[0]);
        self::assertSame(0, $this->work());
        self::assertSame(0, $this->memory->sendCount());
        self::assertSame(1, DB::table('failed_jobs')->count());
    }

    public function testInvalidSwitchValuesFallBackToOnWithAWarning(): void
    {
        $d = $this->integration()->diagnostics();
        self::assertTrue($d['queueTracing']);
        self::assertTrue($d['queuePropagation']);
        self::assertContains('queue.tracing must be a boolean; using true', $d['warnings']);
        self::assertContains('queue.propagate must be a boolean; using true', $d['warnings']);
        foreach ($d['warnings'] as $w) {
            self::assertStringNotContainsString('sometimes', $w, 'values are never echoed');
        }
    }

    public function testEnvironmentVariablesTurnTheSwitchesOff(): void
    {
        $this->setEnv('BUGCAPSULE_QUEUE_TRACING', 'false');
        $this->setEnv('BUGCAPSULE_QUEUE_PROPAGATE', 'off');
        try {
            $config = require \BugCapsule\Laravel\BugCapsuleServiceProvider::configFile();
        } finally {
            $this->setEnv('BUGCAPSULE_QUEUE_TRACING', '');
            $this->setEnv('BUGCAPSULE_QUEUE_PROPAGATE', '');
        }
        $s = \BugCapsule\Laravel\Settings::fromConfig($config);
        self::assertFalse($s->queueTracing);
        self::assertFalse($s->queuePropagate);
        $defaults = \BugCapsule\Laravel\Settings::fromConfig(require \BugCapsule\Laravel\BugCapsuleServiceProvider::configFile());
        self::assertTrue($defaults->queueTracing, 'on by default');
        self::assertTrue($defaults->queuePropagate, 'on by default');
        self::assertSame([], $defaults->warnings);
    }

    private function setEnv(string $name, string $value): void
    {
        if ($value === '') {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            return;
        }
        putenv($name . '=' . $value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}

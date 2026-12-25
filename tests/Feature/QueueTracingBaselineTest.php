<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\ProbeJob;
use BugCapsule\Laravel\Tests\Support\QueueTracingTestCase;
use BugCapsule\Laravel\Tests\Support\UniqueProbeJob;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Baseline for the queue tracing scenarios: the same jobs without the package.
 * QueueTracingHostTest runs them with the package and expects the same
 * Laravel results (attempts, jobs and failed_jobs rows, batch state).
 */
final class QueueTracingBaselineTest extends QueueTracingTestCase
{
    protected bool $withProvider = false;

    /** @return array{attempts: list<int>, jobs: int, failed: int, batchesFinished: int, exit: int, payloadKeys: list<string>} */
    public static function scenario(QueueTracingTestCase $t, \Closure $work): array
    {
        $attempts = [];
        Event::listen(JobProcessing::class, static function (JobProcessing $e) use (&$attempts): void {
            $attempts[] = $e->job->attempts();
        });
        ProbeJob::dispatch('fail', 2);
        ProbeJob::dispatch('release-once', 3);
        ProbeJob::dispatch('fail-once', 2);
        ProbeJob::dispatch('ok');
        Bus::chain([new ProbeJob('ok'), new ProbeJob('ok')])->dispatch();
        Bus::batch([new ProbeJob('ok'), new ProbeJob('fail')])->allowFailures()->dispatch();
        UniqueProbeJob::dispatch('ok');
        UniqueProbeJob::dispatch('ok');
        $keys = [];
        foreach (DB::table('jobs')->pluck('payload') as $raw) {
            $keys = array_merge($keys, array_keys(json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR)));
        }
        $keys = array_values(array_unique($keys));
        sort($keys);
        $exit = $work();

        return [
            'attempts' => $attempts,
            'jobs' => DB::table('jobs')->count(),
            'failed' => DB::table('failed_jobs')->count(),
            'batchesFinished' => DB::table('job_batches')->whereNotNull('finished_at')->count(),
            'exit' => $exit,
            'payloadKeys' => $keys,
        ];
    }

    public const EXPECTED = [
        // fail ×2, release-once ×2, fail-once ×2, ok, chain ×2, batch ×2, unique ×1
        'attempts' => [1, 1, 1, 1, 1, 1, 1, 1, 2, 2, 2, 1],
        'jobs' => 0,
        'failed' => 2,
        // a batch with an allowed failure is not marked finished by Laravel
        'batchesFinished' => 0,
        'exit' => 0,
    ];

    public function testScenarioWithoutThePackage(): void
    {
        $r = self::scenario($this, fn (): int => $this->work());
        self::assertSame(self::EXPECTED, array_diff_key($r, ['payloadKeys' => 1]));
        self::assertNotContains('bugcapsule', $r['payloadKeys']);
        self::assertSame(0, $this->memory->sendCount());
    }
}

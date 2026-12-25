<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\ProbeJob;
use BugCapsule\Laravel\Tests\Support\QueueTracingTestCase;
use Illuminate\Support\Facades\DB;

/** The baseline scenario with the package: Laravel's results are the same. */
final class QueueTracingHostTest extends QueueTracingTestCase
{
    public function testSameLaravelResultsAsWithoutThePackage(): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $r = $client->startTransaction(['name' => 'producer', 'op' => 'test.producer'], fn (): array => QueueTracingBaselineTest::scenario($this, fn (): int => 0));
        $r['exit'] = $this->work();
        $r['attempts'] = array_map(static fn (array $t): int => (int) $t['tags']['queue.attempt'], $this->attempts());
        // Attempts are counted from the attempt transactions here (the
        // baseline listener was registered inside the producer callback).
        self::assertSame(QueueTracingBaselineTest::EXPECTED, array_diff_key(array_merge($r, ['jobs' => DB::table('jobs')->count(), 'failed' => DB::table('failed_jobs')->count(), 'batchesFinished' => DB::table('job_batches')->whereNotNull('finished_at')->count()]), ['payloadKeys' => 1]));
        self::assertContains('bugcapsule', $r['payloadKeys'], 'dispatched inside a trace');
        self::assertCount(12, $this->attempts(), 'one transaction per attempt, no duplicates');
    }

    public function testPayloadIsTheBaselinesPlusOneKey(): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        ProbeJob::dispatch('ok', 1, 'same-args');
        $client->startTransaction(['name' => 'p', 'op' => 'test.producer'], static function (): void {
            ProbeJob::dispatch('ok', 1, 'same-args');
        });
        [$plain, $traced] = $this->queuedPayloads();
        $meta = $traced['bugcapsule'];
        unset($traced['bugcapsule']);
        foreach (['uuid', 'createdAt'] as $varies) {
            unset($plain[$varies], $traced[$varies]);
        }
        self::assertSame($plain, $traced, 'everything else identical, in the same order');
        self::assertSame(['v', 'traceparent'], array_keys($meta));

        // The failed_jobs row keeps the payload Laravel stored, key included.
        DB::table('jobs')->delete();
        $client->startTransaction(['name' => 'p2', 'op' => 'test.producer'], static function (): void {
            ProbeJob::dispatch('fail');
        });
        $stored = (string) DB::table('jobs')->value('payload');
        self::assertSame(0, $this->work());
        $failed = json_decode((string) DB::table('failed_jobs')->value('payload'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(json_decode($stored, true, 512, JSON_THROW_ON_ERROR)['bugcapsule'], $failed['bugcapsule']);
        self::assertSame('dead_letter', $this->attempts()[0]['tags']['queue.outcome']);
    }
}

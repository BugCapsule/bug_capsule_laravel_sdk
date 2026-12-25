<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use BugCapsule\Laravel\Integration;
use Illuminate\Support\Facades\DB;

/**
 * Helpers for the queue tracing tests: a real `queue:work` on the
 * database driver (SQLite in memory), an in-memory transport, sample rate 1.
 */
abstract class QueueTracingTestCase extends QueueTestCase
{
    protected function setUp(): void
    {
        ProbeJob::$seen = [];
        parent::setUp();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.batching', ['database' => 'testing', 'table' => 'job_batches']);
    }

    /** Payloads of the rows waiting in the jobs table, oldest first. @return list<array<string, mixed>> */
    protected function queuedPayloads(): array
    {
        $out = [];
        foreach (DB::table('jobs')->orderBy('id')->pluck('payload') as $raw) {
            $out[] = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
        }

        return $out;
    }

    /** Transactions with op queue.process, in the order they were sent. @return list<array<string, mixed>> */
    protected function attempts(): array
    {
        return array_values(array_filter($this->transactions(), static fn (array $t): bool => ($t['op'] ?? null) === 'queue.process'));
    }

    /** @param array<string, mixed> $tx @return list<array<string, mixed>> */
    protected static function spansOf(array $tx, string $op): array
    {
        return array_values(array_filter($tx['spans'] ?? [], static fn (array $s): bool => ($s['op'] ?? null) === $op));
    }

    protected function integration(): Integration
    {
        return $this->app->make(Integration::class);
    }

    /** Inserts a raw job row (as another producer would), for inbound-metadata tests. @param array<string, mixed> $extra */
    protected function insertRawJob(array $extra): void
    {
        $payload = [
            'uuid' => '00000000-0000-4000-8000-' . str_pad((string) random_int(0, 999999999999), 12, '0', STR_PAD_LEFT),
            'displayName' => ProbeJob::class,
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'maxTries' => null,
            'maxExceptions' => null,
            'failOnTimeout' => false,
            'backoff' => null,
            'timeout' => null,
            'retryUntil' => null,
            'data' => ['commandName' => ProbeJob::class, 'command' => serialize(new ProbeJob('ok'))],
        ] + $extra;
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\HorizonTestCase;
use BugCapsule\Laravel\Tests\Support\ProbeJob;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Event;

/**
 * Horizon without the package (only Horizon's provider): the results that
 * HorizonTest must reproduce with the package installed.
 */
final class HorizonBaselineTest extends HorizonTestCase
{
    protected bool $withProvider = false;

    /**
     * Pushes one job and one delayed job through Horizon's RedisQueue.
     *
     * @return array{keys: list<list<string>>, ids: list<bool>, queued: list<bool>, types: list<mixed>, silenced: list<mixed>}
     */
    public static function producerScenario(HorizonTestCase $t, array &$payloads, array &$queuedPayloads): array
    {
        Event::listen(JobQueued::class, static function (JobQueued $e) use (&$queuedPayloads): void {
            $queuedPayloads[] = $e->payload;
        });
        ProbeJob::dispatch('ok')->onConnection('redis');
        ProbeJob::dispatch('ok')->onConnection('redis')->delay(60);
        $payloads = (fn (): array => $this->redisPayloads())->call($t);
        $keys = [];
        $ids = [];
        foreach ($payloads as $p) {
            $k = array_keys($p);
            sort($k);
            $keys[] = $k;
            $ids[] = $p['id'] === $p['uuid'];
        }

        return [
            'keys' => $keys,
            'ids' => $ids,
            'queued' => array_map(static fn (mixed $raw): bool => \is_string($raw) && str_starts_with($raw, '{"uuid":"'), $queuedPayloads),
            'types' => array_column($payloads, 'type'),
            'silenced' => array_column($payloads, 'silenced'),
        ];
    }

    /** Keys Laravel's RedisQueue and Horizon add to every Laravel payload. */
    public const HORIZON_KEYS = ['attempts', 'id', 'pushedAt', 'silenced', 'tags', 'type'];

    public function testHorizonProducerWithoutThePackage(): void
    {
        $payloads = [];
        $queued = [];
        $r = self::producerScenario($this, $payloads, $queued);
        self::assertCount(2, $payloads, 'push() and later() wrote one payload each');
        foreach ($r['keys'] as $keys) {
            self::assertSame(self::expectedKeys(), $keys);
        }
        self::assertSame([true, true], $r['ids']);
        self::assertSame([true, true], $r['queued'], 'JobQueued payloads start with the uuid');
        self::assertSame(['job', 'job'], $r['types']);
        self::assertSame([false, false], $r['silenced']);
        self::assertSame(0, $this->memory->sendCount());
    }

    public function testHorizonWorkerScenarioWithoutThePackage(): void
    {
        $r = QueueTracingBaselineTest::scenario($this, fn (): int => $this->horizonWork());
        self::assertSame(QueueTracingBaselineTest::EXPECTED, array_diff_key($r, ['payloadKeys' => 1]));
        self::assertNotContains('bugcapsule', $r['payloadKeys']);
        self::assertSame(0, $this->memory->sendCount());
    }

    /**
     * The keys of a plain Laravel payload of the running version (they differ
     * between Laravel majors), plus HORIZON_KEYS, sorted.
     *
     * @return list<string>
     */
    public static function expectedKeys(): array
    {
        $queue = app('queue')->connection('database');
        $raw = (fn (): string => $this->createPayload(new ProbeJob('ok'), 'default'))->call($queue);
        $keys = array_values(array_unique([...array_keys(json_decode($raw, true, 512, JSON_THROW_ON_ERROR)), ...self::HORIZON_KEYS]));
        sort($keys);

        return $keys;
    }
}

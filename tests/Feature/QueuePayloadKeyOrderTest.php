<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\ProbeJob;
use BugCapsule\Laravel\Tests\Support\QueueTracingTestCase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

/** An app provider that boots after the package and writes its own "bugcapsule" payload key (AppServiceProvider::boot()). */
final class AppKeyAfterPackageProvider extends ServiceProvider
{
    public function boot(): void
    {
        Queue::createPayloadUsing(static fn (): array => ['bugcapsule' => 'the app\'s own']);
    }
}

/**
 * QA F2: the app's own "bugcapsule" key wins whatever the callback order,
 * and the counters and producer spans say so.
 */
final class QueuePayloadKeyOrderTest extends QueueTracingTestCase
{
    protected function getPackageProviders($app): array
    {
        $providers = parent::getPackageProviders($app);
        if ($this->name() === 'testAppCallbackRegisteredInBootAfterThePackage') {
            $providers[] = AppKeyAfterPackageProvider::class;
        }

        return $providers;
    }

    private function produce(): array
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $client->startTransaction(['name' => 'p', 'op' => 'test.producer'], static function (): void {
            ProbeJob::dispatch('ok');
        });
        self::assertSame('the app\'s own', $this->queuedPayloads()[0]['bugcapsule']);
        self::assertSame(0, $this->work());
        $producer = array_values(array_filter($this->transactions(), static fn (array $t): bool => $t['name'] === 'p'))[0];

        return [$producer, $this->integration()->diagnostics()['queueCounters']];
    }

    public function testAppCallbackRegisteredInBootAfterThePackage(): void
    {
        [$producer, $counters] = $this->produce();
        self::assertSame(1, $counters['skippedExisting']);
        self::assertSame(0, $counters['propagated']);
        self::assertSame([], self::spansOf($producer, 'queue.publish'), 'no orphan producer span');
    }

    public function testAppCallbackRegisteredAtRuntimeAfterBoot(): void
    {
        Queue::createPayloadUsing(static fn (): array => ['bugcapsule' => 'the app\'s own']);
        [$producer, $counters] = $this->produce();
        self::assertSame(0, $counters['propagated'], 'the key written was replaced: not counted as propagated');
        self::assertSame(1, $counters['overwritten']);
        $publish = self::spansOf($producer, 'queue.publish');
        self::assertCount(1, $publish, 'the span exists (the dispatch happened); it is ended, not left open');
        self::assertSame('ok', $publish[0]['status']);
    }
}

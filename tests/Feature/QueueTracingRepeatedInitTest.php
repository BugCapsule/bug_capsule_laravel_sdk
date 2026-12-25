<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Tests\Support\ProbeJob;
use BugCapsule\Laravel\Tests\Support\QueueTracingTestCase;

/** The provider registered and booted again adds no second payload hook or listener. */
final class QueueTracingRepeatedInitTest extends QueueTracingTestCase
{
    /** Payload callbacks registered by the package (Laravel's Context provider adds one of its own). */
    private static function payloadCallbacks(): int
    {
        $p = new \ReflectionProperty(\Illuminate\Queue\Queue::class, 'createPayloadCallbacks');
        $n = 0;
        foreach ((array) $p->getValue() as $cb) {
            if ($cb instanceof \Closure && (new \ReflectionFunction($cb))->getClosureScopeClass()?->getName() === \BugCapsule\Laravel\Integration::class) {
                $n++;
            }
        }

        return $n;
    }

    public function testNoDoubleHooks(): void
    {
        $before = self::payloadCallbacks();
        self::assertSame(1, $before, 'the package registered one payload callback');
        $this->app->register(BugCapsuleServiceProvider::class, true);
        $provider = new BugCapsuleServiceProvider($this->app);
        $provider->register();
        $provider->boot();
        self::assertSame($before, self::payloadCallbacks());

        $client = $this->integration()->client();
        self::assertNotNull($client);
        $client->startTransaction(['name' => 'p', 'op' => 'test.producer'], static function (): void {
            ProbeJob::dispatch('fail', 2);
        });
        self::assertSame(0, $this->work());
        $txs = $this->attempts();
        self::assertCount(2, $txs, 'one transaction per attempt');
        self::assertCount(2, $this->events(), 'one event per attempt');
        $producer = array_values(array_filter($this->transactions(), static fn (array $t): bool => $t['name'] === 'p'))[0];
        self::assertCount(1, self::spansOf($producer, 'queue.publish'));
        self::assertSame(0, $client->diagnostics()['tracing']['counters']['duplicateFinish']);
    }
}

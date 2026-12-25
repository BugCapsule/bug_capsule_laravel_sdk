<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Http\TraceRequests;
use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\TestCase;
use BugCapsule\Transport\InMemoryTransport;
use BugCapsule\Transport\TransportInterface;
use Illuminate\Contracts\Http\Kernel as HttpKernel;

/** Section 05 Client row: repeated init, close, several applications. */
final class LifecycleTest extends TestCase
{
    public function testRegisteringAndBootingAgainAddsNothingTwice(): void
    {
        $integration = $this->app->make(Integration::class);
        $client = $integration->client();
        self::assertNotNull($client);

        $this->app->register(BugCapsuleServiceProvider::class, true);
        $this->app->register(new BugCapsuleServiceProvider($this->app), true);
        (new BugCapsuleServiceProvider($this->app))->boot();

        self::assertSame($integration, $this->app->make(Integration::class));
        self::assertSame($client, $integration->client());
        self::assertSame($client, BugCapsule::client());
        $global = $this->app->make(HttpKernel::class)->getGlobalMiddleware();
        self::assertSame([0], array_keys($global, TraceRequests::class, true));

        $this->get('/boom')->assertStatus(500);
        self::assertCount(1, $this->events(), 'one reportable callback, not three');
        self::assertCount(1, $this->transactions());
        self::assertSame(1, $client->diagnostics()['counters']['captured']);
    }

    public function testEventsAreSentAtTerminateWithinCloseTimeout(): void
    {
        $client = BugCapsule::client();
        self::assertNotNull($client);

        $this->get('/boom')->assertStatus(500); // MakesHttpRequests runs Kernel::terminate()

        self::assertGreaterThanOrEqual(1, $this->memory->sendCount());
        self::assertSame(0, $client->diagnostics()['queue']['items']);
        self::assertSame(0.2, $client->options()->closeTimeout);
    }

    public function testCloseTurnsThePackageOffAndRequestsKeepWorking(): void
    {
        $integration = $this->app->make(Integration::class);
        self::assertTrue($integration->isActive());
        self::assertTrue($integration->close(0.2));
        self::assertTrue($integration->close(0.2), 'closing twice is safe');
        self::assertNull($integration->client());
        self::assertNull(BugCapsule::client());
        self::assertSame(1, $this->memory->closeCount());

        $before = $this->memory->sendCount();
        $this->get('/ok')->assertOk()->assertSee('ok-body');
        $this->get('/boom')->assertStatus(500);
        report(new \RuntimeException('after close'));
        self::assertSame($before, $this->memory->sendCount());
    }

    public function testEachApplicationGetsItsOwnClientAndNothingIsSentTwice(): void
    {
        $transports = [];
        for ($i = 0; $i < 20; $i++) {
            $this->memory = $transports[$i] = new InMemoryTransport();
            $this->refreshApplication();
            $this->get('/boom')->assertStatus(500);
            $this->get('/ok')->assertOk();
        }
        foreach ($transports as $i => $t) {
            self::assertCount(1, $t->events(), "app $i");
            $txs = 0;
            foreach ($t->envelopes() as $e) {
                foreach ($e['items'] as $item) {
                    $txs += $item['type'] === 'transaction' ? 1 : 0;
                }
            }
            self::assertSame(2, $txs, "app $i");
        }
        self::assertSame(1, $transports[0]->closeCount(), 'the previous default client is closed by the next init');
    }

    public function testTwoClientsWithDifferentKeysStayApart(): void
    {
        $other = new InMemoryTransport();
        $second = new \BugCapsule\Client([
            'ingestKey' => 'second-key-not-real-0002',
            'service' => 'other-service',
            'url' => 'http://127.0.0.1:9',
            'transport' => $other,
        ], []);

        $this->get('/boom')->assertStatus(500);
        $second->captureException(new \RuntimeException('second'));
        $second->flush(0.2);

        self::assertCount(1, $this->events());
        self::assertSame('laravel-fixture', $this->events()[0]['tags']['service.name']);
        self::assertCount(1, $other->events());
        self::assertSame('other-service', $other->events()[0]['tags']['service.name']);
        self::assertArrayNotHasKey('framework', $other->events()[0]['tags']);
        $second->close(0.0);
    }

    public function testTransportThatThrowsDoesNotBreakTheApplication(): void
    {
        $this->memory->throwOnSend(new \RuntimeException('network down'));

        $this->get('/boom')->assertStatus(500);
        $this->get('/ok')->assertOk()->assertSee('ok-body');
        self::assertTrue($this->app->bound(TransportInterface::class));
    }
}

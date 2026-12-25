<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature\Octane;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Tests\Support\Octane\EarlyListenerProvider;
use BugCapsule\Laravel\Tests\Support\Octane\OctaneTestCase;
use BugCapsule\Laravel\Tests\Support\Octane\WorkerWideScopeProvider;
use BugCapsule\Scope;
use Illuminate\Foundation\Application;

/**
 * The worker scope endOperation() restores is copied while the worker
 * boots, before any operation: what a listener that runs before the
 * package's RequestReceived listener sets on the FIRST request reaches that
 * request only, never the worker scope. What providers and
 * WorkerStarting listeners configure is worker-wide.
 */
final class OctaneWorkerScopeTest extends OctaneTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        EarlyListenerProvider::reset();
    }

    protected function tearDown(): void
    {
        EarlyListenerProvider::reset();
        parent::tearDown();
    }

    /** @param list<array<string, mixed>> $events */
    private static function assertOnlyFirstRequestCarriesEarlyScope(array $events): void
    {
        self::assertCount(3, $events);
        self::assertSame('1', $events[0]['tags']['early.n'] ?? null, 'the listener\'s tag reaches its own request');
        self::assertSame('early-user-1', $events[0]['user']['id'] ?? null);
        self::assertStringContainsString('early-crumb-1', json_encode($events[0]['breadcrumbs'] ?? [], JSON_THROW_ON_ERROR));
        foreach ([1, 2] as $k) {
            self::assertArrayNotHasKey('early.n', $events[$k]['tags'], 'event ' . $k . ' leaked the first request\'s tag');
            self::assertNull($events[$k]['user']['id'] ?? null, 'event ' . $k . ' leaked the first request\'s user');
            self::assertStringNotContainsString('early-crumb', json_encode($events[$k], JSON_THROW_ON_ERROR), 'event ' . $k . ' leaked a breadcrumb');
        }
    }

    /** Listener registered before any provider boots (QA probe P2). */
    public function testListenerBeforeThePackageOnTheFirstRequestDoesNotLeak(): void
    {
        $w = $this->worker(configure: static function (Application $app): void {
            $app['events']->listen('Laravel\\Octane\\Events\\RequestReceived', static function (): void {
                if (EarlyListenerProvider::$on) {
                    BugCapsule::configureScope(static function (Scope $s): void {
                        $s->setTag('early.n', '1');
                        $s->setUser('early-user-1');
                        $s->addBreadcrumb(['category' => 'fixture', 'message' => 'early-crumb-1']);
                    });
                }
            });
        });
        EarlyListenerProvider::$on = true;
        $w->request('GET', '/boom');
        EarlyListenerProvider::$on = false;
        $w->request('GET', '/boom');
        $w->request('GET', '/boom');

        self::assertOnlyFirstRequestCarriesEarlyScope($this->events());
    }

    /** Real ordering: an app provider's register() adds the listener (it runs before the package's). */
    public function testListenerFromAProviderRegisterMethodDoesNotLeak(): void
    {
        $w = $this->worker(providers: [EarlyListenerProvider::class]);
        EarlyListenerProvider::$on = true;
        $w->request('GET', '/boom');
        EarlyListenerProvider::$on = false;
        $w->request('GET', '/boom');
        $w->task(static function (): int {
            BugCapsule::captureMessage('task after the first request');

            return 1;
        });

        self::assertSame(2, EarlyListenerProvider::$calls, 'both requests went through the early listener');
        self::assertOnlyFirstRequestCarriesEarlyScope($this->events());
        $client = self::integration($w)->client();
        self::assertNotNull($client);
        self::assertSame(['framework' => 'laravel'], $client->currentScope()->snapshot()['tags']);
        self::assertNull($client->currentScope()->snapshot()['userId']);
        self::assertSame([], $client->currentScope()->snapshot()['breadcrumbs']);
    }

    public function testBootAndWorkerStartingConfigurationIsWorkerWide(): void
    {
        $w = $this->worker(providers: [WorkerWideScopeProvider::class, EarlyListenerProvider::class]);
        EarlyListenerProvider::$on = true;
        $w->request('GET', '/boom');
        EarlyListenerProvider::$on = false;
        $w->request('GET', '/octane/after/2');
        $w->request('GET', '/boom');
        $w->task(static function (): int {
            BugCapsule::captureMessage('task');

            return 1;
        });

        $events = $this->events();
        self::assertCount(3, $events);
        foreach ($events as $k => $event) {
            self::assertSame('yes', $event['tags']['worker.boot'] ?? null, 'event ' . $k);
            self::assertSame('yes', $event['tags']['worker.started'] ?? null, 'event ' . $k);
            self::assertArrayNotHasKey('after.n', $event['tags'], 'event ' . $k);
        }
        self::assertSame('1', $events[0]['tags']['early.n'] ?? null);
        self::assertArrayNotHasKey('early.n', $events[1]['tags']);
        self::assertArrayNotHasKey('early.n', $events[2]['tags']);
    }

    /** The copy is not retaken once an operation ran (a late WorkerStarting changes nothing). */
    public function testWorkerScopeIsNotRetakenAfterTheFirstOperation(): void
    {
        $w = $this->worker();
        $w->request('GET', '/ok');
        BugCapsule::configureScope(static fn (Scope $s) => $s->setTag('between', 'ops'));
        self::integration($w)->captureWorkerScope();
        $w->request('GET', '/boom');
        $w->request('GET', '/boom');

        $events = $this->events();
        self::assertCount(2, $events);
        self::assertSame('ops', $events[0]['tags']['between'] ?? null, 'set outside any operation: visible to the next one');
        self::assertArrayNotHasKey('between', $events[1]['tags'], 'not part of the worker scope');
    }
}

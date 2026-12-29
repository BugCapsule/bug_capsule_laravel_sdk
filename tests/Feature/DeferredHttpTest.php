<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Http\TraceRequests;
use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\TestCase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class DeferredHttpTest extends TestCase
{
    public function testEagerAndDeferredRequestsShareOneTraceAndOneRoute(): void
    {
        BugCapsule::close();
        $integration = new Integration($this->app);
        self::assertTrue($integration->deferFpm());
        $request = Request::create('/orders/123');
        $request->setRouteResolver(static fn () => new \Illuminate\Routing\Route('GET', 'orders/{id}', static fn () => null));
        $middleware = new TraceRequests($integration);
        $middleware->handle($request, static function () use ($integration) {
            self::assertSame(BugCapsule::client(), $integration->client());
            self::assertSame('GET /orders/{id}', $integration->requestTransaction()?->getName());

            return new Response('ok');
        });
        self::assertNull($integration->requestTransaction());
        $integration->flush();
        self::assertCount(1, $this->memory->envelopes());
    }

    public function testUnselectedRequestCanActivateOnException(): void
    {
        BugCapsule::close();
        $this->app['config']->set('bugcapsule.traces_sample_rate', 1e-20);
        $integration = new Integration($this->app);
        self::assertTrue($integration->deferFpm());
        (new TraceRequests($integration))->handle(Request::create('/orders/123'), static function () use ($integration) {
            self::assertTrue($integration->isDeferred());
            BugCapsule::captureException(new \RuntimeException('test'));
            self::assertFalse($integration->isDeferred());

            return new Response('ok');
        });
        $integration->flush();
        self::assertCount(1, $this->memory->events());
    }
}

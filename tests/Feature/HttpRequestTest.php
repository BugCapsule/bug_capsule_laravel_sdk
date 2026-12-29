<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Http\TraceRequests;
use BugCapsule\Laravel\Tests\Support\FixtureException;
use BugCapsule\Laravel\Tests\Support\TestCase;
use Illuminate\Contracts\Http\Kernel as HttpKernel;

/** One request transaction per request: section 06 HTTP row. */
final class HttpRequestTest extends TestCase
{
    public function testMiddlewareIsGlobalAndFirst(): void
    {
        $kernel = $this->app->make(HttpKernel::class);
        self::assertInstanceOf(\Illuminate\Foundation\Http\Kernel::class, $kernel);
        $global = $kernel->getGlobalMiddleware();
        self::assertSame(TraceRequests::class, $global[0]);
        self::assertSame(1, \count(array_keys($global, TraceRequests::class, true)));
    }

    public function testTerminationReusesTheStatelessMiddleware(): void
    {
        self::assertSame($this->app->make(TraceRequests::class), $this->app->make(TraceRequests::class));
    }

    public function testMatchedTemplateAvoidsCallingTheFallbackResolver(): void
    {
        $integration = $this->app->make(\BugCapsule\Laravel\Integration::class);
        $client = $integration->client();
        self::assertNotNull($client);
        $tx = $client->startRequest(['method' => 'GET']);
        $integration->setRequestTransaction($tx, 'GET');
        $request = \Illuminate\Http\Request::create('/orders/42');
        $calls = 0;
        $request->setRouteResolver(static function () use (&$calls) {
            ++$calls;

            return new \Illuminate\Routing\Route('GET', 'orders/{id}', static fn () => null);
        });
        $integration->nameUnmatchedRequest($request);
        $integration->nameUnmatchedRequest($request);
        self::assertSame(1, $calls);
        self::assertSame('GET /orders/{id}', $tx->getName());
        $integration->setRequestTransaction(null);
        $client->finishRequest(200);
    }

    public function testSuccessIsOneOkTransactionWithRouteTemplate(): void
    {
        $this->get('/users/42?token=abc')->assertOk()->assertSee('user 42');

        $tx = $this->onlyTransaction();
        self::assertSame('GET /users/{id}', $tx['name']);
        self::assertSame('http.server', $tx['op']);
        self::assertSame('ok', $tx['status']);
        self::assertSame('GET', $tx['tags']['http.method']);
        self::assertSame('/users/{id}', $tx['tags']['http.route']);
        self::assertSame('200', $tx['tags']['http.response.status_code']);
        self::assertSame('laravel', $tx['tags']['framework']);
        self::assertSame([], $this->events());
        $body = implode("\n", $this->memory->bodies());
        self::assertStringNotContainsString('/users/42', $body);
        self::assertStringNotContainsString('token', $body);
    }

    public function testThrownExceptionIs500WithOneLinkedEvent(): void
    {
        $this->get('/boom')->assertStatus(500);

        $tx = $this->onlyTransaction();
        self::assertSame('GET /boom', $tx['name']);
        self::assertSame('internal_error', $tx['status']);
        self::assertSame('500', $tx['tags']['http.response.status_code']);

        $events = $this->events();
        self::assertCount(1, $events);
        $event = $events[0];
        self::assertSame(FixtureException::class, $event['exception']['values'][0]['type']);
        self::assertSame(['type' => 'middleware', 'handled' => false, 'data' => ['framework' => 'laravel', 'source' => 'http']], $event['exception']['values'][0]['mechanism']);
        self::assertSame('laravel', $event['tags']['framework']);
        self::assertSame($tx['traceId'], $event['contexts']['trace']['traceId']);
        self::assertSame($tx['spanId'], $event['contexts']['trace']['spanId']);
    }

    public function testAbort4xxIsOkTransactionWithoutEvent(): void
    {
        $this->get('/abort/403')->assertStatus(403);

        $tx = $this->onlyTransaction();
        self::assertSame('GET /abort/{code}', $tx['name']);
        self::assertSame('ok', $tx['status']);
        self::assertSame('403', $tx['tags']['http.response.status_code']);
        self::assertSame([], $this->events(), 'HttpException is in Laravel\'s internal dontReport');
    }

    public function testAbort503IsUnavailable(): void
    {
        $this->get('/abort/503')->assertStatus(503);

        self::assertSame('unavailable', $this->onlyTransaction()['status']);
        self::assertSame([], $this->events());
    }

    public function testNotFoundWithoutRouteIsUnmatched(): void
    {
        $this->get('/no/such/path/12345')->assertNotFound();

        $tx = $this->onlyTransaction();
        self::assertSame('GET <unmatched>', $tx['name']);
        self::assertArrayNotHasKey('http.route', $tx['tags']);
        self::assertSame('404', $tx['tags']['http.response.status_code']);
        self::assertStringNotContainsString('12345', implode("\n", $this->memory->bodies()));
        self::assertSame([], $this->events());
    }

    public function testMethodNotAllowedHasNoRoute(): void
    {
        $this->delete('/ok')->assertStatus(405);

        $tx = $this->onlyTransaction();
        self::assertSame('DELETE <no route>', $tx['name']);
        self::assertSame('405', $tx['tags']['http.response.status_code']);
    }

    public function testFiveHundredWithoutExceptionFailsWithoutEvent(): void
    {
        $this->get('/status500')->assertStatus(500)->assertSee('plain 500');

        self::assertSame('internal_error', $this->onlyTransaction()['status']);
        self::assertSame([], $this->events(), 'no stack is invented for a 500 without exception');
    }

    public function testSubRequestInsideARequestIsNotASecondTransaction(): void
    {
        $this->get('/outer')->assertOk()->assertSee('outer+user inner');

        $tx = $this->onlyTransaction();
        self::assertSame('GET /outer', $tx['name'], 'the inner route does not rename the outer request');
    }
}

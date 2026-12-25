<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature\Octane;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Tests\Support\FixtureException;
use BugCapsule\Laravel\Tests\Support\Octane\Marks;
use BugCapsule\Laravel\Tests\Support\Octane\OctaneTestCase;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;

/**
 * Requests through the real Octane worker (Worker::handle() +
 * operationReleased()): one transaction and one isolated scope per request,
 * exceptions captured once with source "http", and the flush after the
 * server let go of the request (OperationReleased), never inside the
 * response path.
 */
final class OctaneRequestTest extends OctaneTestCase
{
    public function testSuccessIsSentAfterTheResponseAndAfterRequestTerminated(): void
    {
        $marks = new Marks($this->memory);
        $w = $this->worker([], $marks);
        $marks->listen($w->app);

        $r = $w->request('GET', '/ok');

        self::assertSame(200, $r['status'] ?? null);
        self::assertSame('ok-body', $r['body'] ?? null);
        $txs = $this->transactions();
        self::assertCount(1, $txs, 'sent before the next request arrives');
        self::assertSame('GET /ok', $txs[0]['name']);
        self::assertSame('200', $txs[0]['tags']['http.response.status_code']);
        // The package's OperationReleased listener sends; the timeline's own
        // listener (registered later) marks the event right after it.
        self::assertSame(['RequestReceived', 'RequestHandled', 'RequestTerminated', 'send', 'OperationReleased'], $marks->names());
        self::assertGreaterThan($r['at'] ?? INF, $marks->marks[3][1], 'after the response was handed to the server');
    }

    /**
     * FrankenPHP's worker SAPI is "frankenphp", not "cli": the automatic
     * terminate rule never flushes there (same as setFlushOnTerminate(false)).
     * Under Octane the package sends per request whatever the SAPI.
     */
    public function testSendsPerRequestWhenTheTerminateRuleIsOffLikeUnderFrankenPhp(): void
    {
        $w = $this->worker();
        self::integration($w)->setFlushOnTerminate(false);

        $w->request('GET', '/boom');
        $w->request('GET', '/ok');

        self::assertCount(1, $this->events());
        self::assertCount(2, $this->transactions());
        self::assertSame(0, self::queuedItems($w));
    }

    public function testExceptionGives500AndExactlyOneEventWithSourceHttp(): void
    {
        $w = $this->worker();

        $r = $w->request('GET', '/boom');

        self::assertSame(500, $r['status'] ?? null);
        $events = $this->events();
        self::assertCount(1, $events);
        $value = $events[0]['exception']['values'][0];
        self::assertSame(FixtureException::class, $value['type']);
        self::assertSame(['type' => 'middleware', 'handled' => false, 'data' => ['framework' => 'laravel', 'source' => 'http']], $value['mechanism']);
        self::assertSame('internal_error', $this->transactions()[0]['status']);
        self::assertSame([], $w->client->errors, 'the kernel rendered it; Octane saw no worker error');
    }

    public function testManualCaptureThenHandlerReportIsOneEvent(): void
    {
        $w = $this->worker();

        $r = $w->request('GET', '/manual-then-throw');
        $w->request('GET', '/manual-then-throw');

        self::assertSame(500, $r['status'] ?? null);
        self::assertCount(2, $this->events(), 'once per request; the second request is a new occurrence');
    }

    /**
     * An exception outside the middleware (here a RequestReceived listener of
     * the app) is answered 500 by Octane's client->error() and reported by
     * Octane's ReportException listener (WorkerErrorOccurred): one event,
     * source "http", with the request's scope state reset afterwards.
     */
    public function testWorkerErrorOutsideTheMiddlewareIsReportedOnceAsHttp(): void
    {
        $w = $this->worker(configure: static function (Application $app): void {
            $app->booted(static function (Application $app): void {
                $app->make(Dispatcher::class)->listen('Laravel\\Octane\\Events\\RequestReceived', static function (object $event): void {
                    if ($event->request->is('octane/explode')) {
                        BugCapsule::configureScope(static fn ($s) => $s->setTag('leaky', 'yes'));
                        throw new FixtureException('listener failed');
                    }
                });
            });
        });

        $r = $w->request('GET', '/octane/explode');
        $ok = $w->request('GET', '/boom');

        self::assertSame(500, $r['status'] ?? null);
        self::assertSame([FixtureException::class], array_column($w->client->errors, 'class'));
        $events = $this->events();
        self::assertCount(2, $events);
        self::assertSame('http', $events[0]['exception']['values'][0]['mechanism']['data']['source']);
        self::assertSame('500', $ok === null ? null : (string) $ok['status']);
        self::assertArrayNotHasKey('leaky', $events[1]['tags'], 'nothing of the failed request leaks into the next one');
    }

    /** Same, when the process is a CLI process that did not set APP_RUNNING_IN_CONSOLE=false. */
    public function testWorkerErrorSourceIsHttpEvenWhenLaravelThinksItRunsInConsole(): void
    {
        unset($_ENV['APP_RUNNING_IN_CONSOLE']);
        $w = $this->worker(configure: static function (Application $app): void {
            $app->booted(static function (Application $app): void {
                $app->make(Dispatcher::class)->listen('Laravel\\Octane\\Events\\RequestReceived', static function (): void {
                    throw new FixtureException('listener failed');
                });
            });
        });
        self::assertTrue($w->app->runningInConsole());

        $w->request('GET', '/ok');

        self::assertCount(1, $this->events());
        self::assertSame('http', $this->events()[0]['exception']['values'][0]['mechanism']['data']['source']);
    }

    /** The HTTP client went away while the response was written (respond() throws). */
    public function testClientDisconnectDuringRespondIsOneEventAndTheWorkerGoesOn(): void
    {
        $w = $this->worker();
        $w->client->failRespond = new FixtureException('broken pipe');

        $w->request('GET', '/ok');
        $next = $w->request('GET', '/users/7');

        self::assertSame(200, $next['status'] ?? null);
        self::assertCount(1, $this->events());
        self::assertSame('http', $this->events()[0]['exception']['values'][0]['mechanism']['data']['source']);
        self::assertSame(['GET /ok', 'GET /users/{id}'], array_column($this->transactions(), 'name'));
    }

    public function testStreamedResponseIsSentByTheServerClient(): void
    {
        $w = $this->worker();

        $r = $w->request('GET', '/octane/stream');

        self::assertSame('chunk-1;chunk-2', $r['body'] ?? null);
        self::assertSame(1, $w->client->streamExecutions);
        self::assertSame([], $this->events());
    }

    /**
     * An exception thrown while the server client streams the body (after
     * the middleware finished): Octane answers 500 through client->error()
     * and reports it (WorkerErrorOccurred). One event, source "http". The
     * request transaction was already finished by the middleware when the
     * app returned the response: status "ok", status code 200, duration
     * without the streaming (documented limitation).
     */
    public function testExceptionWhileStreamingIsOneHttpEvent(): void
    {
        $w = $this->worker();

        $r = $w->request('GET', '/octane/stream-fail');
        $next = $w->request('GET', '/boom');

        self::assertSame(1, $w->client->streamExecutions);
        self::assertSame(500, $r['status'] ?? null, 'Octane\'s error response (the fake records it; a real server may already have sent headers)');
        self::assertSame([FixtureException::class], array_column($w->client->errors, 'class'));
        $events = $this->events();
        self::assertCount(2, $events, 'one for the stream failure, one for /boom');
        self::assertSame(['type' => 'middleware', 'handled' => false, 'data' => ['framework' => 'laravel', 'source' => 'http']], $events[0]['exception']['values'][0]['mechanism']);
        self::assertArrayNotHasKey('stream.tag', $events[0]['tags'], 'the request scope already ended with the middleware');
        self::assertArrayNotHasKey('stream.tag', $events[1]['tags']);
        self::assertSame(500, $next['status'] ?? null);
        $tx = $this->transactions()[0];
        self::assertSame('GET /octane/stream-fail', $tx['name']);
        self::assertSame('ok', $tx['status']);
        self::assertSame('200', $tx['tags']['http.response.status_code']);
    }

    public function testExceptionInATerminatingCallbackIsReportedOnceAndDoesNotLeak(): void
    {
        $w = $this->worker(configure: static function (Application $app): void {
            $app->booted(static function (Application $app): void {
                $app->make(Dispatcher::class)->listen('Laravel\\Octane\\Events\\RequestHandled', static function (object $event): void {
                    if ($event->request->is('users/*')) {
                        $event->sandbox->terminating(static function (): void {
                            BugCapsule::configureScope(static fn ($s) => $s->setTag('terminate.tag', 'set'));
                            throw new FixtureException('terminate failed');
                        });
                    }
                });
            });
        });

        $w->request('GET', '/users/1');
        $w->request('GET', '/boom');

        $events = $this->events();
        self::assertCount(2, $events);
        self::assertSame('http', $events[0]['exception']['values'][0]['mechanism']['data']['source']);
        self::assertArrayNotHasKey('terminate.tag', $events[1]['tags']);
    }

    /**
     * A request that died outside the package's finally (a destroyed Fiber
     * or coroutine, a fatal error caught by a supervisor) leaves the request
     * depth and transaction set. The next RequestReceived resets them; the
     * next request gets its own transaction.
     */
    public function testLeftoverRequestStateIsResetAtTheNextRequest(): void
    {
        $w = $this->worker();
        $integration = self::integration($w);
        $client = $integration->client();
        self::assertNotNull($client);
        // What an aborted request leaves behind.
        $integration->enterRequest();
        $integration->setRequestTransaction($client->startRequest(['method' => 'GET', 'headers' => []]), 'GET');

        $r = $w->request('GET', '/users/9');

        self::assertSame(200, $r['status'] ?? null);
        $names = array_column($this->transactions(), 'name');
        self::assertContains('GET /users/{id}', $names);
        self::assertNull($integration->requestTransaction());
        self::assertSame(1, $integration->diagnostics()['octane']['recovered']);

        $w->request('GET', '/boom');
        self::assertSame('http', $this->events()[0]['exception']['values'][0]['mechanism']['data']['source']);
    }

    /**
     * A job that died outside the package's finally inside an Octane worker
     * (a destroyed Fiber or coroutine) leaves the job depth set. The next
     * operation resets it: a task's error is reported as "task" (not
     * "queue") and a request still gets its transaction.
     */
    public function testLeftoverJobDepthIsResetAtTheNextOperation(): void
    {
        $w = $this->worker();
        $integration = self::integration($w);
        // What an aborted job leaves behind.
        $depth = new \ReflectionProperty($integration, 'jobDepth');
        $depth->setValue($integration, 1);

        $w->task(static function (): never {
            throw new FixtureException('task after an aborted job');
        });

        $events = $this->events();
        self::assertCount(1, $events, 'sent right after the task');
        self::assertSame('task', $events[0]['exception']['values'][0]['mechanism']['data']['source']);
        self::assertSame(1, $integration->diagnostics()['octane']['recovered']);
        self::assertFalse($integration->inJob());

        $r = $w->request('GET', '/users/9');
        self::assertSame(200, $r['status'] ?? null);
        self::assertContains('GET /users/{id}', array_column($this->transactions(), 'name'));
    }

    public function testSubRequestInsideAnOctaneRequestIsNotANewTransaction(): void
    {
        $w = $this->worker();

        $r = $w->request('GET', '/outer');

        self::assertSame('outer+user inner', $r['body'] ?? null);
        self::assertSame(['GET /outer'], array_column($this->transactions(), 'name'));
    }

    /** Status, headers and body are the same with the package, without it, and with it disabled. */
    public function testHostResponsesAreUnchanged(): void
    {
        $paths = ['/ok', '/boom', '/abort/404', '/abort/503', '/status500', '/octane/stream', '/octane/status/204', '/missing', '/ignored'];
        $runs = [];
        $captured = [];
        foreach (['package' => [[], true], 'none' => [[], false], 'disabled' => [['enabled' => false], true], 'octane-off' => [['octane' => ['enabled' => false]], true]] as $name => [$config, $with]) {
            $w = $this->worker($config, withPackage: $with);
            foreach ($paths as $path) {
                $r = $w->request('GET', $path);
                self::assertNotNull($r, $name . ' ' . $path);
                unset($r['at']);
                $runs[$name][$path] = $r;
            }
            $captured[$name] = \count($this->events());
            $this->tearDownWorkers();
        }
        self::assertSame($runs['none'], $runs['package']);
        self::assertSame($runs['none'], $runs['disabled']);
        self::assertSame($runs['none'], $runs['octane-off']);
        self::assertSame(['package' => 1, 'none' => 0, 'disabled' => 0, 'octane-off' => 1], $captured, '/boom only (404/503 aborts are not reported by Laravel, /ignored is dontReport)');
    }

    public function testTraceRequestsAndListenersAreRegisteredOnce(): void
    {
        $w = $this->worker();
        // Providers registered and booted again (a second register() call).
        $w->app->register(\BugCapsule\Laravel\BugCapsuleServiceProvider::class, true);

        $w->request('GET', '/boom');
        $w->request('GET', '/ok');

        self::assertCount(1, $this->events());
        self::assertCount(2, $this->transactions());
        self::assertSame(2, self::integration($w)->diagnostics()['octane']['operations']);
    }

    private function tearDownWorkers(): void
    {
        BugCapsule::close(0.0);
        $this->memory->reset();
    }
}

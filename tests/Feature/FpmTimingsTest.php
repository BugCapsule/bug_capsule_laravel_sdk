<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\FpmTimings;
use BugCapsule\Laravel\Http\TraceRequests;
use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\TestCase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;

final class FpmTimingsTest extends TestCase
{
    protected bool $bindMemoryTransport = false;

    private function request(): Request
    {
        $request = Request::create('/orders/PRIVATE?key=CANARY');
        $request->setRouteResolver(static fn () => new Route('GET', 'orders/{id}', static fn () => null));

        return $request;
    }

    public function testOnlyMatchedTemplateIdAndFixedFieldsLeaveTheRequest(): void
    {
        if (!extension_loaded('sockets') || DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('Requires Unix datagrams');
        }
        BugCapsule::close();
        $dir = realpath(sys_get_temp_dir()) . '/bcl-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        $path = $dir . '/t';
        $server = stream_socket_server('udg://' . $path, $errno, $error, STREAM_SERVER_BIND);
        self::assertIsResource($server);
        try {
            stream_set_timeout($server, 1);
            $timings = new FpmTimings($path, [17 => '/orders/{id}']);
            $this->app->instance(FpmTimings::class, $timings);
            $integration = new Integration($this->app);
            self::assertTrue($integration->deferFpm());
            (new TraceRequests($integration))->handle($this->request(), static fn () => new Response('ok', 201));
            self::assertTrue($timings->lastAccepted);
            self::assertTrue($integration->isDeferred());
            $bytes = stream_socket_recvfrom($server, 256);
            self::assertIsString($bytes);
            self::assertSame(22, strlen($bytes));
            self::assertSame(pack('CnCn', 1, 17, 0, 201), substr($bytes, 0, 6));
            self::assertStringNotContainsString('PRIVATE', $bytes);
            self::assertStringNotContainsString('CANARY', $bytes);
        } finally {
            fclose($server);
            unlink($path);
            rmdir($dir);
        }
    }

    public function testUnknownRouteAndUnavailableSocketFallBackToFullClient(): void
    {
        foreach ([[1 => '/other'], [1 => '/orders/{id}']] as $routes) {
            BugCapsule::close(0.0);
            $timings = new FpmTimings('/missing/socket', $routes);
            $this->app->instance(FpmTimings::class, $timings);
            $integration = new Integration($this->app);
            self::assertTrue($integration->deferFpm());
            (new TraceRequests($integration))->handle($this->request(), static fn () => new Response('ok'));
            self::assertFalse($integration->isDeferred());
            self::assertNotTrue($timings->lastAccepted);
            self::assertNull($integration->requestTransaction());
        }
    }

    public function testClosingEitherClientCancelsDeferredDelivery(): void
    {
        foreach ([true, false] as $facade) {
            BugCapsule::close(0.0);
            $timings = new FpmTimings('/missing/socket', [1 => '/orders/{id}']);
            $this->app->instance(FpmTimings::class, $timings);
            $integration = new Integration($this->app);
            self::assertTrue($integration->deferFpm());
            (new TraceRequests($integration))->handle($this->request(), static function () use ($facade, $integration) {
                $facade ? BugCapsule::close() : $integration->close();

                return new Response('ok');
            });
            self::assertNull($timings->lastAccepted);
            self::assertNull(BugCapsule::client());
        }
    }

    public function testCachedMissingKeyCannotBeReplacedByProcessEnvironment(): void
    {
        BugCapsule::close(0.0);
        $old = getenv('BUGCAPSULE_INGEST_KEY', true);
        try {
            putenv('BUGCAPSULE_INGEST_KEY=' . self::KEY);
            $this->app['config']->set('bugcapsule.ingest_key', null);
            $timings = new FpmTimings('/missing/socket', [1 => '/orders/{id}']);
            $this->app->instance(FpmTimings::class, $timings);
            $integration = new Integration($this->app);
            self::assertTrue($integration->deferFpm());
            (new TraceRequests($integration))->handle($this->request(), static fn () => new Response('ok'));
            self::assertNull($timings->lastAccepted);
            self::assertFalse($integration->client()?->isEnabled());
        } finally {
            putenv($old === false ? 'BUGCAPSULE_INGEST_KEY' : 'BUGCAPSULE_INGEST_KEY=' . $old);
        }
    }

    public function testRouteResolutionCannotResurrectOrDuplicateCollection(): void
    {
        foreach ([true, false] as $close) {
            BugCapsule::close(0.0);
            $timings = new FpmTimings('/missing/socket', [1 => '/orders/{id}']);
            $this->app->instance(FpmTimings::class, $timings);
            $integration = new Integration($this->app);
            self::assertTrue($integration->deferFpm());
            $request = $this->request();
            $request->setRouteResolver(static function () use ($close) {
                $close ? BugCapsule::close(0.0) : BugCapsule::client();

                return new Route('GET', 'orders/{id}', static fn () => null);
            });
            (new TraceRequests($integration))->handle($request, static fn () => new Response('ok'));
            self::assertNull($timings->lastAccepted);
            self::assertNull($integration->requestTransaction());
        }
    }

    public function testBrokenResolverCannotReplaceResponseOrApplicationException(): void
    {
        foreach ([true, false] as $throws) {
            BugCapsule::close(0.0);
            $this->app->instance(FpmTimings::class, new FpmTimings('/missing/socket', [1 => '/orders/{id}']));
            $integration = new Integration($this->app);
            self::assertTrue($integration->deferFpm());
            $request = $this->request();
            $request->setRouteResolver(static fn () => throw new \RuntimeException('bad resolver'));
            $result = new Response('created', 201);
            $error = new \RuntimeException('application');
            try {
                $actual = (new TraceRequests($integration))->handle($request, static fn () => $throws ? throw $error : $result);
                self::assertFalse($throws);
                self::assertSame($result, $actual);
            } catch (\RuntimeException $e) {
                self::assertTrue($throws);
                self::assertSame($error, $e);
            }
            self::assertNull($integration->requestTransaction());
        }
    }
}

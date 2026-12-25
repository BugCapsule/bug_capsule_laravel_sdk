<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use BugCapsule\BugCapsule;
use BugCapsule\Scope;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

/** Fixture routes shared by the in-process tests and the php -S harness. */
final class Routes
{
    public const CANARY = 'CANARY-7f3a9c-SECRET';

    public static function define(Router $router): void
    {
        $router->get('/ok', static fn () => response('ok-body', 200, ['X-Fixture' => 'yes', 'Content-Type' => 'text/plain']));

        $router->get('/users/{id}', static fn (string $id) => response('user ' . $id, 200, ['Content-Type' => 'text/plain']));

        $router->post('/api/orders/{id}', static fn (string $id) => response()->json(['order' => $id], 201));

        $router->get('/boom', static function (): never {
            throw new FixtureException('boom while charging card ' . self::CANARY);
        });

        $router->get('/abort/{code}', static function (string $code): never {
            abort((int) $code, 'aborted ' . self::CANARY);
        });

        $router->get('/status500', static fn () => response('plain 500', 500, ['Content-Type' => 'text/plain']));

        $router->get('/ignored', static function (): never {
            throw new IgnoredException('ignored by dontReport');
        });

        $router->get('/manual-then-throw', static function (): never {
            $e = new FixtureException('captured by hand, then thrown');
            BugCapsule::captureException($e);
            report($e);
            throw $e;
        });

        $router->get('/tag/{n}', static function (string $n) {
            BugCapsule::configureScope(static function (Scope $scope) use ($n): void {
                $scope->setTag('request.n', $n);
            });
            if ((int) $n % 3 === 0) {
                throw new FixtureException('failed request ' . $n);
            }

            return response('n=' . $n, 200, ['Content-Type' => 'text/plain']);
        });

        $router->match(['GET', 'POST'], '/canary', static function (Request $request): never {
            // Touch every input source so a leak would have a chance to happen.
            $request->query('token');
            $request->header('X-Api-Key');
            $request->cookie('session_secret');
            $request->input('password');
            throw new FixtureException('card ' . self::CANARY . ' declined');
        });

        $router->get('/outer', static function () {
            // A sub-request through the HTTP kernel inside a request.
            $inner = app()->handle(Request::create('/users/inner'));

            return response('outer+' . $inner->getContent(), 200, ['Content-Type' => 'text/plain']);
        });

        $router->get('/slow', static function () {
            usleep(300_000);

            return response('slow-done', 200, ['Content-Type' => 'text/plain']);
        });

        $router->get('/timeout', static function (): never {
            set_time_limit(1);
            $start = microtime(true);
            // Busy loop: max_execution_time counts CPU time on macOS/Linux.
            while (true) {
                if (microtime(true) - $start > 30) {
                    exit(9);
                }
            }
        });
    }
}

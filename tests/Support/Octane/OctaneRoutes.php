<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support\Octane;

use BugCapsule\BugCapsule;
use BugCapsule\Scope;
use BugCapsule\Laravel\Tests\Support\FixtureException;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

/** Extra routes for the Octane tests (synthetic data only). */
final class OctaneRoutes
{
    public static function define(Router $router): void
    {
        // Tags and user differ per request; odd requests add a breadcrumb.
        $router->get('/octane/scope/{n}', static function (string $n) {
            BugCapsule::configureScope(static function (Scope $scope) use ($n): void {
                $scope->setTag('request.n', $n);
                $scope->setUser('user-' . $n);
                if ((int) $n % 2 === 1) {
                    $scope->addBreadcrumb(['category' => 'fixture', 'message' => 'odd request']);
                }
            });
            if ((int) $n % 5 === 0) {
                throw new FixtureException('failed request');
            }

            return response('n=' . $n, 200, ['Content-Type' => 'text/plain', 'X-N' => $n]);
        });

        // Terminable work after the response: sets state outside TraceRequests.
        $router->get('/octane/after/{n}', static function (string $n) {
            app()->terminating(static function () use ($n): void {
                BugCapsule::configureScope(static function (Scope $scope) use ($n): void {
                    $scope->setTag('after.n', $n);
                    $scope->setUser('after-' . $n);
                });
            });

            return response('after=' . $n, 200, ['Content-Type' => 'text/plain']);
        });

        $router->get('/octane/stream', static fn () => response()->stream(static function (): void {
            echo 'chunk-1;';
            echo 'chunk-2';
        }, 200, ['Content-Type' => 'text/plain']));

        // Fails while the body is streamed (after the app returned 200).
        $router->get('/octane/stream-fail', static function () {
            BugCapsule::configureScope(static fn (Scope $s) => $s->setTag('stream.tag', 'set-in-controller'));

            return response()->stream(static function (): void {
                echo 'partial;';
                throw new FixtureException('stream failed');
            }, 200, ['Content-Type' => 'text/plain']);
        });

        $router->get('/octane/status/{code}', static fn (string $code) => response('status', (int) $code, ['Content-Type' => 'text/plain']));

        $router->post('/octane/canary', static function (Request $request): never {
            $request->input('password');
            $request->header('Authorization');
            throw new FixtureException('declined');
        });
    }
}

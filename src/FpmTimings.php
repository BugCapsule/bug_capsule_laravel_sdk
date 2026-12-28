<?php

declare(strict_types=1);

namespace BugCapsule\Laravel;

use BugCapsule\FpmTrace;
use Illuminate\Http\Request;

/** Opt in per dedicated FPM pool. Never pass request values as route IDs or socket paths. */
final class FpmTimings
{
    public ?bool $lastAccepted = null;

    /** @param array<int,string> $routes The local worker's static template manifest. */
    public function __construct(private readonly string $socket, private readonly array $routes)
    {
    }

    /** @internal False requests a full transaction instead. */
    public function submit(Request $request, int $status, int $start, int $clock, \Closure $pending): bool
    {
        try {
            $route = $request->route();
            if (!$route instanceof \Illuminate\Routing\Route) {
                return false;
            }
            $uri = $route->uri();
            $id = array_search('/' . ltrim($uri, '/'), $this->routes, true);
            if (!\is_int($id) || $id < 1 || $id > 65535) {
                return false;
            }
            $method = strtoupper($request->getMethod());
            // Request and route callbacks may have closed the SDK or started a full trace.
            if (!$pending()) {
                return false;
            }
            $this->lastAccepted = FpmTrace::send(
                $this->socket, $id, $method, $status,
                $start, intdiv(hrtime(true) - $clock, 1000),
            );

            return $this->lastAccepted;
        } catch (\Throwable) {
            return false;
        }
    }
}

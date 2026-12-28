<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Http;

use BugCapsule\Laravel\Integration;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global HTTP middleware (prepended, so it is the outermost one): one
 * "http.server" transaction and one isolated scope per request.
 *
 * Recorded: method, route template (never the raw path), status code,
 * duration and framework=laravel. Not read: body, query, cookies, headers
 * (except traceparent on trusted_trace_routes), client IP.
 *
 * The response is returned unchanged. The request scope ends in finally,
 * also when a later middleware throws.
 */
final class TraceRequests
{
    public function __construct(private readonly Integration $integration)
    {
    }

    public function handle(Request $request, \Closure $next): mixed
    {
        if ($this->integration->isDeferred()) {
            $outer = $this->integration->enterRequest();
            $status = null;
            try {
                if (!$outer) {
                    return $next($request);
                }
                $this->integration->startDeferred($request);
                $response = $next($request);
                $status = $response instanceof Response ? $response->getStatusCode() : null;

                return $response;
            } catch (\Throwable $e) {
                $status = 500;
                $this->integration->client();

                throw $e;
            } finally {
                $this->integration->leaveRequest();
                if ($outer) {
                    $this->integration->endDeferred($status);
                }
            }
        }
        $client = $this->integration->client();
        if ($client === null || !$this->integration->enterRequest()) {
            // Off, or a sub-request inside a request: not a new request.
            if ($client !== null) {
                try {
                    return $next($request);
                } finally {
                    $this->integration->leaveRequest();
                }
            }

            return $next($request);
        }

        $tx = null;
        $status = null;
        $method = strtoupper($request->getMethod());
        if (preg_match('/^[A-Z][A-Z0-9_-]{0,31}$/D', $method) !== 1) {
            $method = 'OTHER'; // same rule as the core SDK
        }
        try {
            try {
                $tx = $client->startRequest([
                    'method' => $method,
                    'route' => null, // known only after routing; set below
                    'headers' => ['traceparent' => $request->headers->all('traceparent')],
                    'trusted' => $this->integration->trustsInboundTrace($request),
                    'tags' => ['framework' => Integration::FRAMEWORK_TAG],
                ]);
                $this->integration->setRequestTransaction($tx, $method);
            } catch (\Throwable) {
                $tx = null; // never break the request
            }

            $response = $next($request);
            if ($response instanceof Response) {
                $status = $response->getStatusCode();
            }

            return $response;
        } catch (\Throwable $e) {
            $status = 500;

            throw $e;
        } finally {
            $this->integration->leaveRequest();
            if ($tx !== null) {
                try {
                    // RouteMatched normally named it already; this covers a
                    // route set on the request without the event.
                    $this->integration->nameUnmatchedRequest($request);
                    $this->integration->setRequestTransaction(null);
                    $client->finishRequest($status);
                } catch (\Throwable) {
                    // never change the response
                }
            }
        }
    }
}

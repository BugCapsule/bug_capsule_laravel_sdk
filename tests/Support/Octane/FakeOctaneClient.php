<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support\Octane;

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Laravel\Octane\Contracts\Client;
use Laravel\Octane\OctaneResponse;
use Laravel\Octane\RequestContext;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Stand-in for Octane's RoadRunner/Swoole/FrankenPHP clients: it records what
 * the server would send to the HTTP client instead of writing to a socket.
 * error() answers 500 like the real clients do.
 */
final class FakeOctaneClient implements Client
{
    /** @var list<array{status: int, headers: array<string, list<string|null>>, body: string, at: float}> */
    public array $responses = [];
    /** @var list<array{class: string, at: float}> */
    public array $errors = [];
    public int $streamExecutions = 0;
    /** Throw from respond() (the HTTP client went away while the response was written). */
    public ?Throwable $failRespond = null;

    public function marshalRequest(RequestContext $context): array
    {
        $request = $context->data['request'] ?? null;
        if (!$request instanceof Request) {
            throw new \LogicException('context without request');
        }

        return [$request, $context];
    }

    public function respond(RequestContext $context, OctaneResponse $response): void
    {
        if ($this->failRespond !== null) {
            $e = $this->failRespond;
            $this->failRespond = null;
            throw $e;
        }
        $r = $response->response;
        $streamed = '';
        if ($r instanceof StreamedResponse) {
            // Like Octane's clients, the stream callback runs here, after the
            // application returned the response (inside Worker::handle()).
            $this->streamExecutions++;
            $level = ob_get_level();
            ob_start();
            try {
                $r->sendContent();
                $streamed = (string) ob_get_contents();
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }
        }
        $body = $response->outputBuffer . (string) $r->getContent() . $streamed;
        $headers = $r->headers->all();
        unset($headers['date']);
        $this->responses[] = ['status' => $r->getStatusCode(), 'headers' => $headers, 'body' => $body, 'at' => hrtime(true) / 1e9];
    }

    public function error(Throwable $e, Application $app, Request $request, RequestContext $context): void
    {
        $this->errors[] = ['class' => $e::class, 'at' => hrtime(true) / 1e9];
        $this->responses[] = ['status' => 500, 'headers' => [], 'body' => 'Internal Server Error', 'at' => hrtime(true) / 1e9];
    }
}

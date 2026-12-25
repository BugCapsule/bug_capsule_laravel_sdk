<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support\Octane;

use BugCapsule\Transport\Envelope;
use BugCapsule\Transport\TransportInterface;
use BugCapsule\Transport\TransportResult;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;

/**
 * A timeline of the worker: Octane events, package sends (wraps a
 * transport) and the fake server's responses, in hrtime order.
 */
final class Marks implements TransportInterface
{
    /** @var list<array{0: string, 1: float}> */
    public array $marks = [];

    public function __construct(private readonly TransportInterface $inner)
    {
    }

    public function send(Envelope $envelope, float $timeout): TransportResult
    {
        $this->mark('send');

        return $this->inner->send($envelope, $timeout);
    }

    public function close(float $timeout): void
    {
        $this->inner->close($timeout);
    }

    public function mark(string $what): void
    {
        $this->marks[] = [$what, hrtime(true) / 1e9];
    }

    /** Listens to every Octane lifecycle event (registered after the package's listeners). */
    public function listen(Application $app): void
    {
        foreach (['RequestReceived', 'RequestHandled', 'RequestTerminated', 'TaskReceived', 'TaskTerminated', 'TickReceived', 'TickTerminated', 'OperationReleased', 'WorkerErrorOccurred', 'WorkerStopping'] as $event) {
            $app->make(Dispatcher::class)->listen('Laravel\\Octane\\Events\\' . $event, function () use ($event): void {
                $this->mark($event);
            });
        }
    }

    /** @return list<string> names in order */
    public function names(): array
    {
        return array_map(static fn (array $m): string => $m[0], $this->marks);
    }
}

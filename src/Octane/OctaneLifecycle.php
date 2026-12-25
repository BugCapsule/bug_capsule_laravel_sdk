<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Octane;

use BugCapsule\Laravel\Integration;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Laravel Octane worker lifecycle (RoadRunner, FrankenPHP, Swoole) mapped
 * onto Integration. laravel/octane is optional: event names are strings, so
 * nothing here loads an Octane class, and the provider registers these
 * listeners only when Octane can be loaded.
 *
 * Worker start: the worker's scope is copied before any operation runs
 * (Integration::captureWorkerScope(), at provider boot inside Octane's
 * Worker::boot() and again at WorkerStarting).
 *
 * Per operation (request, Swoole task, Swoole tick):
 *  - *Received: Integration::beginOperation(): leftovers of an aborted
 *    request are reset; the operation runs on the worker's clean scope.
 *  - OperationReleased (the server no longer holds the request, task or
 *    tick; the response was sent): Integration::endOperation(): the
 *    worker's scope is restored and queued events are sent, at most
 *    close_timeout, at most once per retained-retry interval while the
 *    receiver fails. Octane before 2.24 has no OperationReleased and is
 *    not handled (see available()).
 *  - WorkerStopping: Integration::stopWorker(): one final send within one
 *    close_timeout, then the package's client is closed (the core's
 *    shutdown hook has nothing left to send).
 *
 * Listeners never throw into Octane.
 */
final class OctaneLifecycle
{
    /** Bound by Octane's Worker::boot() before the providers run. */
    public const CLIENT = 'Laravel\\Octane\\Contracts\\Client';

    private const NS = 'Laravel\\Octane\\Events\\';
    private const RELEASED = self::NS . 'OperationReleased';

    /**
     * True when a supported laravel/octane (2.24 or later: it has
     * OperationReleased, dispatched by the RoadRunner, FrankenPHP and Swoole
     * loops after each operation) can be loaded; never throws or warns. An
     * older Octane is not handled (composer.json conflicts with it): the
     * generic behaviour applies.
     */
    public static function available(): bool
    {
        return self::loadable(self::NS . 'RequestReceived') && self::loadable(self::RELEASED);
    }

    private static function loadable(string $class): bool
    {
        if (class_exists($class, false)) {
            return true;
        }
        // An autoloader may include() a file that no longer exists.
        set_error_handler(static fn (): bool => true);
        try {
            return class_exists($class);
        } catch (\Throwable) {
            return false;
        } finally {
            restore_error_handler();
        }
    }

    public static function listen(Dispatcher $events, Integration $integration): void
    {
        $events->listen(self::NS . 'WorkerStarting', self::guard(static fn () => $integration->octaneWorkerStarted()));
        foreach (['RequestReceived' => Integration::OPERATION_REQUEST, 'TaskReceived' => Integration::OPERATION_TASK, 'TickReceived' => Integration::OPERATION_TICK] as $event => $kind) {
            $events->listen(self::NS . $event, self::guard(static fn () => $integration->beginOperation($kind)));
        }
        $events->listen(self::RELEASED, self::guard(static fn () => $integration->endOperation()));
        $events->listen(self::NS . 'WorkerStopping', self::guard(static fn () => $integration->stopWorker()));
    }

    /**
     * Registered once the application has booted, so it runs after the
     * WorkerStarting listeners registered while providers booted: the worker
     * scope is copied when the worker is fully started and before Octane
     * dispatches the first request, task or tick (Worker::boot() creates the
     * application, then dispatches WorkerStarting).
     */
    public static function listenAfterBoot(Dispatcher $events, Integration $integration): void
    {
        $events->listen(self::NS . 'WorkerStarting', self::guard(static fn () => $integration->captureWorkerScope()));
    }

    private static function guard(callable $call): \Closure
    {
        return static function () use ($call): void {
            try {
                $call();
            } catch (\Throwable) {
                // never break the Octane worker
            }
        };
    }

}

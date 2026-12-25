<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support\Octane;

use BugCapsule\BugCapsule;
use BugCapsule\Scope;
use Illuminate\Support\ServiceProvider;

/** Configures worker-wide scope at boot and in a WorkerStarting listener. */
final class WorkerWideScopeProvider extends ServiceProvider
{
    public function boot(): void
    {
        BugCapsule::configureScope(static fn (Scope $s) => $s->setTag('worker.boot', 'yes'));
        $this->app['events']->listen('Laravel\\Octane\\Events\\WorkerStarting', static function (): void {
            BugCapsule::configureScope(static fn (Scope $s) => $s->setTag('worker.started', 'yes'));
        });
    }
}

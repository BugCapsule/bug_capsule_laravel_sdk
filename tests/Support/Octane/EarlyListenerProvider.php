<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support\Octane;

use BugCapsule\BugCapsule;
use BugCapsule\Scope;
use Illuminate\Support\ServiceProvider;

/**
 * App code that touches the BugCapsule scope from Octane listeners.
 * EarlyListenerProvider registers its RequestReceived listener in
 * register(), so it runs before the package's listener (registered while
 * providers boot).
 */
final class EarlyListenerProvider extends ServiceProvider
{
    /** Set the scope on the next RequestReceived only while true. */
    public static bool $on = false;
    public static int $calls = 0;

    public function register(): void
    {
        $this->app['events']->listen('Laravel\\Octane\\Events\\RequestReceived', static function (): void {
            self::$calls++;
            if (!self::$on) {
                return;
            }
            $n = (string) self::$calls;
            BugCapsule::configureScope(static function (Scope $s) use ($n): void {
                $s->setTag('early.n', $n);
                $s->setUser('early-user-' . $n);
                $s->addBreadcrumb(['category' => 'fixture', 'message' => 'early-crumb-' . $n]);
            });
        });
    }

    public static function reset(): void
    {
        self::$on = false;
        self::$calls = 0;
    }
}

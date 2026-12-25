<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\ServiceProvider;
use NunoMaduro\Collision\Adapters\Laravel\ExceptionHandler as CollisionExceptionHandler;

/**
 * What nunomaduro/collision's CollisionServiceProvider::register() does in
 * console processes (artisan, queue:work; it skips unit tests, so tests
 * do it here): resolve the app's handler, then rebind the contract to
 * Collision's wrapper, which forwards report() and reportable() to it.
 */
final class CollisionLikeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $appHandler = $this->app->make(ExceptionHandler::class);
        $this->app->singleton(ExceptionHandler::class, static fn ($app): CollisionExceptionHandler => new CollisionExceptionHandler($app, $appHandler));
    }
}

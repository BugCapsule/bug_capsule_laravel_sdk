<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\CollisionLikeServiceProvider;
use BugCapsule\Laravel\Tests\Support\CountsPackageCallbacks;
use BugCapsule\Laravel\Tests\Support\FixtureException;
use BugCapsule\Laravel\Tests\Support\TestCase;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Artisan;
use NunoMaduro\Collision\Adapters\Laravel\ExceptionHandler as CollisionExceptionHandler;

/**
 * QA-B r4 L1: in console processes Collision wraps the exception handler;
 * the package's reportable() callback is still registered once, so each
 * reported exception is captured once (no dropped.duplicate).
 */
final class ConsoleHandlerWrapperTest extends TestCase
{
    use CountsPackageCallbacks;

    protected function getPackageProviders($app): array
    {
        // Package discovery order of a Laravel app: collision before bugcapsule.
        return [CollisionLikeServiceProvider::class, ...parent::getPackageProviders($app)];
    }

    protected function resolveApplicationConsoleKernel($app): void
    {
        $app->singleton(\Illuminate\Contracts\Console\Kernel::class, \Illuminate\Foundation\Console\Kernel::class);
    }

    public function testOneCallbackAndNoDuplicatesBehindCollision(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        self::assertInstanceOf(CollisionExceptionHandler::class, $handler);
        self::assertSame(1, $this->packageCallbacks($handler), 'one reportable() callback on the app handler');

        for ($i = 0; $i < 5; $i++) {
            report(new FixtureException('console ' . $i));
        }
        Artisan::command('wrapper:fail', static function (): never {
            throw new FixtureException('command failed');
        });
        // As `php artisan wrapper:fail`: the console kernel reports through the wrapper.
        $kernel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
        self::assertSame(1, $kernel->handle(new \Symfony\Component\Console\Input\ArrayInput(['command' => 'wrapper:fail']), new \Symfony\Component\Console\Output\BufferedOutput()));

        $integration = $this->app->make(Integration::class);
        $integration->flush(0.2);
        self::assertCount(6, $this->events());
        self::assertSame(0, $integration->client()?->diagnostics()['counters']['dropped']['duplicate'] ?? 0, 'each exception captured once');
    }
}

<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Laravel\Horizon\HorizonServiceProvider;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Laravel Horizon (laravel/horizon, a dev dependency of this package) next
 * to the package, in a Testbench application:
 *
 * - `horizon:work` (Horizon's worker command, a subclass of Laravel's
 *   `queue:work`) on the database driver, so the worker side runs without a
 *   Redis server;
 * - a "redis" connection whose queue is Horizon's RedisQueue (Horizon's
 *   connector) on an in-process FakeRedis, for the producer side (Horizon's
 *   push(), later() and JobPayload::prepare()).
 *
 * Laravel 13 dispatches CommandStarting only outside unit tests
 * (Kernel::rerouteSymfonyCommandEvents()), so in-process tests announce
 * the command as Artisan does (startCommand()). The process tests run the
 * real event path.
 */
abstract class HorizonTestCase extends QueueTracingTestCase
{
    protected FakeRedis $redis;

    protected function setUp(): void
    {
        $this->redis = new FakeRedis();
        parent::setUp();
        $this->app->instance('redis', $this->redis);
    }

    protected function getPackageProviders($app): array
    {
        return [...parent::getPackageProviders($app), HorizonServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.connections.redis', ['driver' => 'redis', 'connection' => 'default', 'queue' => 'default', 'retry_after' => 90, 'block_for' => null, 'after_commit' => false]);
    }

    /** What Artisan's console kernel dispatches before a command runs. */
    protected function startCommand(string $name): void
    {
        Event::dispatch(new CommandStarting($name, new ArrayInput([]), new NullOutput()));
    }

    /** `php artisan horizon:work database --stop-when-empty`, announced like a real run. */
    protected function horizonWork(bool $announce = true): int
    {
        if ($announce) {
            $this->startCommand('horizon:work');
        }

        return $this->artisan('horizon:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--timeout' => 0, '--name' => 'default', '--supervisor' => 'fixture-supervisor'])->run();
    }

    /** @return list<array<string, mixed>> */
    protected function redisPayloads(): array
    {
        return array_map(static fn (string $raw): array => json_decode($raw, true, 512, JSON_THROW_ON_ERROR), $this->redis->payloads());
    }
}

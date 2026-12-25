<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use BugCapsule\Transport\TransportInterface;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * A real `queue:work` on the database driver (SQLite in memory, the
 * testbench skeleton's jobs/failed_jobs migrations).
 */
abstract class QueueTestCase extends TestCase
{
    /** One job, $tries = 2, always throws: released once, then failed. */
    public const RETRY_EXPECTED = ['failed' => 1, 'left' => 0, 'attempts' => [1, 2]];

    protected bool $withProvider = true;
    protected ?CountingTransport $counting = null;

    protected function getPackageProviders($app): array
    {
        return $this->withProvider ? parent::getPackageProviders($app) : [];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        if ($this->counting !== null) {
            $app->instance(TransportInterface::class, $this->counting);
        }
        $config = $app['config'];
        $config->set('queue.default', 'database');
        $config->set('queue.connections.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90, 'after_commit' => false]);
        $config->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom($this->app->basePath('migrations'));
    }

    protected function work(): int
    {
        return $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--timeout' => 0])->run();
    }

    /** @return array{failed: int, left: int, attempts: list<int>} */
    protected function retryScenario(): array
    {
        $attempts = [];
        Event::listen(JobProcessing::class, static function (JobProcessing $e) use (&$attempts): void {
            $attempts[] = $e->job->attempts();
        });
        TagJob::dispatch('retry', true, 2);
        self::assertSame(0, $this->work());

        return ['failed' => DB::table('failed_jobs')->count(), 'left' => DB::table('jobs')->count(), 'attempts' => $attempts];
    }
}

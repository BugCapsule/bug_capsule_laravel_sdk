<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Queue\IsolatingWorker;
use BugCapsule\Laravel\Tests\Support\FixtureException;
use BugCapsule\Laravel\Tests\Support\QueueTestCase;
use BugCapsule\Laravel\Tests\Support\Routes;
use BugCapsule\Laravel\Tests\Support\TagJob;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * Base queue-worker support: a real `queue:work` on the database
 * driver (SQLite in memory). One isolated scope per job, a bounded flush
 * after each job, Laravel's retry/failed-job behaviour unchanged. Attempt
 * transactions, retry metadata and producer→consumer traces are covered by QueueTracingTest.
 */
final class QueueWorkerTest extends QueueTestCase
{

    public function testJobsGetTheirOwnScopeAndEventsAreSentPerJob(): void
    {
        self::assertInstanceOf(IsolatingWorker::class, $this->app->make('queue.worker'));
        $sentAtStart = [];
        Event::listen(JobProcessing::class, function () use (&$sentAtStart): void {
            $sentAtStart[] = \count($this->memory->events());
        });
        TagJob::dispatch('first', true);
        TagJob::dispatch('', true);
        TagJob::dispatch('third', false);

        self::assertSame(0, $this->work());

        self::assertSame([0, 1, 2], $sentAtStart, 'each failed job\'s event was sent before the next job started (not at worker exit)');
        $events = $this->events();
        self::assertCount(2, $events);
        self::assertSame('first', $events[0]['tags']['job.tag']);
        self::assertArrayNotHasKey('job.tag', $events[1]['tags'], 'no tag leaks from the previous job');
        foreach ($events as $e) {
            self::assertSame(FixtureException::class, $e['exception']['values'][0]['type']);
            self::assertSame(['type' => 'job', 'handled' => false, 'data' => ['framework' => 'laravel', 'source' => 'queue']], $e['exception']['values'][0]['mechanism']);
            self::assertSame('laravel', $e['tags']['framework']);
        }
        self::assertStringNotContainsString(Routes::CANARY, implode("\n", $this->memory->bodies()));

        // The worker's base scope is untouched afterwards.
        report(new \RuntimeException('after the worker'));
        $this->app->make(Integration::class)->flush(0.2);
        self::assertArrayNotHasKey('job.tag', $this->events()[2]['tags']);
        self::assertSame(2, DB::table('failed_jobs')->count());
    }

    public function testRetrySemanticsAreTheBaselines(): void
    {
        // Same scenario and expectation as QueueBaselineTest (no package).
        self::assertSame(self::RETRY_EXPECTED, $this->retryScenario());
        self::assertCount(2, $this->events(), 'one event per attempt');
        self::assertSame(0, $this->app->make(Integration::class)->client()?->diagnostics()['counters']['dropped']['duplicate'] ?? 0, 'the worker\'s own report() of the same exception is not a second event');
    }

    public function testSyncJobInsideARequestIsPartOfTheRequest(): void
    {
        $this->app['router']->get('/dispatch-sync', static function () {
            Queue::connection('sync')->push(new TagJob('in-request', true));

            return 'not reached';
        });

        $this->get('/dispatch-sync')->assertStatus(500);

        $events = $this->events();
        self::assertCount(1, $events);
        $tx = $this->onlyTransaction();
        self::assertSame('GET /dispatch-sync', $tx['name']);
        self::assertSame($tx['traceId'], $events[0]['contexts']['trace']['traceId']);
        self::assertSame('in-request', $events[0]['tags']['job.tag'], 'not isolated: the request scope');
    }

}

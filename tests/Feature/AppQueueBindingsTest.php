<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Queue\IsolatingWorker;
use BugCapsule\Laravel\Tests\Support\AppOwnWorker;
use BugCapsule\Laravel\Tests\Support\QueueTestCase;
use BugCapsule\Laravel\Tests\Support\TagJob;
use Illuminate\Queue\CallQueuedHandler;

final class AppOwnCallQueuedHandler extends CallQueuedHandler
{
}

/**
 * QA-A F5 (adapted): the application's own queue bindings are kept. The
 * package changes neither CallQueuedHandler nor a custom queue.worker.
 */
final class AppQueueBindingsTest extends QueueTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app->bind(CallQueuedHandler::class, AppOwnCallQueuedHandler::class);
        if ($this->name() === 'testAnAppOwnWorkerIsLeftAlone') {
            // e.g. an app (or another package) replacing Laravel's worker
            AppOwnWorker::bindIn($app);
        }
    }

    public function testAnAppCallQueuedHandlerBindingIsKept(): void
    {
        self::assertInstanceOf(AppOwnCallQueuedHandler::class, $this->app->make(CallQueuedHandler::class));
        self::assertInstanceOf(IsolatingWorker::class, $this->app->make('queue.worker'));
        $d = $this->app->make(\BugCapsule\Laravel\Integration::class)->diagnostics();
        self::assertTrue($d['queue']);
        self::assertSame([], $d['notes']);
        TagJob::dispatch('own-handler', true, 1);
        self::assertSame(0, $this->work());
        self::assertCount(1, $this->events());
    }

    public function testAnAppOwnWorkerIsLeftAlone(): void
    {
        $worker = $this->app->make('queue.worker');
        self::assertInstanceOf(AppOwnWorker::class, $worker);
        self::assertNotInstanceOf(IsolatingWorker::class, $worker);
        TagJob::dispatch('own-worker', true, 1);
        self::assertSame(0, $this->work());
        $events = $this->events();
        self::assertCount(1, $events, 'still reported through the exception handler (sent on WorkerStopping)');
        self::assertSame('middleware', $events[0]['exception']['values'][0]['mechanism']['type'] ?? null, 'not run in a package job scope');

        // QA-A r2 R2-2: diagnostics say so.
        $d = $this->app->make(\BugCapsule\Laravel\Integration::class)->diagnostics();
        self::assertTrue($d['active']);
        self::assertFalse($d['queue'], 'no per-job isolation with a worker the package did not install');
        self::assertFalse($d['queueTracing'], 'no attempt transactions either');
        self::assertSame(0, $d['queueCounters']['attempts']);
        foreach ($this->memory->envelopes() as $envelope) {
            foreach ($envelope['items'] as $item) {
                self::assertNotSame('queue.process', $item['payload']['op'] ?? null);
            }
        }
        self::assertStringContainsString('queue.worker is the application\'s own class (' . AppOwnWorker::class . ')', implode(' ', $d['notes']));
    }
}

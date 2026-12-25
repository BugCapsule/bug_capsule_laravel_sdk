<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature\Octane;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Tests\Support\FixtureException;
use BugCapsule\Laravel\Tests\Support\Octane\OctaneTestCase;
use BugCapsule\Scope;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Laravel\Octane\Exceptions\TaskExceptionResult;
use Laravel\Octane\Swoole\TaskResult;

/**
 * One long-lived worker: requests, Swoole tasks and ticks interleaved; no
 * tag, user or breadcrumb of one operation shows up in another, also when
 * the app sets them outside the HTTP middleware (terminating callbacks,
 * tasks, ticks).
 */
final class OctaneIsolationTest extends OctaneTestCase
{
    public function testThousandInterleavedOperationsInOneWorkerShareNothing(): void
    {
        $w = $this->worker();
        $expected = [];
        for ($i = 1; $i <= 1000; $i++) {
            switch ($i % 4) {
                case 0:
                    $r = $w->request('GET', '/octane/after/' . $i);
                    self::assertSame('after=' . $i, $r['body'] ?? null);
                    break;
                case 1:
                case 2:
                    $r = $w->request('GET', '/octane/scope/' . $i);
                    self::assertSame($i % 5 === 0 ? 500 : 200, $r['status'] ?? null);
                    if ($i % 5 === 0) {
                        $expected[] = ['request.n' => (string) $i, 'user' => 'user-' . $i, 'crumbs' => $i % 2];
                    }
                    break;
                default:
                    $n = $i;
                    $w->task(static function () use ($n): int {
                        BugCapsule::configureScope(static function (Scope $s) use ($n): void {
                            $s->setTag('task.n', (string) $n);
                            $s->setUser('task-' . $n);
                        });
                        if ($n % 7 === 0) {
                            BugCapsule::captureMessage('task checkpoint');
                        }

                        return $n;
                    });
                    if ($i % 7 === 0) {
                        $expected[] = ['task.n' => (string) $i, 'user' => 'task-' . $i, 'crumbs' => 0];
                    }
            }
        }

        $events = $this->events();
        self::assertCount(\count($expected), $events);
        foreach ($events as $k => $event) {
            $want = $expected[$k];
            $tags = $event['tags'];
            unset($tags['service.name'], $tags['framework']);
            $wantTags = $want;
            unset($wantTags['user'], $wantTags['crumbs']);
            self::assertSame($wantTags, $tags, 'event ' . $k);
            self::assertSame($want['user'], $event['user']['id'] ?? null, 'event ' . $k);
            self::assertCount($want['crumbs'], $event['breadcrumbs'] ?? [], 'event ' . $k);
        }
        $txs = $this->transactions();
        self::assertCount(750, $txs, 'one per request');
        foreach ($txs as $tx) {
            self::assertArrayNotHasKey('after.n', $tx['tags']);
            self::assertArrayNotHasKey('task.n', $tx['tags']);
        }
        $client = self::integration($w)->client();
        self::assertNotNull($client);
        self::assertSame(1, $client->scopeDepth(), 'back on the base scope');
        self::assertSame(['framework' => 'laravel'], $client->currentScope()->snapshot()['tags']);
        self::assertNull($client->currentScope()->snapshot()['userId']);
        self::assertSame(0, self::queuedItems($w));
    }

    public function testTaskExceptionIsReportedOnceAsTaskAndSentAfterTheTask(): void
    {
        $w = $this->worker();

        $result = $w->task(static function (): never {
            BugCapsule::configureScope(static fn (Scope $s) => $s->setTag('task.tag', 'a'));
            throw new FixtureException('task failed');
        });
        $ok = $w->task(static fn (): string => 'done');

        self::assertInstanceOf(TaskExceptionResult::class, $result, 'Octane\'s own result is unchanged');
        self::assertInstanceOf(TaskResult::class, $ok);
        self::assertSame('done', $ok->result);
        $events = $this->events();
        self::assertCount(1, $events, 'sent right after the task, before the worker exits');
        self::assertSame(['type' => 'job', 'handled' => false, 'data' => ['framework' => 'laravel', 'source' => 'task']], $events[0]['exception']['values'][0]['mechanism']);
        self::assertSame('a', $events[0]['tags']['task.tag'] ?? null, 'the task\'s own scope at the time of the error');
        $client = self::integration($w)->client();
        self::assertNotNull($client);
        self::assertArrayNotHasKey('task.tag', $client->currentScope()->snapshot()['tags']);
    }

    public function testTickListenerErrorsAreReportedAsTickAndScopesReset(): void
    {
        $w = $this->worker(configure: static function (Application $app): void {
            $app->booted(static function (Application $app): void {
                $app->make(Dispatcher::class)->listen('Laravel\\Octane\\Events\\TickReceived', static function (): void {
                    BugCapsule::configureScope(static fn (Scope $s) => $s->setTag('tick.tag', 'x'));
                    BugCapsule::captureMessage('tick ran');
                    throw new FixtureException('tick failed');
                });
            });
        });

        $w->tick();
        $w->request('GET', '/boom');

        $events = $this->events();
        self::assertCount(3, $events);
        self::assertSame('tick ran', $events[0]['message']['formatted'] ?? null);
        self::assertSame(['type' => 'job', 'handled' => false, 'data' => ['framework' => 'laravel', 'source' => 'tick']], $events[1]['exception']['values'][0]['mechanism']);
        self::assertArrayNotHasKey('tick.tag', $events[2]['tags']);
        self::assertSame('http', $events[2]['exception']['values'][0]['mechanism']['data']['source']);
    }

    /** Two workers (apps) booted one after the other in one process: the newest is used, nothing twice. */
    public function testRepeatedBootInOneProcess(): void
    {
        $first = $this->worker();
        $first->request('GET', '/boom');
        $first->stop();
        $second = $this->worker();
        $second->request('GET', '/boom');
        $second->request('GET', '/ok');

        self::assertCount(2, $this->events());
        self::assertCount(3, $this->transactions());
        self::assertSame(self::integration($second)->client(), BugCapsule::client());
        self::assertNotSame(self::integration($first), self::integration($second));
    }

    /** The exception handler resolved inside a sandbox gets the package callback once. */
    public function testHandlerResolvedPerSandboxReportsOnce(): void
    {
        $w = $this->worker(configure: static function (Application $app): void {
            $app['config']->set('octane.flush', [\Illuminate\Contracts\Debug\ExceptionHandler::class]);
        });

        for ($i = 0; $i < 3; $i++) {
            $w->request('GET', '/boom');
        }

        self::assertCount(3, $this->events());
    }
}

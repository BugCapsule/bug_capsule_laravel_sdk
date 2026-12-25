<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\FixtureException;
use BugCapsule\Laravel\Tests\Support\QueueTestCase;
use BugCapsule\Laravel\Tests\Support\TagJob;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;

/**
 * QA-A round-1 probes F1-F4 (adapted): on the job path the package captures
 * exactly what Laravel's exception handler reports, as on the HTTP path.
 * QueueReportingBaselineTest runs the same scenarios without the package;
 * Laravel's own log count must be the same in both.
 */
class QueueReportingTest extends QueueTestCase
{
    /** @return \ArrayObject<int, string> */
    protected function logs(): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $logged */
        $logged = new \ArrayObject();
        Event::listen(MessageLogged::class, static function (MessageLogged $m) use ($logged): void {
            $logged[] = $m->level;
        });

        return $logged;
    }

    /** F1: the handler's map() turns the job's exception into another one: one event, the mapped one, with the job's scope. */
    public function testMappedJobExceptionIsOneEvent(): void
    {
        $logged = $this->logs();
        $this->app->make(ExceptionHandler::class)->map(FixtureException::class, static fn (FixtureException $e): \RuntimeException => new \RuntimeException('mapped', 0, $e));
        TagJob::dispatch('mapped', true, 1);
        self::assertSame(0, $this->work());

        self::assertCount(1, $logged);
        if ($this->withProvider) {
            $events = $this->events();
            self::assertCount(1, $events, 'one job exception, one event');
            $types = array_column($events[0]['exception']['values'], 'type');
            self::assertContains(\RuntimeException::class, $types);
            self::assertSame(['job'], array_values(array_unique(array_column(array_column($events[0]['exception']['values'], 'mechanism'), 'type'))));
            self::assertSame('mapped', $events[0]['tags']['job.tag'], 'captured in the job\'s scope');
        }
    }

    /** F2: throttleUsing(): the package does not use up the app's report limit. */
    public function testThrottledJobExceptionsKeepLaravelsCount(): void
    {
        $logged = $this->logs();
        $this->app->make(ExceptionHandler::class)->throttleUsing(static fn (\Throwable $e): Limit => Limit::perMinute(2));
        TagJob::dispatch('t1', true, 1);
        TagJob::dispatch('t2', true, 1);
        TagJob::dispatch('t3', true, 1);
        self::assertSame(0, $this->work());

        self::assertCount(2, $logged, 'Laravel reports two within its own limit of 2');
        if ($this->withProvider) {
            self::assertSame(['t1', 't2'], array_map(static fn (array $e): string => $e['tags']['job.tag'], $this->events()), 'the same two');
        }
    }

    /** F3: a dispatch_sync() job whose exception the command catches is not reported. */
    public function testCaughtDispatchSyncInACommandIsNotReported(): void
    {
        $logged = $this->logs();
        Artisan::command('probe:sync', function (): int {
            try {
                dispatch_sync(new TagJob('sync', true, 1));
            } catch (FixtureException) {
                // handled by the application
            }

            return 0;
        });
        self::assertSame(0, $this->artisan('probe:sync')->run());

        self::assertCount(0, $logged);
        if ($this->withProvider) {
            $this->flushPackage();
            self::assertSame([], $this->events());
        }
    }

    /** F4: an app reportable() callback that stops reporting (registered before the package's) is honoured for jobs. */
    public function testReportableStopRegisteredBeforeThePackageIsHonoured(): void
    {
        $logged = $this->logs();
        TagJob::dispatch('stop', true, 1);
        self::assertSame(0, $this->work());

        self::assertCount(0, $logged);
        if ($this->withProvider) {
            $this->flushPackage();
            self::assertSame([], $this->events(), 'as on the HTTP path');
        }
    }

    protected function resolveApplicationExceptionHandler($app): void
    {
        parent::resolveApplicationExceptionHandler($app);
        if ($this->name() === 'testReportableStopRegisteredBeforeThePackageIsHonoured') {
            $app->make(ExceptionHandler::class)->reportable(static fn (FixtureException $e): bool => false);
        }
    }

    private function flushPackage(): void
    {
        $this->app->make(\BugCapsule\Laravel\Integration::class)->flush(0.2);
    }
}

<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Tests\Support\FixtureException;
use BugCapsule\Laravel\Tests\Support\IgnoredException;
use BugCapsule\Laravel\Tests\Support\TestCase;
use Illuminate\Contracts\Debug\ExceptionHandler;

/** Exceptions reach BugCapsule through Laravel's exception handler only. */
final class ExceptionReportingTest extends TestCase
{
    public function testDontReportIsHonoured(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        self::assertInstanceOf(\Illuminate\Foundation\Exceptions\Handler::class, $handler);
        $handler->dontReport(IgnoredException::class);

        $this->get('/ignored')->assertStatus(500);

        self::assertSame([], $this->events());
        self::assertSame('internal_error', $this->onlyTransaction()['status']);
    }

    public function testOurCallbackRunsBeforeCallbacksAddedLater(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        self::assertInstanceOf(\Illuminate\Foundation\Exceptions\Handler::class, $handler);
        // Laravel runs report callbacks in order. Ours is added at boot, so a
        // callback added later that returns false (stop) only stops Laravel's
        // logging; one added earlier (bootstrap/app.php withExceptions) that
        // returns false would stop ours too (documented limitation).
        $seen = 0;
        $handler->reportable(static function (FixtureException $e) use (&$seen): bool {
            $seen++;

            return false;
        });

        $this->get('/boom')->assertStatus(500);

        self::assertSame(1, $seen);
        self::assertCount(1, $this->events(), 'our callback runs first (registered at boot)');
    }

    public function testManualCaptureThenAutomaticReportCountsOnce(): void
    {
        $this->get('/manual-then-throw')->assertStatus(500);

        $events = $this->events();
        self::assertCount(1, $events, 'captureException + report() + the handler: one event per request scope');
        self::assertSame('manual', $events[0]['exception']['values'][0]['mechanism']['type']);
        $client = BugCapsule::client();
        self::assertNotNull($client);
        self::assertSame(2, $client->diagnostics()['counters']['dropped']['duplicate'] ?? null);
    }

    public function testSameErrorInTwoRequestsIsTwoOccurrences(): void
    {
        $this->get('/boom')->assertStatus(500);
        $this->get('/boom')->assertStatus(500);

        $events = $this->events();
        self::assertCount(2, $events);
        self::assertNotSame($events[0]['eventId'], $events[1]['eventId']);
    }

    public function testReportHelperOutsideARequestIsCaptured(): void
    {
        report(new FixtureException('from a scheduled closure'));
        BugCapsule::flush(0.2);

        $events = $this->events();
        self::assertCount(1, $events);
        self::assertSame('laravel', $events[0]['tags']['framework']);
        self::assertArrayNotHasKey('trace', $events[0]['contexts'], 'no active request: no invented parent');
    }

    public function testRenderedResponseIsLaravelsOwn(): void
    {
        $this->app['config']->set('app.debug', false);
        $response = $this->getJson('/boom');

        $response->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
        self::assertCount(1, $this->events());
    }
}

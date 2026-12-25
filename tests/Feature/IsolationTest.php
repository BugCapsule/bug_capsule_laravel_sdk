<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Tests\Support\TestCase;
use BugCapsule\Scope;
use BugCapsule\Transport\InMemoryTransport;

/**
 * Section 05 Scope row: every request has its own scope, cleaned up in
 * finally. PHP handles one request at a time per process (FPM, php -S), so
 * "interleaved" means 1000 requests handled one after another by the same
 * application and client, as a worker would, with different tags and some
 * failures in between.
 */
final class IsolationTest extends TestCase
{
    public function testThousandRequestsWithDifferentTagsDoNotLeak(): void
    {
        $this->memory = new InMemoryTransport(5000);
        $this->refreshApplication();
        BugCapsule::configureScope(static function (Scope $scope): void {
            $scope->setTag('app.base', 'kept');
        });
        $client = BugCapsule::client();
        self::assertNotNull($client);
        $depth = $client->scopeDepth();

        for ($n = 1; $n <= 1000; $n++) {
            $this->get('/tag/' . $n)->assertStatus($n % 3 === 0 ? 500 : 200);
            self::assertSame($depth, $client->scopeDepth(), "scope stack back to base after request $n");
            self::assertNull($client->getActiveSpan(), "no active span left after request $n");
        }
        $this->get('/boom')->assertStatus(500);

        $events = $this->events();
        self::assertCount(334, $events);
        $expected = 3;
        foreach (\array_slice($events, 0, 333) as $event) {
            self::assertSame((string) $expected, $event['tags']['request.n']);
            self::assertSame('kept', $event['tags']['app.base']);
            $expected += 3;
        }
        $last = $events[333];
        self::assertArrayNotHasKey('request.n', $last['tags'], 'nothing from earlier requests');
        self::assertSame('kept', $last['tags']['app.base']);

        $txs = $this->transactions();
        self::assertCount(1001, $txs);
        self::assertCount(1001, array_unique(array_column($txs, 'traceId')), 'a new trace per request');
        $byStatus = array_count_values(array_column($txs, 'status'));
        self::assertSame(['ok' => 667, 'internal_error' => 334], $byStatus);
        foreach ($txs as $tx) {
            self::assertSame('GET', $tx['tags']['http.method']);
        }
        self::assertSame(0, $client->diagnostics()['counters']['dropped']['queue_full'] ?? 0);
    }

    public function testScopeIsCleanedUpWhenTheRequestThrows(): void
    {
        $client = BugCapsule::client();
        self::assertNotNull($client);
        $depth = $client->scopeDepth();

        $this->get('/tag/3')->assertStatus(500);
        self::assertSame($depth, $client->scopeDepth());
        report(new \RuntimeException('after the request'));
        BugCapsule::flush(0.2);

        $events = $this->events();
        self::assertCount(2, $events);
        self::assertSame('3', $events[0]['tags']['request.n']);
        self::assertArrayNotHasKey('request.n', $events[1]['tags']);
    }
}

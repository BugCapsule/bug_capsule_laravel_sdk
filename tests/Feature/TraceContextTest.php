<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\TestCase;

/** Section 07: inbound traceparent is continued only on trusted_trace_routes. */
final class TraceContextTest extends TestCase
{
    private const TRACE = '0af7651916cd43dd8448eb211c80319c';
    private const SPAN = 'b7ad6b7169203331';
    private const HEADER = '00-' . self::TRACE . '-' . self::SPAN . '-01';

    protected array $bugcapsule = ['trusted_trace_routes' => ['api/*']];

    public function testTrustedRouteContinuesTheCallersTrace(): void
    {
        $this->post('/api/orders/7', [], ['traceparent' => self::HEADER])->assertCreated();

        $tx = $this->onlyTransaction();
        self::assertSame('POST /api/orders/{id}', $tx['name']);
        self::assertSame(self::TRACE, $tx['traceId']);
        self::assertSame(self::SPAN, $tx['parentSpanId']);
        self::assertSame(1, $this->counters()['continued']);
    }

    public function testUntrustedRouteStartsANewTrace(): void
    {
        $this->get('/ok', ['traceparent' => self::HEADER])->assertOk();

        $tx = $this->onlyTransaction();
        self::assertNotSame(self::TRACE, $tx['traceId']);
        self::assertArrayNotHasKey('parentSpanId', $tx);
        self::assertSame(1, $this->counters()['restarted']['untrusted']);
    }

    public function testInvalidValueOnTrustedRouteStartsANewTrace(): void
    {
        $this->post('/api/orders/7', [], ['traceparent' => '00-' . str_repeat('0', 32) . '-' . self::SPAN . '-01'])->assertCreated();

        self::assertNotSame(str_repeat('0', 32), $this->onlyTransaction()['traceId']);
        self::assertSame(1, $this->counters()['restarted']['invalid']);
    }

    public function testCommaJoinedValuesAreAmbiguousAndRestart(): void
    {
        $this->post('/api/orders/7', [], ['traceparent' => self::HEADER . ',' . self::HEADER])->assertCreated();

        self::assertNotSame(self::TRACE, $this->onlyTransaction()['traceId']);
        self::assertSame(1, $this->counters()['restarted']['multiple']);
    }

    public function testMissingHeaderStartsANewTrace(): void
    {
        $this->post('/api/orders/7')->assertCreated();

        self::assertSame(1, $this->counters()['restarted']['missing']);
    }

    public function testTraceparentHeaderIsNotEchoedOrStored(): void
    {
        $this->get('/ok', ['traceparent' => self::HEADER])->assertOk()->assertHeaderMissing('traceparent');
        self::assertStringNotContainsString(self::SPAN, implode("\n", $this->memory->bodies()));
    }

    /** @return array<string, mixed> */
    private function counters(): array
    {
        $client = $this->app->make(Integration::class)->client();
        self::assertNotNull($client);

        return $client->diagnostics()['tracing']['counters'];
    }
}

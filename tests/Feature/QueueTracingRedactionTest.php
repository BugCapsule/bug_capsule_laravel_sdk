<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\ProbeJob;
use BugCapsule\Laravel\Tests\Support\QueueTracingTestCase;
use BugCapsule\Laravel\Tests\Support\Routes;
use Illuminate\Support\Facades\DB;

/**
 * Section 09 canaries for queues: fake secrets in job properties
 * (arguments), in a free-text displayName, in the exception message and in
 * inbound metadata never reach envelopes, the payload metadata or
 * diagnostics.
 */
final class QueueTracingRedactionTest extends QueueTracingTestCase
{
    private const ARG = 'ARG-CANARY-51d0e2-SECRET';
    private const EMAIL = 'queue-user@example.test';

    public function testCanariesAreAbsent(): void
    {
        $client = $this->integration()->client();
        self::assertNotNull($client);
        $client->startTransaction(['name' => 'producer', 'op' => 'test.producer'], static function (): void {
            ProbeJob::dispatch('fail', 1, self::ARG, 'Charge card for ' . self::EMAIL . ' ' . Routes::CANARY);
            ProbeJob::dispatch('ok', 1, self::ARG);
        });
        $metadata = '';
        foreach ($this->queuedPayloads() as $p) {
            $metadata .= json_encode($p['bugcapsule'], JSON_THROW_ON_ERROR);
            self::assertStringContainsString(self::ARG, (string) json_encode($p), 'the host payload itself holds the argument (Laravel\'s data)');
        }
        $this->insertRawJob(['bugcapsule' => ['v' => 1, 'traceparent' => '00-' . self::ARG . '-x-01', 'baggage' => self::EMAIL]]);
        self::assertSame(0, $this->work());

        $txs = $this->attempts();
        self::assertCount(3, $txs);
        self::assertSame(ProbeJob::class, $txs[0]['name'], 'a free-text displayName is not used as the name');
        $serialized = implode("\n", $this->memory->bodies())
            . $metadata
            . json_encode($this->integration()->diagnostics(), JSON_THROW_ON_ERROR)
            . json_encode($client->diagnostics(), JSON_THROW_ON_ERROR);
        foreach ([self::ARG, '51d0e2', self::EMAIL, Routes::CANARY, '7f3a9c', 'Charge card', self::KEY] as $needle) {
            self::assertStringNotContainsString($needle, $serialized, 'leaked: ' . substr($needle, 0, 8));
        }
        self::assertStringContainsString('FixtureException', $serialized);
        self::assertSame(1, DB::table('failed_jobs')->count());
    }
}

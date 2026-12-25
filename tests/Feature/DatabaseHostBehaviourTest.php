<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Tests\Support\DatabaseRoutes;
use BugCapsule\Laravel\Tests\Support\DatabaseTestCase;
use BugCapsule\Laravel\Tests\Support\Models\Author;
use BugCapsule\Transport\Envelope;
use BugCapsule\Transport\TransportInterface;
use BugCapsule\Transport\TransportResult;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Query results, response status/body/headers and exceptions are the same
 * with the database integration on, off, and without the package.
 */
final class DatabaseHostBehaviourTest extends DatabaseTestCase
{
    private const PATHS = ['/db/eager', '/db/n-plus-one', '/db/write', '/db/fail', '/db/fail-caught', '/db/fail-then-query', '/db/tx-commit', '/db/tx-rollback', '/db/tx-nested', '/db/canary', '/db/cursor', '/db/in-span', '/db/nested-tx', '/db/chunk', '/db/pretend', '/db/repeat/120'];

    /** @param array<string, mixed> $config */
    private function mode(array $config, bool $withProvider): void
    {
        BugCapsule::close(0.0);
        $this->bugcapsule = $config;
        $this->withProvider = $withProvider;
        $this->refreshApplication();
        DatabaseRoutes::createSchema();
        DatabaseRoutes::seed();
    }

    /** @return array<string, array<string, mixed>> */
    private function observe(): array
    {
        $out = [];
        foreach (self::PATHS as $path) {
            $r = $this->get($path);
            $headers = $r->headers->all();
            unset($headers['date']);
            $e = $r->exception;
            $out[$path] = [
                'status' => $r->getStatusCode(),
                'body' => $r->getContent(),
                'headers' => $headers,
                'exception' => $e === null ? null : [$e::class, $e->getMessage(), $e->getCode(), $e->getPrevious() === null ? null : $e->getPrevious()::class],
            ];
        }
        // Direct use outside requests.
        try {
            DB::select('select * from bc_missing_table');
            $out['direct-fail'] = 'no exception';
        } catch (QueryException $e) {
            $out['direct-fail'] = [$e::class, $e->getSql(), $e->getBindings(), $e->getMessage()];
        }
        $out['direct-rows'] = Author::query()->orderBy('id')->get()->toArray();
        $out['transaction-level'] = DB::transactionLevel();

        return $out;
    }

    public function testSameResultsWithTheIntegrationOnOffAndWithoutThePackage(): void
    {
        $on = $this->observe();
        self::assertNotSame([], $this->transactions());

        $this->mode(['database' => ['enabled' => false]], true);
        $off = $this->observe();

        $this->mode(['database' => ['enabled' => true, 'models' => [Author::class], 'repeat_threshold' => 2]], true);
        $models = $this->observe();

        $this->mode([], false);
        $none = $this->observe();

        // /db/tx-abandoned is not in PATHS (it leaves a transaction open on purpose).
        self::assertSame($none, $off);
        self::assertSame($none, $on);
        self::assertSame($none, $models);
        self::assertSame(500, $on['/db/fail']['status']);
        self::assertSame(QueryException::class, $on['/db/fail']['exception'][0]);
    }

    public function testThrowingTransportChangesNothing(): void
    {
        $expected = $this->observe();
        $this->transport = new class implements TransportInterface {
            public function send(Envelope $envelope, float $timeout): TransportResult
            {
                throw new \RuntimeException('receiver offline');
            }

            public function close(float $timeout): void
            {
            }
        };
        BugCapsule::close(0.0);
        $this->refreshApplication();
        DatabaseRoutes::createSchema();
        DatabaseRoutes::seed();
        self::assertSame($expected, $this->observe());
    }
}

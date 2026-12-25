<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Process;

use BugCapsule\Laravel\Tests\Support\DatabaseRoutes;
use BugCapsule\Laravel\Tests\Support\Processes;
use PHPUnit\Framework\TestCase;

/**
 * The database fixture in child processes (php -S as the web-SAPI stand-in,
 * artisan-style console runs) with an SQLite file, sending over real HTTP
 * to a loopback receiver, compared with the same app without the package.
 */
final class DatabaseProcessTest extends TestCase
{
    private Processes $p;
    private string $db = '';

    protected function setUp(): void
    {
        $this->p = new Processes();
        $this->db = $this->p->dir . '/' . DatabaseRoutes::DBPATH_CANARY . '.sqlite';
        touch($this->db);
    }

    protected function tearDown(): void
    {
        @unlink($this->db);
        $this->p->cleanup();
    }

    /** @param array<string, string> $extra @return array<string, string> */
    private function env(string $url, array $extra = []): array
    {
        return $extra + [
            'BUGCAPSULE_INGEST_KEY' => 'proc-test-key-not-real-0020',
            'BUGCAPSULE_SERVICE' => 'laravel-db-proc',
            'BUGCAPSULE_URL' => $url,
            'BUGCAPSULE_TRACES_SAMPLE_RATE' => '1',
            'BUGCAPSULE_CLOSE_TIMEOUT' => '0.3',
            'FIXTURE_DB' => $this->db,
        ];
    }

    private function reset(string $url): void
    {
        $r = $this->p->artisan(['fixture:db-reset'], $this->env($url, ['FIXTURE_PROVIDER' => 'none']));
        self::assertSame(0, $r['exit'], $r['stderr']);
    }

    /** @return list<array<string, mixed>> */
    private static function payloads(array $envelopes, string $type): array
    {
        $out = [];
        foreach ($envelopes as $e) {
            foreach ($e['items'] as $item) {
                if ($item['type'] === $type) {
                    $out[] = $item['payload'];
                }
            }
        }

        return $out;
    }

    private const PATHS = ['/db/n-plus-one', '/db/eager', '/db/fail', '/db/fail-caught', '/db/tx-rollback', '/db/tx-nested', '/db/canary'];

    /** @return array<string, array{status: int, body: string, type: string}> */
    private function observe(string $app): array
    {
        $out = [];
        foreach (self::PATHS as $path) {
            $r = Processes::request($app, 'GET', $path);
            $out[$path] = ['status' => $r['status'], 'body' => $r['body'], 'type' => $r['headers']['content-type'] ?? ''];
        }

        return $out;
    }

    public function testDatabaseSpansOverRealHttpWithoutCanariesAndSameResponsesAsWithoutThePackage(): void
    {
        $recv = $this->p->receiver();
        $this->reset($recv);
        $baseline = $this->observe($this->p->app($this->env($recv, ['FIXTURE_PROVIDER' => 'none'])));
        $this->reset($recv);
        $with = $this->observe($this->p->app($this->env($recv)));
        self::assertSame($baseline, $with);
        self::assertSame(500, $with['/db/fail']['status']);

        $envelopes = $this->p->received(\count(self::PATHS) + 2);
        $txs = array_column(self::payloads($envelopes, 'transaction'), null, 'name');
        self::assertCount(\count(self::PATHS), $txs, $this->p->logs());
        $n1 = $txs['GET /db/n-plus-one'];
        self::assertCount(7, $n1['spans']);
        self::assertSame('6', $n1['tags']['db.repeated_query_max']);
        self::assertSame(['internal_error'], array_column($txs['GET /db/fail']['spans'], 'status'));
        self::assertSame(['internal_error'], array_column($txs['GET /db/fail-caught']['spans'], 'status'));
        self::assertSame(['aborted'], array_column(array_values(array_filter($txs['GET /db/tx-rollback']['spans'], static fn (array $s): bool => $s['op'] === 'db.sql.transaction')), 'status'));
        $events = self::payloads($envelopes, 'event');
        self::assertCount(2, $events, '/db/fail and /db/tx-rollback, once each');

        $raw = $this->p->receivedRaw();
        foreach ([DatabaseRoutes::SQL_CANARY, DatabaseRoutes::BINDING_CANARY, DatabaseRoutes::ATTR_CANARY, DatabaseRoutes::PASSWORD_CANARY, DatabaseRoutes::DBPATH_CANARY, DatabaseRoutes::CONNECTION_CANARY, DatabaseRoutes::HOST_CANARY, DatabaseRoutes::USER_CANARY, 'bc_authors', 'bc_posts', 'bc_secrets', 'bc_missing_table', 'bc_secret_col', 'select *', 'insert into'] as $canary) {
            self::assertStringNotContainsString($canary, $raw, $canary);
        }
    }

    public function testOfflineReceiverKeepsResponsesAndAddsAtMostTheCloseTimeout(): void
    {
        $closed = 'http://127.0.0.1:' . Processes::freePort();
        $this->reset($closed);
        $baselineApp = $this->p->app($this->env($closed, ['FIXTURE_PROVIDER' => 'none']));
        $app = $this->p->app($this->env($closed));
        foreach (['/db/n-plus-one', '/db/fail', '/db/eager'] as $path) {
            $base = Processes::request($baselineApp, 'GET', $path);
            $with = Processes::request($app, 'GET', $path);
            self::assertSame($base['status'], $with['status'], $path);
            self::assertSame($base['body'], $with['body'], $path);
            self::assertLessThan($base['seconds'] + 1.5, $with['seconds'], $path . ' (close_timeout 0.3)');
        }
    }

    public function testArtisanTaskTransactionKeepsExitCodesAndSendsSpans(): void
    {
        $recv = $this->p->receiver();
        $this->reset($recv);
        $base = $this->p->artisan(['fixture:db'], $this->env($recv, ['FIXTURE_PROVIDER' => 'none']));
        $with = $this->p->artisan(['fixture:db'], $this->env($recv));
        self::assertSame([0, '2,2,2,2,2,2'], [$base['exit'], trim($base['stdout'])]);
        self::assertSame([$base['exit'], $base['stdout']], [$with['exit'], $with['stdout']]);

        $baseFail = $this->p->artisan(['fixture:db', '--fail'], $this->env($recv, ['FIXTURE_PROVIDER' => 'none']));
        $withFail = $this->p->artisan(['fixture:db', '--fail'], $this->env($recv));
        self::assertSame(1, $baseFail['exit']);
        self::assertSame($baseFail['exit'], $withFail['exit']);

        $envelopes = $this->p->received(3);
        $all = self::payloads($envelopes, 'transaction');
        // Each run also has the package's artisan command transaction (tag cli.exit_code). It is not
        // the active span, so the queries are only in the transaction the command opened itself.
        $commands = array_values(array_filter($all, static fn (array $tx): bool => isset($tx['tags']['cli.exit_code'])));
        self::assertSame([['fixture:db', '0'], ['fixture:db', '1']], array_map(static fn (array $tx): array => [$tx['name'], $tx['tags']['cli.exit_code']], $commands));
        foreach ($commands as $tx) {
            self::assertSame([], array_values(array_filter($tx['spans'] ?? [], static fn (array $s): bool => str_starts_with((string) ($s['op'] ?? ''), 'db.'))), 'no database spans in the command transaction');
        }
        $txs = array_values(array_filter($all, static fn (array $tx): bool => !isset($tx['tags']['cli.exit_code'])));
        self::assertSame(['fixture:db', 'fixture:db'], array_column($txs, 'name'));
        self::assertCount(7, $txs[0]['spans']);
        self::assertSame('ok', $txs[0]['status']);
        self::assertSame('internal_error', $txs[1]['status']);
        // The failing query is the last one of an app-owned transaction that
        // ended by the exception: the core closes it as "cancelled" (documented).
        self::assertSame('cancelled', $txs[1]['spans'][7]['status'] ?? null);
        self::assertCount(1, self::payloads($envelopes, 'event'));
        self::assertStringNotContainsString(DatabaseRoutes::BINDING_CANARY, $this->p->receivedRaw());
    }
}

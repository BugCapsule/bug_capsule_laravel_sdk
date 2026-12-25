<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Process;

use BugCapsule\Laravel\Tests\Support\Processes;
use BugCapsule\Laravel\Tests\Support\Routes;
use PHPUnit\Framework\TestCase;

/**
 * Horizon on Redis: real `php artisan horizon` (master), its
 * `horizon:supervisor` and `horizon:work` processes, Horizon's RedisQueue
 * for producers, and `horizon:terminate`.
 *
 * Needs a Redis-protocol server on loopback: set BUGCAPSULE_TEST_REDIS_PORT
 * (each run uses its own key prefix). Skipped otherwise. Never point it at
 * a Redis that holds real data.
 */
final class HorizonRedisProcessTest extends TestCase
{
    private const SECRET = 'HZN-REDIS-CANARY-0b9e31';

    private Processes $p;
    private string $db = '';
    private int $port = 0;
    /** @var list<int> PIDs of this test's Horizon process trees (master and its descendants) */
    private array $tree = [];

    protected function setUp(): void
    {
        $port = (int) getenv('BUGCAPSULE_TEST_REDIS_PORT');
        if ($port <= 0) {
            self::markTestSkipped('BUGCAPSULE_TEST_REDIS_PORT is not set (no local Redis-protocol test server)');
        }
        $this->port = $port;
        $this->p = new Processes();
    }

    protected function tearDown(): void
    {
        if (!isset($this->p)) {
            return;
        }
        foreach (array_reverse($this->tree) as $pid) {
            if (posix_kill($pid, 0)) {
                posix_kill($pid, SIGKILL); // a PID of this test's own process tree
            }
        }
        $this->p->cleanup();
    }

    /** @param array<string, string> $extra @return array<string, string> */
    private function env(string $url, array $extra = []): array
    {
        return $extra + [
            'BUGCAPSULE_INGEST_KEY' => 'proc-test-key-not-real-0017',
            'BUGCAPSULE_SERVICE' => 'laravel-horizon-redis',
            'BUGCAPSULE_URL' => $url,
            'BUGCAPSULE_TRACES_SAMPLE_RATE' => '1',
            'BUGCAPSULE_CLOSE_TIMEOUT' => '0.3',
            'FIXTURE_HORIZON' => '1',
            'FIXTURE_REDIS_PORT' => (string) $this->port,
            'FIXTURE_REDIS_PREFIX' => 'bcfixture-' . bin2hex(random_bytes(4)) . ':',
            'FIXTURE_QUEUE_DB' => $this->db,
        ];
    }

    /** @param array<string, string> $env @return array<string, string> */
    private function freshDb(array $env): array
    {
        $this->db = $this->p->dir . '/horizon-redis-' . bin2hex(random_bytes(3)) . '.sqlite';
        touch($this->db);
        $env['FIXTURE_QUEUE_DB'] = $this->db;
        $r = $this->p->artisan(['fixture:queue-migrate'], $env);
        self::assertSame(0, $r['exit'], $r['stdout'] . $r['stderr']);

        return $env;
    }

    private function failedRows(): int
    {
        return (int) (new \PDO('sqlite:' . $this->db))->query('select count(*) from failed_jobs')?->fetchColumn();
    }

    /** @param array<string, string> $env */
    private function redis(array $env): \Redis
    {
        $r = new \Redis();
        $r->connect('127.0.0.1', $this->port, 2.0);
        $r->setOption(\Redis::OPT_PREFIX, $env['FIXTURE_REDIS_PREFIX']);

        return $r;
    }

    /** @return list<array<string, mixed>> */
    private function payloads(string $type, int $min = 0, float $wait = 3.0): array
    {
        $out = [];
        foreach ($this->p->received($min, $wait) as $envelope) {
            foreach ($envelope['items'] as $item) {
                if ($item['type'] === $type) {
                    $out[] = $item['payload'];
                }
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function attempts(int $min): array
    {
        $deadline = microtime(true) + 10;
        do {
            $txs = array_values(array_filter($this->payloads('transaction', 0, 0.0), static fn (array $t): bool => $t['op'] === 'queue.process'));
            if (\count($txs) >= $min) {
                return $txs;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        return $txs;
    }

    /** Descendants of $pid (ps, by parent PID), recorded for tearDown. */
    private function remember(int $pid): void
    {
        $all = [$pid];
        for ($i = 0; $i < \count($all); $i++) {
            $out = (string) shell_exec('ps -o pid= -o ppid= -ax');
            foreach (preg_split('/\R/', trim($out)) ?: [] as $line) {
                $cols = preg_split('/\s+/', trim($line)) ?: [];
                if (\count($cols) === 2 && (int) $cols[1] === $all[$i] && !\in_array((int) $cols[0], $all, true)) {
                    $all[] = (int) $cols[0];
                }
            }
        }
        $this->tree = array_values(array_unique([...$this->tree, ...$all]));
    }

    /**
     * Runs the master with one worker until $done() is true, then
     * `horizon:terminate`. Returns the master's exit and the time it took to
     * stop after horizon:terminate.
     *
     * @param array<string, string> $env
     * @param callable(): bool $done
     * @return array{exit: int, signaled: bool, stop: float, terminate: int, out: string, workerSeen: bool}
     */
    private function horizon(array $env, callable $done, float $timeout = 40.0): array
    {
        $master = $this->p->startArtisan(['horizon'], $env);
        $deadline = microtime(true) + $timeout;
        $workerSeen = false;
        while (microtime(true) < $deadline && !$done()) {
            $this->remember($master['pid']);
            $workerSeen = $workerSeen || \count($this->tree) >= 3;
            usleep(200_000);
        }
        $this->remember($master['pid']);
        $workerSeen = $workerSeen || \count($this->tree) >= 3;
        $t = microtime(true);
        $terminate = $this->p->artisan(['horizon:terminate'], $env);
        $r = Processes::wait($master, 30.0);

        return ['exit' => $r['exit'], 'signaled' => $r['signaled'], 'stop' => microtime(true) - $t, 'terminate' => $terminate['exit'], 'out' => $r['stdout'] . $r['stderr'] . $terminate['stdout'], 'workerSeen' => $workerSeen];
    }

    /** @return array{master: array{exit: int, signaled: bool, stop: float, terminate: int, out: string, workerSeen: bool}, completed: int, failed: int, failedRows: int, keys: list<string>} */
    private function scenario(bool $withPackage, string $url, array $extra = []): array
    {
        $env = $this->freshDb($this->env($url, ($withPackage ? [] : ['FIXTURE_PROVIDER' => 'none']) + $extra));
        foreach ([['ok', '--count=3'], ['fail', '--tries=2'], ['release-once', '--tries=3']] as [$mode, $opt]) {
            $r = $this->p->artisan(['fixture:dispatch', $mode, $opt, '--traced', '--connection=redis', '--secret=' . self::SECRET], $env);
            self::assertSame(0, $r['exit'], $r['stdout'] . $r['stderr']);
        }
        $redis = $this->redis($env);
        $keys = [];
        foreach ($redis->lRange('queues:default', 0, -1) ?: [] as $raw) {
            $keys = [...$keys, ...array_keys((array) json_decode((string) $raw, true))];
        }
        $keys = array_values(array_unique($keys));
        sort($keys);
        $master = $this->horizon($env, function () use ($redis): bool {
            return (int) $redis->zCard('horizon:completed_jobs') + (int) $redis->zCard('horizon:failed_jobs') >= 5 && (int) $redis->lLen('queues:default') === 0 && (int) $redis->zCard('queues:default:delayed') === 0 && (int) $redis->zCard('queues:default:reserved') === 0;
        });

        return ['master' => $master, 'completed' => (int) $redis->zCard('horizon:completed_jobs'), 'failed' => (int) $redis->zCard('horizon:failed_jobs'), 'failedRows' => $this->failedRows(), 'keys' => $keys];
    }

    public function testHorizonOnRedisMatchesTheBaselineAndOnlyWorkersSend(): void
    {
        $recv = $this->p->receiver();
        $baseline = $this->scenario(false, $recv);
        self::assertSame([], $this->p->received(0, 0.3));
        $with = $this->scenario(true, $recv);
        fwrite(STDERR, \sprintf("[horizon redis] baseline stop %.2f s, with package %.2f s\n", $baseline['master']['stop'], $with['master']['stop']));

        self::assertTrue($with['master']['workerSeen'], 'master, supervisor and worker processes ran: ' . $with['master']['out']);
        // The master prints its workers' job lines, as without the package.
        foreach ([$baseline, $with] as $run) {
            self::assertMatchesRegularExpression('/ProbeJob[ .]+RUNNING/', $run['master']['out']);
            self::assertMatchesRegularExpression('/ProbeJob[ .]+[0-9.]+m?s DONE/', $run['master']['out']);
        }
        self::assertSame(
            [$baseline['master']['exit'], $baseline['master']['signaled'], $baseline['master']['terminate'], $baseline['completed'], $baseline['failed'], $baseline['failedRows']],
            [$with['master']['exit'], $with['master']['signaled'], $with['master']['terminate'], $with['completed'], $with['failed'], $with['failedRows']],
            'same exits, Horizon completed/failed records and failed_jobs rows as without the package',
        );
        self::assertSame(0, $with['master']['exit']);
        self::assertSame(1, $with['failedRows']);
        self::assertSame(self::sortedWith($baseline['keys'], 'bugcapsule'), $with['keys'], 'Horizon payload keys unchanged, plus "bugcapsule"');

        // 3 ok + fail ×2 + release-once ×2 = 7 attempts, all in the worker.
        $attempts = $this->attempts(7);
        self::assertCount(7, $attempts, $this->p->logs());
        self::assertCount(7, array_unique(array_column($attempts, 'spanId')));
        $outcomes = array_count_values(array_map(static fn (array $t): string => $t['tags']['queue.outcome'], $attempts));
        ksort($outcomes);
        self::assertSame(['dead_letter' => 1, 'ok' => 4, 'released' => 1, 'retry' => 1], $outcomes);
        $publish = [];
        foreach ($this->payloads('transaction') as $tx) {
            foreach ($tx['spans'] ?? [] as $s) {
                if ($s['op'] === 'queue.publish') {
                    $publish[$s['spanId']] = [$tx['traceId'], $s['status']];
                }
            }
        }
        self::assertCount(5, $publish);
        foreach ($publish as [, $status]) {
            self::assertSame('ok', $status, 'publish spans end at JobQueued with Horizon\'s RedisQueue');
        }
        foreach ($attempts as $a) {
            self::assertSame('horizon', $a['tags']['queue.runner']);
            self::assertSame('redis', $a['tags']['queue.connection']);
            self::assertArrayHasKey($a['parentSpanId'], $publish, 'continued from the producer');
            self::assertSame($publish[$a['parentSpanId']][0], $a['traceId']);
        }
        // Only the worker's two failing attempts produced events; the
        // master and the supervisor sent nothing.
        $events = $this->payloads('event');
        self::assertCount(2, $events);
        foreach ($events as $e) {
            self::assertSame('horizon', $e['tags']['queue.runner']);
            self::assertSame('job', $e['exception']['values'][0]['mechanism']['type']);
        }
        $raw = $this->p->receivedRaw();
        foreach ([self::SECRET, Routes::CANARY, 'proc-test-key-not-real', gethostname() ?: 'no-host'] as $needle) {
            self::assertStringNotContainsString($needle, $raw);
        }
    }

    public function testHorizonTerminateLetsTheRunningJobFinishAndItIsSent(): void
    {
        $results = [];
        foreach ([false, true] as $withPackage) {
            $this->p->clearReceived();
            $recv = $this->p->receiver();
            $env = $this->freshDb($this->env($recv, $withPackage ? [] : ['FIXTURE_PROVIDER' => 'none']));
            self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'sleep', '--seconds=2', '--traced', '--connection=redis'], $env)['exit']);
            $redis = $this->redis($env);
            // horizon:terminate while the 2 s job runs.
            $m = $this->horizon($env, static fn (): bool => (int) $redis->zCard('queues:default:reserved') > 0, 40.0);
            $results[] = ['exit' => $m['exit'], 'signaled' => $m['signaled'], 'completed' => (int) $redis->zCard('horizon:completed_jobs'), 'left' => (int) $redis->lLen('queues:default') + (int) $redis->zCard('queues:default:reserved')];
        }
        self::assertSame($results[0], $results[1], 'same exit, the running job completed as without the package');
        self::assertSame(1, $results[1]['completed']);
        $attempts = $this->attempts(1);
        self::assertCount(1, $attempts);
        self::assertSame('ok', $attempts[0]['tags']['queue.outcome']);
        self::assertSame('horizon', $attempts[0]['tags']['queue.runner']);
    }

    public function testOfflineReceiverDoesNotChangeHorizon(): void
    {
        $closed = 'http://127.0.0.1:' . Processes::freePort();
        $baseline = $this->scenario(false, $closed);
        $with = $this->scenario(true, $closed);
        fwrite(STDERR, \sprintf("[horizon redis offline] baseline stop %.2f s, with package %.2f s\n", $baseline['master']['stop'], $with['master']['stop']));
        self::assertSame(
            [$baseline['master']['exit'], $baseline['completed'], $baseline['failed'], $baseline['failedRows']],
            [$with['master']['exit'], $with['completed'], $with['failed'], $with['failedRows']],
        );
        self::assertLessThan($baseline['master']['stop'] + 3.0, $with['master']['stop'], 'horizon:terminate is not held up');
    }

    /** @param list<string> $keys @return list<string> */
    private static function sortedWith(array $keys, string $key): array
    {
        $keys[] = $key;
        sort($keys);

        return $keys;
    }
}

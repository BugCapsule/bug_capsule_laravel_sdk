<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Process;

use BugCapsule\Laravel\Tests\Support\Processes;
use BugCapsule\Laravel\Tests\Support\Routes;
use PHPUnit\Framework\TestCase;

/**
 * Queue tracing in real processes: a producer artisan process and `queue:work`
 * worker processes on a shared SQLite file (database driver), sending to the
 * loopback receiver. Baselines run the same commands without the package
 * (FIXTURE_PROVIDER=none) and must give the same exit codes and rows.
 */
final class QueueProcessTest extends TestCase
{
    private const SECRET = 'PROC-ARG-CANARY-93be11';

    private Processes $p;
    private string $db = '';

    protected function setUp(): void
    {
        $this->p = new Processes();
    }

    protected function tearDown(): void
    {
        $this->p->cleanup();
    }

    /** @param array<string, string> $extra @return array<string, string> */
    private function env(string $url, array $extra = []): array
    {
        return $extra + [
            'BUGCAPSULE_INGEST_KEY' => 'proc-test-key-not-real-0016',
            'BUGCAPSULE_SERVICE' => 'laravel-queue-proc',
            'BUGCAPSULE_URL' => $url,
            'BUGCAPSULE_TRACES_SAMPLE_RATE' => '1',
            'BUGCAPSULE_CLOSE_TIMEOUT' => '0.3',
            'FIXTURE_QUEUE_DB' => $this->db,
        ];
    }

    /** @param array<string, string> $env */
    private function freshDb(array $env): void
    {
        $this->db = $this->p->dir . '/queue-' . bin2hex(random_bytes(3)) . '.sqlite';
        touch($this->db);
        $env['FIXTURE_QUEUE_DB'] = $this->db;
        $r = $this->p->artisan(['fixture:queue-migrate'], $env);
        self::assertSame(0, $r['exit'], $r['stdout'] . $r['stderr']);
    }

    /** @return array{jobs: int, failed: int} */
    private function rows(): array
    {
        $pdo = new \PDO('sqlite:' . $this->db);

        return [
            'jobs' => (int) $pdo->query('select count(*) from jobs')?->fetchColumn(),
            'failed' => (int) $pdo->query('select count(*) from failed_jobs')?->fetchColumn(),
        ];
    }

    /** @param list<string> $extra @return list<string> */
    private static function work(array $extra = []): array
    {
        return ['queue:work', 'database', '--stop-when-empty', '--sleep=0', ...$extra];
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
    private function attempts(int $min = 0): array
    {
        $deadline = microtime(true) + 5;
        do {
            $txs = array_values(array_filter($this->payloads('transaction', 0, 0.0), static fn (array $t): bool => $t['op'] === 'queue.process'));
            if (\count($txs) >= $min) {
                return $txs;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        return $txs;
    }

    public function testProducerAndWorkerProcessesShareTheTrace(): void
    {
        $recv = $this->p->receiver();
        $env = $this->env($recv);
        $this->freshDb($env);
        $env['FIXTURE_QUEUE_DB'] = $this->db;

        $produce = $this->p->artisan(['fixture:dispatch', 'ok', '--count=3', '--traced', '--secret=' . self::SECRET], $env);
        self::assertSame(0, $produce['exit'], $produce['stderr']);
        $fail = $this->p->artisan(['fixture:dispatch', 'fail', '--traced', '--secret=' . self::SECRET], $env);
        self::assertSame(0, $fail['exit']);
        $work = $this->p->artisan(self::work(), $env);
        self::assertSame(0, $work['exit'], $work['stdout'] . $work['stderr']);

        $attempts = $this->attempts(4);
        $producers = array_values(array_filter($this->payloads('transaction'), static fn (array $t): bool => $t['name'] === 'fixture.produce'));
        self::assertCount(2, $producers, $this->p->logs());
        self::assertCount(4, $attempts);
        $publish = [];
        foreach ($producers as $tx) {
            foreach ($tx['spans'] as $s) {
                if ($s['op'] === 'queue.publish') {
                    $publish[$s['spanId']] = $tx['traceId'];
                }
            }
        }
        self::assertCount(4, $publish);
        foreach ($attempts as $a) {
            self::assertArrayHasKey($a['parentSpanId'], $publish, 'the attempt\'s parent is a producer span');
            self::assertSame($publish[$a['parentSpanId']], $a['traceId']);
        }
        $outcomes = array_count_values(array_map(static fn (array $t): string => $t['tags']['queue.outcome'], $attempts));
        ksort($outcomes);
        self::assertSame(['dead_letter' => 1, 'ok' => 3], $outcomes);
        $events = $this->payloads('event');
        self::assertCount(1, $events);
        $failedAttempt = array_values(array_filter($attempts, static fn (array $t): bool => $t['tags']['queue.outcome'] === 'dead_letter'))[0];
        self::assertSame($failedAttempt['spanId'], $events[0]['contexts']['trace']['spanId']);
        self::assertSame(['jobs' => 0, 'failed' => 1], $this->rows());
        $raw = $this->p->receivedRaw();
        foreach ([self::SECRET, Routes::CANARY, 'proc-test-key-not-real'] as $needle) {
            self::assertStringNotContainsString($needle, $raw);
        }
    }

    public function testTwoConcurrentWorkersProcessEachAttemptOnce(): void
    {
        $recv = $this->p->receiver();
        $env = $this->env($recv);
        $this->freshDb($env);
        $env['FIXTURE_QUEUE_DB'] = $this->db;
        self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'ok', '--count=24', '--traced'], $env)['exit']);
        self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'fail', '--count=4', '--tries=2'], $env)['exit']);

        $a = $this->p->startArtisan(self::work(), $env);
        $b = $this->p->startArtisan(self::work(), $env);
        $ra = Processes::wait($a);
        $rb = Processes::wait($b);
        self::assertSame(0, $ra['exit'], $ra['stderr']);
        self::assertSame(0, $rb['exit'], $rb['stderr']);

        $attempts = $this->attempts(32);
        self::assertCount(32, $attempts, '24 ok + 4 jobs × 2 attempts, no duplicates');
        self::assertCount(32, array_unique(array_column($attempts, 'spanId')));
        $outcomes = array_count_values(array_map(static fn (array $t): string => $t['tags']['queue.outcome'], $attempts));
        ksort($outcomes);
        self::assertSame(['dead_letter' => 4, 'ok' => 24, 'retry' => 4], $outcomes);
        self::assertCount(8, $this->payloads('event'), 'one event per failed attempt');
        self::assertSame(['jobs' => 0, 'failed' => 4], $this->rows());
    }

    /** @return array{exit: int, signaled: bool, rows: array{jobs: int, failed: int}, seconds: float} */
    private function timeoutRun(bool $withPackage): array
    {
        $recv = $this->p->receiver();
        $env = $this->env($recv, $withPackage ? [] : ['FIXTURE_PROVIDER' => 'none']);
        $this->freshDb($env);
        $env['FIXTURE_QUEUE_DB'] = $this->db;
        self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'sleep', '--seconds=5', '--traced'], $env)['exit']);
        $r = Processes::wait($this->p->startArtisan(self::work(['--timeout=1']), $env), 20.0);

        return ['exit' => $r['exit'], 'signaled' => $r['signaled'], 'rows' => $this->rows(), 'seconds' => $r['seconds']];
    }

    public function testWorkerTimeoutKeepsLaravelsExitAndRowsAndRecordsTheAttempt(): void
    {
        $baseline = $this->timeoutRun(false);
        $this->p->clearReceived();
        $with = $this->timeoutRun(true);
        fwrite(STDERR, \sprintf("[queue timeout] baseline exit %d signaled %s %.2f s; with package exit %d signaled %s %.2f s\n", $baseline['exit'], var_export($baseline['signaled'], true), $baseline['seconds'], $with['exit'], var_export($with['signaled'], true), $with['seconds']));
        self::assertSame([$baseline['exit'], $baseline['signaled'], $baseline['rows']], [$with['exit'], $with['signaled'], $with['rows']]);
        self::assertSame(['jobs' => 0, 'failed' => 1], $with['rows'], 'failed on timeout (tries 1)');

        $attempts = $this->attempts(1);
        self::assertCount(1, $attempts, 'sent before the worker killed itself');
        self::assertSame('timeout', $attempts[0]['tags']['queue.outcome']);
        self::assertSame('deadline_exceeded', $attempts[0]['status']);
        self::assertLessThan($baseline['seconds'] + 1.5, $with['seconds']);
    }

    public function testSigtermLetsTheRunningJobFinishAndItIsSent(): void
    {
        $results = [];
        foreach ([false, true] as $withPackage) {
            $this->p->clearReceived();
            $recv = $this->p->receiver();
            $env = $this->env($recv, $withPackage ? [] : ['FIXTURE_PROVIDER' => 'none']);
            $this->freshDb($env);
            $env['FIXTURE_QUEUE_DB'] = $this->db;
            self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'sleep', '--seconds=2'], $env)['exit']);
            self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'ok'], $env)['exit']);
            $run = $this->p->startArtisan(['queue:work', 'database', '--sleep=0'], $env);
            // Wait until the worker reserved the 2 s job (its signal handlers
            // are installed before it pops jobs), then signal it mid-job.
            $pdo = new \PDO('sqlite:' . $this->db);
            $deadline = microtime(true) + 15;
            while ((int) $pdo->query('select count(*) from jobs where reserved_at is not null')?->fetchColumn() === 0 && microtime(true) < $deadline) {
                usleep(20_000);
            }
            $pdo = null;
            usleep(300_000);
            self::assertGreaterThan(0, $run['pid']);
            posix_kill($run['pid'], SIGTERM); // our own child, by its PID
            $r = Processes::wait($run, 20.0);
            $results[] = ['exit' => $r['exit'], 'signaled' => $r['signaled'], 'rows' => $this->rows()];
        }
        self::assertSame($results[0], $results[1], 'same exit code and rows as without the package');
        self::assertSame(1, $results[1]['rows']['jobs'], 'Laravel stops after the running job: the second job is left');
        $attempts = $this->attempts(1);
        self::assertCount(1, $attempts);
        self::assertSame('ok', $attempts[0]['tags']['queue.outcome']);
    }

    public function testExitInsideAJobIsSentAsCancelled(): void
    {
        $results = [];
        foreach ([false, true] as $withPackage) {
            $this->p->clearReceived();
            $recv = $this->p->receiver();
            $env = $this->env($recv, $withPackage ? [] : ['FIXTURE_PROVIDER' => 'none']);
            $this->freshDb($env);
            $env['FIXTURE_QUEUE_DB'] = $this->db;
            self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'exit', '--traced'], $env)['exit']);
            $r = $this->p->artisan(self::work(), $env);
            $results[] = ['exit' => $r['exit'], 'rows' => $this->rows()];
        }
        self::assertSame($results[0], $results[1], 'same exit code and rows as without the package');
        self::assertSame(7, $results[1]['exit']);
        $attempts = $this->attempts(1);
        self::assertCount(1, $attempts, 'sent by the core\'s shutdown hook');
        self::assertSame('cancelled', $attempts[0]['tags']['queue.outcome']);
        self::assertSame('cancelled', $attempts[0]['status']);
    }

    public function testOfflineReceiverKeepsExitCodesAndIsBounded(): void
    {
        $closed = 'http://127.0.0.1:' . Processes::freePort();
        $times = [];
        foreach ([false, true] as $withPackage) {
            $env = $this->env($closed, $withPackage ? [] : ['FIXTURE_PROVIDER' => 'none']);
            $this->freshDb($env);
            $env['FIXTURE_QUEUE_DB'] = $this->db;
            self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'fail', '--count=3', '--traced'], $env)['exit']);
            self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'ok', '--count=3', '--traced'], $env)['exit']);
            $r = $this->p->artisan(self::work(), $env);
            self::assertSame(0, $r['exit'], $r['stderr']);
            self::assertSame(['jobs' => 0, 'failed' => 3], $this->rows());
            $times[] = $r['seconds'];
        }
        fwrite(STDERR, \sprintf("[queue offline receiver] baseline %.2f s, with package %.2f s\n", $times[0], $times[1]));
        self::assertLessThan($times[0] + 3 * 0.3 + 1.5, $times[1]);
    }

    public function testDisabledPackageAddsNothing(): void
    {
        $recv = $this->p->receiver();
        $env = $this->env($recv, ['BUGCAPSULE_ENABLED' => 'false']);
        $this->freshDb($env);
        $env['FIXTURE_QUEUE_DB'] = $this->db;
        self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'fail', '--traced'], $env)['exit']);
        $pdo = new \PDO('sqlite:' . $this->db);
        $payload = json_decode((string) $pdo->query('select payload from jobs')?->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('bugcapsule', $payload);
        self::assertSame(0, $this->p->artisan(self::work(), $env)['exit']);
        usleep(300_000);
        self::assertSame([], $this->p->received(0, 0.0));
        self::assertSame(['jobs' => 0, 'failed' => 1], $this->rows());
    }
}

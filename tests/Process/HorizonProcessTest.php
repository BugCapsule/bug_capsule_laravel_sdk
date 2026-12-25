<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Process;

use BugCapsule\Laravel\Tests\Support\Processes;
use BugCapsule\Laravel\Tests\Support\Routes;
use PHPUnit\Framework\TestCase;

/**
 * Horizon in real processes with Laravel Horizon's provider loaded
 * (FIXTURE_HORIZON=1, APP_ENV=production, so Laravel dispatches
 * CommandStarting itself):
 *
 * - `horizon:work` workers on the shared SQLite file (database driver; no
 *   Redis server is needed for Horizon's worker command);
 * - the `horizon` master and `horizon:supervisor` commands against a
 *   closed loopback Redis port: they fail at start-up and Laravel reports
 *   the exception, which the package must not capture or send.
 *
 * Baselines run the same commands without the package
 * (FIXTURE_PROVIDER=none) and must give the same exit codes and rows.
 */
final class HorizonProcessTest extends TestCase
{
    private const SECRET = 'HZN-PROC-CANARY-5e02aa';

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
            'BUGCAPSULE_INGEST_KEY' => 'proc-test-key-not-real-0017',
            'BUGCAPSULE_SERVICE' => 'laravel-horizon-proc',
            'BUGCAPSULE_URL' => $url,
            'BUGCAPSULE_TRACES_SAMPLE_RATE' => '1',
            'BUGCAPSULE_CLOSE_TIMEOUT' => '0.3',
            'FIXTURE_HORIZON' => '1',
            'FIXTURE_REDIS_PORT' => (string) Processes::freePort(),
            'FIXTURE_QUEUE_DB' => $this->db,
        ];
    }

    /** @param array<string, string> $env @return array<string, string> */
    private function freshDb(array $env): array
    {
        $this->db = $this->p->dir . '/horizon-' . bin2hex(random_bytes(3)) . '.sqlite';
        touch($this->db);
        $env['FIXTURE_QUEUE_DB'] = $this->db;
        // Setup only: no command transaction for the migration (it would reach the receiver).
        $r = $this->p->artisan(['fixture:queue-migrate'], ['BUGCAPSULE_CONSOLE_ENABLED' => 'false'] + $env);
        self::assertSame(0, $r['exit'], $r['stdout'] . $r['stderr']);

        return $env;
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
        return ['horizon:work', 'database', '--name=default', '--supervisor=fixture-host:fixture-supervisor', '--stop-when-empty', '--sleep=0', ...$extra];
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

    /** @return array{exit: int, rows: array{jobs: int, failed: int}, stdout: string} */
    private function workerRun(bool $withPackage, string $url, array $extra = []): array
    {
        $env = $this->freshDb($this->env($url, ($withPackage ? [] : ['FIXTURE_PROVIDER' => 'none']) + $extra));
        self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'ok', '--count=2', '--traced', '--secret=' . self::SECRET], $env)['exit']);
        self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'fail', '--tries=2', '--traced', '--secret=' . self::SECRET], $env)['exit']);
        $r = $this->p->artisan(self::work(), $env);

        return ['exit' => $r['exit'], 'rows' => $this->rows(), 'stdout' => $r['stdout'] . $r['stderr']];
    }

    public function testHorizonWorkerMatchesTheBaselineAndIsTraced(): void
    {
        $recv = $this->p->receiver();
        $baseline = $this->workerRun(false, $recv);
        self::assertSame([], $this->p->received(0, 0.3), 'nothing without the package');
        $with = $this->workerRun(true, $recv);
        self::assertSame([$baseline['exit'], $baseline['rows']], [$with['exit'], $with['rows']], $with['stdout']);
        self::assertSame(['jobs' => 0, 'failed' => 1], $with['rows']);

        $attempts = $this->attempts(4);
        self::assertCount(4, $attempts, '2 ok + 1 job × 2 attempts, no duplicates: ' . $this->p->logs());
        self::assertCount(4, array_unique(array_column($attempts, 'spanId')));
        $outcomes = array_count_values(array_map(static fn (array $t): string => $t['tags']['queue.outcome'], $attempts));
        ksort($outcomes);
        self::assertSame(['dead_letter' => 1, 'ok' => 2, 'retry' => 1], $outcomes);
        $producers = array_values(array_filter($this->payloads('transaction'), static fn (array $t): bool => $t['name'] === 'fixture.produce'));
        $publish = [];
        foreach ($producers as $tx) {
            foreach ($tx['spans'] as $s) {
                if ($s['op'] === 'queue.publish') {
                    $publish[$s['spanId']] = $tx['traceId'];
                }
            }
        }
        foreach ($attempts as $a) {
            self::assertSame('horizon', $a['tags']['queue.runner'] ?? null, 'CommandStarting from Laravel itself');
            self::assertSame('laravel', $a['tags']['framework']);
            self::assertArrayHasKey($a['parentSpanId'], $publish);
        }
        $events = $this->payloads('event');
        self::assertCount(2, $events, 'one event per failed attempt');
        foreach ($events as $e) {
            self::assertSame('horizon', $e['tags']['queue.runner'] ?? null);
            self::assertSame('job', $e['exception']['values'][0]['mechanism']['type']);
        }
        $raw = $this->p->receivedRaw();
        foreach ([self::SECRET, Routes::CANARY, 'proc-test-key-not-real'] as $needle) {
            self::assertStringNotContainsString($needle, $raw);
        }
    }

    public function testTwoConcurrentHorizonWorkersProcessEachAttemptOnce(): void
    {
        $recv = $this->p->receiver();
        $env = $this->freshDb($this->env($recv));
        self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'ok', '--count=16', '--traced'], $env)['exit']);
        self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'fail', '--count=3', '--tries=2'], $env)['exit']);

        $a = $this->p->startArtisan(self::work(), $env);
        $b = $this->p->startArtisan(self::work(), $env);
        $ra = Processes::wait($a);
        $rb = Processes::wait($b);
        self::assertSame(0, $ra['exit'], $ra['stderr']);
        self::assertSame(0, $rb['exit'], $rb['stderr']);

        $attempts = $this->attempts(22);
        self::assertCount(22, $attempts, '16 ok + 3 jobs × 2 attempts, no duplicates');
        self::assertCount(22, array_unique(array_column($attempts, 'spanId')));
        foreach ($attempts as $t) {
            self::assertSame('horizon', $t['tags']['queue.runner'] ?? null);
        }
        self::assertCount(6, $this->payloads('event'), 'one event per failed attempt');
        self::assertSame(['jobs' => 0, 'failed' => 3], $this->rows());
    }

    public function testSigtermLetsTheRunningJobFinishAndItIsSent(): void
    {
        $results = [];
        foreach ([false, true] as $withPackage) {
            $this->p->clearReceived();
            $recv = $this->p->receiver();
            $env = $this->freshDb($this->env($recv, $withPackage ? [] : ['FIXTURE_PROVIDER' => 'none']));
            self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'sleep', '--seconds=2'], $env)['exit']);
            self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'ok'], $env)['exit']);
            // How a supervisor stops a worker (scaling down, horizon:terminate,
            // horizon:pause then terminate): SIGTERM to the horizon:work process.
            $run = $this->p->startArtisan(['horizon:work', 'database', '--name=default', '--supervisor=fixture-host:fixture-supervisor', '--sleep=0'], $env);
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
        self::assertSame(1, $results[1]['rows']['jobs'], 'the worker stops after the running job: the second job is left');
        $attempts = $this->attempts(1);
        self::assertCount(1, $attempts);
        self::assertSame('ok', $attempts[0]['tags']['queue.outcome']);
        self::assertSame('horizon', $attempts[0]['tags']['queue.runner']);
    }

    public function testWorkerTimeoutKeepsTheExitAndRowsAndRecordsTheAttempt(): void
    {
        $results = [];
        foreach ([false, true] as $withPackage) {
            $this->p->clearReceived();
            $recv = $this->p->receiver();
            $env = $this->freshDb($this->env($recv, $withPackage ? [] : ['FIXTURE_PROVIDER' => 'none']));
            self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'sleep', '--seconds=5', '--traced'], $env)['exit']);
            $r = Processes::wait($this->p->startArtisan(self::work(['--timeout=1']), $env), 20.0);
            $results[] = ['exit' => $r['exit'], 'signaled' => $r['signaled'], 'rows' => $this->rows(), 'seconds' => $r['seconds']];
        }
        fwrite(STDERR, \sprintf("[horizon timeout] baseline exit %d %.2f s; with package exit %d %.2f s\n", $results[0]['exit'], $results[0]['seconds'], $results[1]['exit'], $results[1]['seconds']));
        self::assertSame([$results[0]['exit'], $results[0]['signaled'], $results[0]['rows']], [$results[1]['exit'], $results[1]['signaled'], $results[1]['rows']]);
        $attempts = $this->attempts(1);
        self::assertCount(1, $attempts);
        self::assertSame('timeout', $attempts[0]['tags']['queue.outcome']);
        self::assertSame('horizon', $attempts[0]['tags']['queue.runner']);
        self::assertLessThan($results[0]['seconds'] + 1.5, $results[1]['seconds']);
    }

    public function testOfflineReceiverKeepsExitCodesAndIsBounded(): void
    {
        $closed = 'http://127.0.0.1:' . Processes::freePort();
        $times = [];
        foreach ([false, true] as $withPackage) {
            $env = $this->freshDb($this->env($closed, $withPackage ? [] : ['FIXTURE_PROVIDER' => 'none']));
            self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'fail', '--count=3', '--traced'], $env)['exit']);
            self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'ok', '--count=3', '--traced'], $env)['exit']);
            $r = $this->p->artisan(self::work(), $env);
            self::assertSame(0, $r['exit'], $r['stderr']);
            self::assertSame(['jobs' => 0, 'failed' => 3], $this->rows());
            $times[] = $r['seconds'];
        }
        fwrite(STDERR, \sprintf("[horizon offline receiver] baseline %.2f s, with package %.2f s\n", $times[0], $times[1]));
        self::assertLessThan($times[0] + 3 * 0.3 + 1.5, $times[1]);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function nonWorkerCommands(): iterable
    {
        yield 'master' => [['horizon']];
        yield 'supervisor' => [['horizon:supervisor', 'fixture-host:fixture-supervisor', 'redis', '--queue=default', '--workers-name=default', '--balance=off', '--max-processes=1']];
    }

    /** @param list<string> $command */
    #[\PHPUnit\Framework\Attributes\DataProvider('nonWorkerCommands')]
    public function testMasterAndSupervisorSendNothing(array $command): void
    {
        $recv = $this->p->receiver();
        $results = [];
        $out = [];
        foreach ([false, true] as $withPackage) {
            $env = $this->freshDb($this->env($recv, $withPackage ? [] : ['FIXTURE_PROVIDER' => 'none']));
            $r = Processes::wait($this->p->startArtisan($command, $env), 30.0);
            $results[] = ['exit' => $r['exit'], 'signaled' => $r['signaled']];
            $out[] = $r['stdout'] . $r['stderr'];
        }
        self::assertSame($results[0], $results[1], 'same exit as without the package');
        self::assertNotSame(0, $results[1]['exit'], 'Redis is unreachable: the command fails at start-up (' . implode(' | ', array_map(static fn (string $o): string => substr($o, 0, 300), $out)) . ')');
        usleep(300_000);
        self::assertSame([], $this->p->received(0, 0.0), 'the failure reported by Laravel is not captured');

        // Control: the same environment does send from an ordinary command.
        $env = $this->env($recv);
        $fail = $this->p->artisan(['fixture:fail'], $env);
        self::assertSame(1, $fail['exit']);
        self::assertCount(1, $this->payloads('event', 1));
    }

    /** @return iterable<string, array{string}> */
    public static function switchValues(): iterable
    {
        yield 'queue.horizon on' => ['true'];
        yield 'queue.horizon off' => ['false'];
    }

    /** A non-Horizon command that runs Artisan::call('horizon:work', ...) keeps its own role. */
    #[\PHPUnit\Framework\Attributes\DataProvider('switchValues')]
    public function testANonHorizonCommandThatRunsHorizonWorkKeepsItsRole(string $switch): void
    {
        $recv = $this->p->receiver();
        $results = [];
        foreach ([false, true] as $withPackage) {
            $env = $this->freshDb($this->env($recv, ($withPackage ? [] : ['FIXTURE_PROVIDER' => 'none']) + ['BUGCAPSULE_QUEUE_HORIZON' => $switch]));
            self::assertSame(0, $this->p->artisan(['fixture:dispatch', 'ok'], $env)['exit']);
            $r = $this->p->artisan(['fixture:drain-horizon'], $env);
            $results[] = ['exit' => $r['exit'], 'rows' => $this->rows()];
        }
        self::assertSame($results[0], $results[1], 'same exit and rows as without the package');
        self::assertSame(1, $results[1]['exit']);
        $events = $this->payloads('event', 1);
        self::assertCount(1, $events, 'the outer command\'s error is sent: ' . $this->p->logs());
        self::assertArrayNotHasKey('queue.runner', $events[0]['tags']);
        self::assertSame('console', $events[0]['exception']['values'][0]['mechanism']['data']['source']);
        foreach ($this->attempts(0) as $a) {
            self::assertArrayNotHasKey('queue.runner', $a['tags']);
        }
    }

    public function testHorizonOffSendsNothingFromWorkers(): void
    {
        $recv = $this->p->receiver();
        $baseline = $this->workerRun(false, $recv);
        $off = $this->workerRun(true, $recv, ['BUGCAPSULE_QUEUE_HORIZON' => 'false']);
        self::assertSame([$baseline['exit'], $baseline['rows']], [$off['exit'], $off['rows']]);
        // The producer (an ordinary artisan command) still traces.
        usleep(300_000);
        self::assertSame([], $this->attempts(0));
        self::assertSame([], $this->payloads('event', 0, 0.0));
        self::assertCount(2, array_filter($this->payloads('transaction', 0, 0.0), static fn (array $t): bool => $t['name'] === 'fixture.produce'));
    }

    public function testDisabledPackageAddsNothing(): void
    {
        $recv = $this->p->receiver();
        $off = $this->workerRun(true, $recv, ['BUGCAPSULE_ENABLED' => 'false']);
        self::assertSame(0, $off['exit']);
        self::assertSame(['jobs' => 0, 'failed' => 1], $off['rows']);
        usleep(300_000);
        self::assertSame([], $this->p->received(0, 0.0));
    }
}

<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Process;

use BugCapsule\Laravel\Tests\Support\Processes;
use BugCapsule\Laravel\Tests\Support\Routes;
use PHPUnit\Framework\TestCase;

/**
 * Child processes: the fixture Laravel app under PHP's built-in server
 * (cli-server SAPI, the stand-in for PHP-FPM, which is not in the toolchain)
 * and artisan-style console runs, sending over real HTTP to a loopback
 * receiver. Configuration comes only from BUGCAPSULE_* environment variables.
 */
final class WebAndConsoleProcessTest extends TestCase
{
    private Processes $p;

    protected function setUp(): void
    {
        $this->p = new Processes();
    }

    protected function tearDown(): void
    {
        $this->p->cleanup();
    }

    /** @return array<string, string> */
    private static function env(string $url, array $extra = []): array
    {
        return $extra + [
            'BUGCAPSULE_INGEST_KEY' => 'proc-test-key-not-real-0003',
            'BUGCAPSULE_SERVICE' => 'laravel-proc',
            'BUGCAPSULE_URL' => $url,
            'BUGCAPSULE_TRACES_SAMPLE_RATE' => '1',
            'BUGCAPSULE_CLOSE_TIMEOUT' => '0.3',
        ];
    }

    /** @return list<array{type: string, payload: array<string, mixed>}> */
    private static function items(array $envelopes, string $type): array
    {
        $out = [];
        foreach ($envelopes as $e) {
            foreach ($e['items'] as $item) {
                if ($item['type'] === $type) {
                    $out[] = $item;
                }
            }
        }

        return $out;
    }

    public function testWebSapiSuccessFailureAndCanariesOverRealHttp(): void
    {
        $recv = $this->p->receiver();
        $app = $this->p->app(self::env($recv));
        $c = Routes::CANARY;

        self::assertSame(200, Processes::request($app, 'GET', '/users/7')['status']);
        $boom = Processes::request($app, 'GET', '/boom');
        self::assertSame(500, $boom['status']);
        self::assertSame(404, Processes::request($app, 'GET', '/nothing/here')['status']);
        $canary = Processes::request($app, 'POST', '/canary?token=' . $c, [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Cookie' => 'session_secret=' . $c,
            'X-Api-Key' => $c,
            'Authorization' => 'Bearer ' . $c,
        ], 'password=' . $c);
        self::assertSame(500, $canary['status']);

        $envelopes = $this->p->received(6);
        $txs = array_map(static fn (array $i): array => $i['payload'], self::items($envelopes, 'transaction'));
        $names = array_column($txs, 'name');
        sort($names);
        self::assertSame(['GET /boom', 'GET /users/{id}', 'GET <unmatched>', 'POST /canary'], $names, $this->p->logs());
        self::assertCount(2, self::items($envelopes, 'event'));
        foreach ($txs as $tx) {
            self::assertSame('laravel', $tx['tags']['framework']);
        }
        $raw = $this->p->receivedRaw();
        foreach ([$c, 'proc-test-key-not-real-0003', 'Bearer', '/users/7', 'nothing/here'] as $needle) {
            self::assertStringNotContainsString($needle, $raw, 'leaked: ' . substr($needle, 0, 6));
        }
    }

    public function testWebSapiResponsesMatchTheBaselineWithoutThePackage(): void
    {
        $recv = $this->p->receiver();
        $with = $this->p->app(self::env($recv));
        $without = $this->p->app(self::env($recv, ['FIXTURE_PROVIDER' => 'none']));
        $disabled = $this->p->app(self::env($recv, ['BUGCAPSULE_ENABLED' => 'false']));

        foreach (['/ok', '/users/5', '/boom', '/abort/403', '/status500', '/missing'] as $path) {
            $strip = static function (array $r): array {
                unset($r['headers']['date'], $r['headers']['host'], $r['seconds']);

                return $r;
            };
            $a = $strip(Processes::request($with, 'GET', $path));
            $b = $strip(Processes::request($without, 'GET', $path));
            $d = $strip(Processes::request($disabled, 'GET', $path));
            self::assertSame($b, $a, $path . ' with the package');
            self::assertSame($b, $d, $path . ' disabled');
        }
        self::assertCount(1, self::items($this->p->received(6), 'event'), 'only the active app sent');
    }

    public function testTimeoutFatalStillEndsTheRequestTransactionOnce(): void
    {
        $recv = $this->p->receiver();
        $app = $this->p->app(self::env($recv));

        $r = Processes::request($app, 'GET', '/timeout');
        self::assertSame(500, $r['status']);

        $envelopes = $this->p->received(1);
        $txs = self::items($envelopes, 'transaction');
        self::assertCount(1, $txs, $this->p->logs());
        self::assertSame('GET /timeout', $txs[0]['payload']['name'], 'named at RouteMatched, before the fatal error');
        self::assertSame('internal_error', $txs[0]['payload']['status']);
        $events = self::items($envelopes, 'event');
        self::assertCount(1, $events);
        // Reported by Laravel's own shutdown handling (HandleExceptions), not
        // by the core's captureFatal (not enabled: it would report it twice).
        self::assertSame('Symfony\\Component\\ErrorHandler\\Error\\FatalError', $events[0]['payload']['exception']['values'][0]['type']);
        self::assertSame($txs[0]['payload']['traceId'], $events[0]['payload']['contexts']['trace']['traceId']);
        // Next request on the same server is unaffected.
        self::assertSame(200, Processes::request($app, 'GET', '/ok')['status']);
    }

    public function testClientThatDisconnectsDoesNotBreakAnythingAndIsRecordedOnce(): void
    {
        $recv = $this->p->receiver();
        $app = $this->p->app(self::env($recv));

        Processes::abandon($app, '/slow');
        usleep(600_000);
        self::assertSame(200, Processes::request($app, 'GET', '/ok')['status']);

        $txs = self::items($this->p->received(2), 'transaction');
        $names = array_column(array_column($txs, 'payload'), 'name');
        self::assertSame(1, \count(array_keys($names, 'GET /slow', true)), $this->p->logs());
        self::assertSame(1, \count(array_keys($names, 'GET /ok', true)));
    }

    public function testOfflineReceiverAddsAtMostTheCloseTimeout(): void
    {
        $closed = 'http://127.0.0.1:' . Processes::freePort(); // nothing listens there
        $app = $this->p->app(self::env($closed));
        $baseline = $this->p->app(self::env($closed, ['FIXTURE_PROVIDER' => 'none']));

        Processes::request($app, 'GET', '/ok'); // warm-up (autoload, first request)
        Processes::request($baseline, 'GET', '/ok');
        foreach (['/ok', '/boom'] as $path) {
            $a = Processes::request($app, 'GET', $path);
            $b = Processes::request($baseline, 'GET', $path);
            self::assertSame($b['status'], $a['status']);
            self::assertSame($b['body'], $a['body']);
            // close_timeout 0.3 s for the terminate flush (+ the shutdown flush,
            // which shares nothing left to send) plus a generous margin.
            self::assertLessThan($b['seconds'] + 1.5, $a['seconds'], $path);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function deadReceivers(): iterable
    {
        yield 'hanging' => ['hanging'];
        yield 'refused' => ['refused'];
    }

    /**
     * L10-consumer R1: a failing request waited about 2 x close_timeout
     * (terminate flush + shutdown flush). Now one close_timeout at most:
     * the package does not flush at terminate under a web SAPI, the core
     * SDK's shutdown hook sends once within close_timeout.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('deadReceivers')]
    public function testDeadReceiverAddsAtMostOneCloseTimeoutPerRequest(string $kind): void
    {
        $url = $kind === 'hanging' ? $this->p->hangingReceiver() : 'http://127.0.0.1:' . Processes::freePort();
        $env = self::env($url, ['BUGCAPSULE_CLOSE_TIMEOUT' => '0.5']);
        $app = $this->p->app($env);
        $baseline = $this->p->app($env + ['FIXTURE_PROVIDER' => 'none']);
        Processes::request($app, 'GET', '/ok');
        Processes::request($baseline, 'GET', '/ok');

        $extra = [];
        for ($i = 0; $i < 5; $i++) {
            $a = Processes::request($app, 'GET', '/boom');
            $b = Processes::request($baseline, 'GET', '/boom');
            self::assertSame(500, $a['status']);
            self::assertSame($b['body'], $a['body']);
            $extra[] = $a['seconds'] - $b['seconds'];
        }
        fwrite(STDERR, \sprintf("[%s receiver] extra seconds per failing request: %s\n", $kind, implode(', ', array_map(static fn (float $x): string => \sprintf('%.3f', $x), $extra))));
        // close_timeout 0.5 + 0.3 s scheduling margin (machine load 6-11); the
        // old behaviour measured ~0.6 (refused) and ~1.0 s (hanging).
        self::assertLessThan(0.8, max($extra), 'at most one close_timeout per request');
        if ($kind === 'hanging') {
            self::assertGreaterThan(0.35, min($extra), 'the flush really waited for the hanging receiver');
        }

        $base = $this->p->artisan(['fixture:fail'], $env + ['FIXTURE_PROVIDER' => 'none']);
        $run = $this->p->artisan(['fixture:fail'], $env);
        self::assertSame(1, $run['exit']);
        fwrite(STDERR, \sprintf("[%s receiver] artisan extra seconds: %.3f\n", $kind, $run['seconds'] - $base['seconds']));
        self::assertLessThan(0.8, $run['seconds'] - $base['seconds'], 'artisan: at most one close_timeout');
    }

    /** @return iterable<string, array{list<string>, int, int}> */
    public static function commands(): iterable
    {
        yield 'success' => [['fixture:ok'], 0, 0];
        yield 'exit 3' => [['fixture:exit3'], 3, 0];
        yield 'exception' => [['fixture:fail', '--token=' . Routes::CANARY], 1, 1];
    }

    /** @param list<string> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('commands')]
    public function testArtisanExitCodesAreKeptAndErrorsAreSent(array $args, int $exit, int $events): void
    {
        $recv = $this->p->receiver();

        $base = $this->p->artisan($args, self::env($recv, ['FIXTURE_PROVIDER' => 'none']));
        $run = $this->p->artisan($args, self::env($recv));

        self::assertSame($exit, $base['exit'], $base['stderr']);
        self::assertSame($exit, $run['exit'], $run['stderr']);
        self::assertSame($base['stdout'], $run['stdout']);
        $received = $events > 0 ? $this->p->received(1) : $this->p->received(0, 0.3);
        self::assertCount($events, self::items($received, 'event'));
        self::assertStringNotContainsString(Routes::CANARY, $this->p->receivedRaw());

        $closed = 'http://127.0.0.1:' . Processes::freePort();
        $offline = $this->p->artisan($args, self::env($closed));
        self::assertSame($exit, $offline['exit'], 'offline receiver: exit code kept');
        self::assertLessThan($run['seconds'] + 1.5, $offline['seconds']);
    }

    /** QA-B F1: the core is gone (uninstall of both packages): the provider stays off quietly. */
    public function testMissingCoreSdkIsSkippedQuietly(): void
    {
        $env = ['FIXTURE_MISSING_CORE' => '1', 'LOG_CHANNEL' => 'stderr'];
        $run = $this->p->artisan(['fixture:ok'], self::env('http://127.0.0.1:' . Processes::freePort(), $env));
        self::assertSame(0, $run['exit'], $run['stderr'] . $run['stdout']);
        self::assertSame('', $run['stderr']);
        self::assertStringNotContainsString('BugCapsule.php', $run['stdout']);
        self::assertStringNotContainsString('ERROR', $run['stdout']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function coreGuardModes(): iterable
    {
        yield 'core present' => ['normal', true];
        yield 'core file deleted' => ['missing-file', false];
        yield 'autoloader throws' => ['throwing', false];
    }

    /** QA-A r2 R2-3: coreAvailable() leaves the process's error handler as it found it, and prints nothing. */
    #[\PHPUnit\Framework\Attributes\DataProvider('coreGuardModes')]
    public function testCoreGuardRestoresTheErrorHandler(string $mode, bool $available): void
    {
        $proc = proc_open([Processes::php(), __DIR__ . '/../Support/core-guard.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, \dirname(__DIR__, 2), null);
        self::assertIsResource($proc);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $stderr);
        self::assertSame('', $stderr);
        self::assertSame(['mode' => $mode, 'coreAvailable' => $available, 'handlerRestored' => true, 'output' => '', 'lastError' => null], json_decode($stdout, true, 4, JSON_THROW_ON_ERROR));
    }
}

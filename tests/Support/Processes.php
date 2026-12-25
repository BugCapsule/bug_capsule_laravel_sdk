<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

/**
 * Child PHP processes for the process suite: php -S servers on 127.0.0.1
 * (the app and a loopback receiver) and artisan-style runs. Every process
 * started here is stopped here, by its own handle (never by pattern).
 */
final class Processes
{
    /** @var list<array{proc: resource, pipes: array<int, resource>}> */
    private array $servers = [];
    public readonly string $dir;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/bc-laravel-proc-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/recv', 0o700, true);
    }

    public static function php(): string
    {
        return PHP_BINARY;
    }

    public static function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($s === false) {
            throw new \RuntimeException('no free port');
        }
        $name = (string) stream_socket_get_name($s, false);
        fclose($s);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /** Starts the loopback receiver (on $port, or a free one; answers after $delayMs); returns its base URL. */
    public function receiver(?int $port = null, int $delayMs = 0): string
    {
        $port ??= self::freePort();
        $this->serve($port, __DIR__ . '/receiver.php', ['RECEIVER_DIR' => $this->dir . '/recv', 'RECEIVER_DELAY_MS' => (string) $delayMs]);

        return 'http://127.0.0.1:' . $port;
    }

    /** Starts a receiver that accepts TCP connections and never answers; returns its base URL. */
    public function hangingReceiver(): string
    {
        $port = self::freePort();
        $proc = proc_open([self::php(), __DIR__ . '/hang.php', (string) $port], [0 => ['pipe', 'r']], $pipes, \dirname(__DIR__, 2), self::env([]));
        if (!\is_resource($proc)) {
            throw new \RuntimeException('cannot start hanging receiver');
        }
        $this->servers[] = ['proc' => $proc, 'pipes' => $pipes];
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $s = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);
            if ($s !== false) {
                fclose($s);

                return 'http://127.0.0.1:' . $port;
            }
            usleep(50_000);
        }
        throw new \RuntimeException('hanging receiver did not start');
    }

    /**
     * Starts the fixture Laravel app under php -S; returns its base URL.
     * @param array<string, string> $env
     */
    public function app(array $env): string
    {
        $port = self::freePort();
        $this->serve($port, __DIR__ . '/app.php', $env);

        return 'http://127.0.0.1:' . $port;
    }

    /**
     * Runs `php app.php artisan ...`.
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{exit: int, stdout: string, stderr: string, seconds: float}
     */
    public function artisan(array $args, array $env): array
    {
        $start = hrtime(true);
        $proc = proc_open([self::php(), __DIR__ . '/app.php', 'artisan', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, \dirname(__DIR__, 2), self::env($env));
        if (!\is_resource($proc)) {
            throw new \RuntimeException('cannot start artisan');
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'seconds' => (hrtime(true) - $start) / 1e9];
    }

    /**
     * One HTTP/1.0 request over a plain socket.
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string, seconds: float}
     */
    public static function request(string $base, string $method, string $path, array $headers = [], string $body = ''): array
    {
        $start = hrtime(true);
        $u = parse_url($base);
        $s = stream_socket_client('tcp://' . ($u['host'] ?? '') . ':' . ($u['port'] ?? 0), $errno, $errstr, 5.0);
        if ($s === false) {
            throw new \RuntimeException('connect failed');
        }
        stream_set_timeout($s, 15);
        $lines = [$method . ' ' . $path . ' HTTP/1.0', 'Host: 127.0.0.1', 'Connection: close'];
        foreach ($headers as $k => $v) {
            $lines[] = $k . ': ' . $v;
        }
        if ($body !== '') {
            $lines[] = 'Content-Length: ' . \strlen($body);
        }
        fwrite($s, implode("\r\n", $lines) . "\r\n\r\n" . $body);
        $raw = (string) stream_get_contents($s);
        fclose($s);
        [$head, $content] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $headLines = explode("\r\n", $head);
        $status = (int) (explode(' ', (string) array_shift($headLines))[1] ?? 0);
        $out = [];
        foreach ($headLines as $line) {
            [$k, $v] = array_pad(explode(':', $line, 2), 2, '');
            $out[strtolower(trim($k))] = trim($v);
        }

        return ['status' => $status, 'headers' => $out, 'body' => $content, 'seconds' => (hrtime(true) - $start) / 1e9];
    }

    /** Sends a request and closes the connection at once (client gone). */
    public static function abandon(string $base, string $path): void
    {
        $u = parse_url($base);
        $s = stream_socket_client('tcp://' . ($u['host'] ?? '') . ':' . ($u['port'] ?? 0), $errno, $errstr, 5.0);
        if ($s === false) {
            throw new \RuntimeException('connect failed');
        }
        fwrite($s, 'GET ' . $path . " HTTP/1.0\r\nHost: 127.0.0.1\r\n\r\n");
        fclose($s);
    }

    /**
     * Envelopes the receiver stored, oldest first, waiting up to $wait seconds for $min of them.
     * @return list<array{items: list<array{type: string, payload: array<string, mixed>}>}>
     */
    public function received(int $min = 0, float $wait = 3.0): array
    {
        $deadline = microtime(true) + $wait;
        do {
            $files = glob($this->dir . '/recv/*.json') ?: [];
            if (\count($files) >= $min) {
                break;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);
        sort($files);
        $out = [];
        foreach ($files as $f) {
            $out[] = json_decode((string) file_get_contents($f), true, 64, JSON_THROW_ON_ERROR);
        }

        return $out;
    }

    /** Raw stored bodies, for canary searches. */
    public function receivedRaw(): string
    {
        $raw = '';
        foreach (glob($this->dir . '/recv/*.json') ?: [] as $f) {
            $raw .= file_get_contents($f) . "\n";
        }

        return $raw;
    }

    public function clearReceived(): void
    {
        foreach (glob($this->dir . '/recv/*.json') ?: [] as $f) {
            unlink($f);
        }
    }

    /** @param array<string, string> $env */
    private function serve(int $port, string $router, array $env): void
    {
        $log = $this->dir . '/server-' . $port . '.log';
        $proc = proc_open([self::php(), '-S', '127.0.0.1:' . $port, $router], [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, \dirname(__DIR__, 2), self::env($env));
        if (!\is_resource($proc)) {
            throw new \RuntimeException('cannot start php -S');
        }
        $this->servers[] = ['proc' => $proc, 'pipes' => $pipes];
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $s = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.2);
            if ($s !== false) {
                fclose($s);

                return;
            }
            usleep(50_000);
        }
        throw new \RuntimeException('php -S did not start on port ' . $port);
    }

    /**
     * A minimal environment: nothing BugCapsule-related is inherited from the shell.
     * @param array<string, string> $env
     * @return array<string, string>
     */
    private static function env(array $env): array
    {
        $base = ['PATH' => (string) getenv('PATH'), 'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'BUGCAPSULE_ENABLED' => 'true'];
        $autoload = getenv('BUGCAPSULE_LARAVEL_AUTOLOAD');
        if (\is_string($autoload) && $autoload !== '') {
            $base['BUGCAPSULE_LARAVEL_AUTOLOAD'] = $autoload;
        }
        if (\is_string(getenv('TMPDIR'))) {
            $base['TMPDIR'] = (string) getenv('TMPDIR');
        }

        return $env + $base;
    }

    public function stop(): void
    {
        foreach ($this->servers as $s) {
            foreach ($s['pipes'] as $p) {
                if (\is_resource($p)) {
                    fclose($p);
                }
            }
            proc_terminate($s['proc'], 15);
            proc_close($s['proc']);
        }
        $this->servers = [];
    }

    public function cleanup(): void
    {
        $this->stop();
        foreach (glob($this->dir . '/recv/*') ?: [] as $f) {
            unlink($f);
        }
        foreach (glob($this->dir . '/*.log') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir . '/recv');
        @rmdir($this->dir);
    }

    /** Server logs (php -S access lines), for failure messages. */
    public function logs(): string
    {
        $out = '';
        foreach (glob($this->dir . '/*.log') ?: [] as $f) {
            $out .= basename($f) . ":\n" . file_get_contents($f);
        }

        return $out;
    }
}

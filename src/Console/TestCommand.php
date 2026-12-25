<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Console;

use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Integration;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php artisan bugcapsule:test --local | --send`: sends exactly one
 * synthetic event (TestEvent, tag bugcapsule.test=true), only with one
 * explicit flag. --local refuses unless the client's endpoint is a loopback
 * address. Flushes within close_timeout, prints the event id and the
 * delivery result, then closes the package's client, so nothing is retried
 * at exit (a dead receiver costs one close_timeout). It runs only as the
 * process's own top-level command (`php artisan bugcapsule:test`, also as a
 * scheduled command, which schedule:run starts as a child process). Started
 * from code (Artisan::call(), Kernel::call(), $this->call(), a request, a
 * job, tinker, or a lifecycle hook after the command finished) it refuses:
 * closing the client there would end the running command's transaction and
 * lose the events that follow. Under APP_ENV=testing Laravel sends no command
 * events, so it cannot confirm a direct run and refuses with that reason.
 *
 * Exit: 0 accepted; 1 off, refused, dropped or not delivered; 2 usage.
 */
final class TestCommand extends Command
{
    public const USAGE = 2;
    public const REFUSED_NO_EVENTS = 'Refused: bugcapsule:test cannot confirm that it runs as its own command, because Laravel sent no command events (it sends none under APP_ENV=testing). Run it with another APP_ENV. Nothing was sent.';
    public const REFUSED_NESTED = 'Refused: bugcapsule:test runs only as its own command (php artisan bugcapsule:test --local|--send), not from code or from another command. Nothing was sent.';

    /** @var string */
    protected $signature = 'bugcapsule:test
        {--local : Send one test event, only when the configured URL is a loopback address}
        {--send : Send one test event to the configured URL}';

    /** @var string */
    protected $description = 'Send one synthetic BugCapsule test event (needs --local or --send)';

    public function handle(): int
    {
        $local = $this->option('local') === true;
        $send = $this->option('send') === true;
        if ($local === $send) {
            return $this->say([
                'Usage: php artisan bugcapsule:test --local | --send',
                '  --local  send one test event, only when the configured URL is a loopback address (127.0.0.0/8, ::1, localhost)',
                '  --send   send one test event to the configured URL',
                'Nothing was sent.',
            ], self::USAGE);
        }
        $where = RunningCommands::classify($this->laravel, $this->input);
        if ($where !== RunningCommands::TOP_LEVEL) {
            // This command closes the client when it is done; from code, inside
            // another command or after it (its lifecycle hooks) that would end
            // the running command's transaction and lose the events that follow.
            // Without command events a direct run cannot be told apart: refused too.
            return $this->say([$where === RunningCommands::NO_EVENTS ? self::REFUSED_NO_EVENTS : self::REFUSED_NESTED], self::FAILURE);
        }
        if (!BugCapsuleServiceProvider::coreAvailable() || !$this->laravel->bound(Integration::class)) {
            return $this->off('bugcapsule/sdk is not installed');
        }
        $integration = $this->laravel->make(Integration::class);
        if (!$integration->settings()->enabled) {
            return $this->off('the package is disabled');
        }
        $client = $integration->client();
        if ($client === null || !$client->isEnabled()) {
            return $this->off('the client is not active; run bugcapsule:doctor');
        }
        $endpoint = $client->options()->endpoint;
        if ($local && !self::isLoopbackEndpoint($endpoint)) {
            $described = $client->options()->defaultEndpoint ? 'default' : ($endpoint === null ? 'rejected' : 'custom (remote)');

            return $this->say(['Refused: --local sends only to a loopback URL (127.0.0.0/8, ::1, localhost); the configured URL is ' . $described . '. Nothing was sent.'], self::FAILURE);
        }

        $before = self::counters($client->diagnostics());
        $result = $client->captureException(new TestEvent(), [
            'tags' => ['bugcapsule.test' => 'true'],
            'mechanism' => ['type' => 'manual', 'handled' => true],
        ]);
        $lines = [];
        if ($result->eventId !== null) {
            $lines[] = 'Event ID: ' . $result->eventId;
        }
        if (!$result->queued) {
            $lines[] = 'Delivery: failed (dropped: ' . ($result->reason ?? 'unknown') . ')';
            $integration->close(0.0);

            return $this->say($lines, self::FAILURE);
        }
        $ok = $integration->flush();
        $after = self::counters($client->diagnostics());
        // Nothing is retried at exit: one close_timeout in total.
        $integration->close(0.0);
        if ($ok && $after['sent'] > $before['sent'] && $after['rejected'] === $before['rejected'] && $after['dropped'] === $before['dropped']) {
            $lines[] = 'Delivery: accepted';

            return $this->say($lines, self::SUCCESS);
        }
        $lines[] = 'Delivery: failed (' . self::failure($before, $after) . ')';

        return $this->say($lines, self::FAILURE);
    }

    /** True when the host of $endpoint is 127.0.0.0/8, localhost or ::1 (the core SDK's loopback hosts). */
    public static function isLoopbackEndpoint(?string $endpoint): bool
    {
        return Status::isLoopbackEndpoint($endpoint);
    }

    private function off(string $reason): int
    {
        return $this->say(['BugCapsule is off (' . $reason . '). Nothing was sent.'], self::FAILURE);
    }

    /** @param list<string> $lines */
    private function say(array $lines, int $exit): int
    {
        $this->output->writeln($lines, OutputInterface::OUTPUT_RAW);

        return $exit;
    }

    /**
     * Why the event was not accepted, from the core's counters (fixed
     * words only): rejected by the receiver, a transport drop reason of the
     * core (network, timeout, http_503, ...), or still queued for a retry.
     *
     * @param array{sent: int, rejected: int, dropped: int, reasons: array<string, int>} $before
     * @param array{sent: int, rejected: int, dropped: int, reasons: array<string, int>} $after
     */
    private static function failure(array $before, array $after): string
    {
        if ($after['rejected'] > $before['rejected']) {
            return 'rejected by the receiver';
        }
        foreach ($after['reasons'] as $key => $n) {
            if ($n > ($before['reasons'][$key] ?? 0) && str_starts_with($key, 'transport_')) {
                $reason = substr($key, 10);

                return 'not delivered: ' . (preg_match('/^[a-z0-9_]{1,40}$/D', $reason) === 1 ? $reason : 'other');
            }
        }
        if ($after['dropped'] > $before['dropped']) {
            return 'not delivered: dropped';
        }

        // Still queued (the transport asked for a retry, or close_timeout ran
        // out): this command closes the client instead of retrying.
        return 'not delivered: kept for a retry, which bugcapsule:test does not wait for';
    }

    /** @return array{sent: int, rejected: int, dropped: int, reasons: array<string, int>} */
    private static function counters(mixed $diagnostics): array
    {
        $c = \is_array($diagnostics) && \is_array($diagnostics['counters'] ?? null) ? $diagnostics['counters'] : [];
        $dropped = 0;
        $reasons = [];
        foreach (\is_array($c['dropped'] ?? null) ? $c['dropped'] : [] as $key => $n) {
            if (\is_int($n)) {
                $dropped += $n;
                $reasons[(string) $key] = $n;
            }
        }

        return ['sent' => \is_int($c['sent'] ?? null) ? $c['sent'] : 0, 'rejected' => \is_int($c['rejected'] ?? null) ? $c['rejected'] : 0, 'dropped' => $dropped, 'reasons' => $reasons];
    }
}

<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Console;

use BugCapsule\Client;
use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Integration;
use BugCapsule\Options;
use BugCapsule\Transport\NullTransport;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;

/**
 * The state shown by bugcapsule:doctor and the `about` section.
 * Only reads: it builds on Integration::diagnostics() (no key, URL or
 * payloads in there), never creates a client, never flushes or sends.
 * Values that could be secret or identifying (key, URL, service,
 * environment, release) are reduced to fixed states.
 */
final class Status
{
    /** Same hosts as the core SDK's loopback rule: 127.0.0.0/8, localhost, [::1]. */
    private const LOOPBACK = '/^(localhost|127(\.(25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)){3}|\[::1\]|::1)$/iD';

    public const DISABLED_NOTE = 'the package is disabled (bugcapsule.enabled, BUGCAPSULE_ENABLED); nothing is captured or sent';
    public const NO_CORE_NOTE = 'bugcapsule/sdk is not installed; the package is off';

    /**
     * @return array{
     *     status: 'healthy'|'off'|'problems', healthy: bool, enabled: bool, active: bool,
     *     clientSource: 'package'|'application'|'none', service: string, environment: string, release: string,
     *     ingestKey: 'set'|'not set'|'rejected', url: string,
     *     integrations: array{http: bool, reportExceptions: bool, queue: bool, console: bool},
     *     tracesSampleRate: float, queue: array{items: int, bytes: int},
     *     counters: array{captured: int, queued: int, sent: int, rejected: int, dropped: int},
     *     transport: array{kind: string, state: string}|null,
     *     warnings: list<string>, errors: list<string>, notes: list<string>,
     *     versions: array{php: string, laravel: string, package: string, sdk: string}
     * }
     */
    public static function collect(Container $app): array
    {
        $core = BugCapsuleServiceProvider::coreAvailable();
        $integration = $app->bound(Integration::class) ? $app->make(Integration::class) : null;
        $settings = $integration?->settings();
        $diag = $core ? $integration?->diagnostics() : null;
        $client = $core ? $integration?->client() : null;
        $enabled = $settings !== null && $settings->enabled;
        $active = $client !== null && $client->isEnabled();
        $clientDiag = \is_array($diag['client'] ?? null) ? $diag['client'] : [];

        $warnings = $settings !== null ? $settings->warnings : [];
        $errors = $diag !== null ? $diag['errors'] : [];
        $notes = $diag !== null ? $diag['notes'] : [];
        foreach (['warnings' => &$warnings, 'errors' => &$errors] as $k => &$list) {
            foreach (\is_array($clientDiag[$k] ?? null) ? $clientDiag[$k] : [] as $m) {
                if (\is_string($m) && !\in_array($m, $list, true)) {
                    $list[] = $m;
                }
            }
        }
        unset($list);
        if (!$core) {
            $notes[] = self::NO_CORE_NOTE;
        } elseif (!$enabled) {
            $notes[] = self::DISABLED_NOTE;
        }

        $options = $settings !== null ? $settings->coreOptions : [];
        // The source of the client in use; "none" when no client is active.
        $source = 'none';
        if ($active) {
            $source = $integration->clientSource() === 'application' ? 'application' : 'package';
        }
        if ($client !== null && $integration->clientSource() === 'application') {
            // The application's own client: its options, not config/bugcapsule.php.
            $o = $client->options();
            $presence = ['service' => $o->service, 'environment' => $o->environment, 'release' => $o->release];
            $key = isset($o->ingestKey) ? 'set' : 'not set';
            $url = $o->defaultEndpoint ? 'default' : ($o->endpoint === null ? 'rejected' : (self::isLoopbackEndpoint($o->endpoint) ? 'custom (loopback)' : 'custom (remote)'));
        } else {
            $presence = ['service' => $options['service'] ?? null, 'environment' => $options['environment'] ?? null, 'release' => $options['release'] ?? null];
            if ($client !== null && $presence['release'] !== null && $client->options()->release === null) {
                // The core dropped an invalid release (with a warning): not sent.
                $presence['release'] = false;
            }
            $key = self::keyState($options['ingestKey'] ?? null, $core);
            $url = self::urlState($options['url'] ?? null, $core);
        }

        $counters = \is_array($clientDiag['counters'] ?? null) ? $clientDiag['counters'] : [];
        $dropped = 0;
        foreach (\is_array($counters['dropped'] ?? null) ? $counters['dropped'] : [] as $n) {
            $dropped += \is_int($n) ? $n : 0;
        }
        $queue = \is_array($clientDiag['queue'] ?? null) ? $clientDiag['queue'] : [];
        $transport = \is_array($clientDiag['transport'] ?? null) ? $clientDiag['transport'] : null;
        $tracing = \is_array($clientDiag['tracing'] ?? null) ? $clientDiag['tracing'] : [];
        $rate = $tracing['sampleRate'] ?? 0;

        $healthy = $core && $enabled && $active && $errors === [];

        return [
            'status' => !$core || !$enabled ? 'off' : ($healthy ? 'healthy' : 'problems'),
            'healthy' => $healthy,
            'enabled' => $enabled,
            'active' => $active,
            'clientSource' => $source,
            'service' => self::presence($presence['service']),
            'environment' => self::presence($presence['environment']),
            'release' => $presence['release'] === false ? 'rejected' : self::presence($presence['release']),
            'ingestKey' => $key,
            'url' => $url,
            'integrations' => [
                'http' => (bool) ($diag['http'] ?? false),
                'reportExceptions' => (bool) ($diag['reportExceptions'] ?? false),
                'queue' => (bool) ($diag['queue'] ?? false),
                'console' => (bool) ($diag['console'] ?? false),
            ],
            'tracesSampleRate' => \is_int($rate) || \is_float($rate) ? (float) $rate : 0.0,
            'queue' => ['items' => self::int($queue['items'] ?? 0), 'bytes' => self::int($queue['bytes'] ?? 0)],
            'counters' => [
                'captured' => self::int($counters['captured'] ?? 0),
                'queued' => self::int($counters['queued'] ?? 0),
                'sent' => self::int($counters['sent'] ?? 0),
                'rejected' => self::int($counters['rejected'] ?? 0),
                'dropped' => $dropped,
            ],
            'transport' => $transport === null ? null : ['kind' => self::text($transport['kind'] ?? 'unknown'), 'state' => self::text($transport['state'] ?? 'unknown')],
            'warnings' => $warnings,
            'errors' => $errors,
            'notes' => $notes,
            'versions' => [
                'php' => \PHP_VERSION,
                'laravel' => $app instanceof Application ? $app->version() : 'unknown',
                'package' => self::installedVersion('bugcapsule/laravel'),
                'sdk' => $core ? Client::VERSION : 'not installed',
            ],
        ];
    }

    /**
     * Rows of the `about` section: fixed states only.
     * @return array<string, string>
     */
    public static function about(Container $app): array
    {
        try {
            $s = self::collect($app);
        } catch (\Throwable) {
            return ['Status' => 'unavailable'];
        }
        $onOff = static fn (bool $v): string => $v ? 'on' : 'off';

        return [
            'Enabled' => $s['enabled'] ? 'yes' : 'no',
            'Active' => $s['active'] ? 'yes' : 'no',
            'Client' => $s['clientSource'],
            'Ingest key' => $s['ingestKey'],
            'URL' => $s['url'],
            'HTTP requests' => $onOff($s['integrations']['http']),
            'Exceptions' => $onOff($s['integrations']['reportExceptions']),
            'Queue workers' => $onOff($s['integrations']['queue']),
            'Console commands' => $onOff($s['integrations']['console']),
            'Traces sample rate' => self::rate($s['tracesSampleRate']),
            'Version' => $s['versions']['package'],
        ];
    }

    /**
     * "set", "not set", or "rejected" by the core SDK's own key rule (never the value).
     * @return 'set'|'not set'|'rejected'
     */
    public static function keyState(mixed $key, bool $core = true): string
    {
        if ($key === null || $key === '') {
            return 'not set';
        }
        if (!\is_string($key)) {
            return 'rejected';
        }
        if (!$core) {
            return 'set';
        }
        try {
            $o = Options::resolve(['enabled' => true, 'ingestKey' => $key, 'service' => 'doctor', 'url' => 'http://127.0.0.1', 'transport' => new NullTransport()], []);
            foreach ($o->errors as $e) {
                if (str_starts_with($e, 'ingestKey')) {
                    return 'rejected';
                }
            }

            return 'set';
        } catch (\Throwable) {
            return 'rejected';
        }
    }

    /** "default", "custom (loopback)", "custom (remote)" or "rejected" (never the value). */
    public static function urlState(mixed $url, bool $core = true): string
    {
        if ($url === null || $url === '') {
            return 'default';
        }
        if (!\is_string($url)) {
            return 'rejected';
        }
        if ($core) {
            try {
                $endpoint = Options::endpointFor($url)['endpoint'];
            } catch (\Throwable) {
                $endpoint = null;
            }
            if ($endpoint === null) {
                return 'rejected';
            }
        } else {
            $endpoint = $url;
        }

        return self::isLoopbackEndpoint($endpoint) ? 'custom (loopback)' : 'custom (remote)';
    }

    /** True when the host of $endpoint is 127.0.0.0/8, localhost or ::1. */
    public static function isLoopbackEndpoint(?string $endpoint): bool
    {
        if ($endpoint === null || $endpoint === '') {
            return false;
        }
        $host = parse_url($endpoint, \PHP_URL_HOST);

        return \is_string($host) && preg_match(self::LOOPBACK, $host) === 1;
    }

    public static function rate(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.') ?: '0';
    }

    private static function presence(mixed $v): string
    {
        return \is_string($v) && $v !== '' ? 'set' : 'not set';
    }

    private static function int(mixed $v): int
    {
        return \is_int($v) ? $v : 0;
    }

    private static function text(mixed $v): string
    {
        return \is_string($v) && preg_match('/^[a-z_]{1,32}$/D', $v) === 1 ? $v : 'unknown';
    }

    private static function installedVersion(string $package): string
    {
        try {
            if (class_exists(\Composer\InstalledVersions::class) && \Composer\InstalledVersions::isInstalled($package)) {
                return \Composer\InstalledVersions::getPrettyVersion($package) ?? 'unknown';
            }
        } catch (\Throwable) {
            // fall through
        }

        return 'unknown';
    }
}

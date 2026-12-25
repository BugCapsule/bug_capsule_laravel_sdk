<?php

declare(strict_types=1);

namespace BugCapsule\Laravel;

/**
 * The `bugcapsule` config array, checked once. Never throws: invalid values
 * fall back to a safe default and are listed in $warnings (names only, never
 * values). Core options (key, service, url, ...) are passed on unchanged for
 * the core SDK to validate.
 */
final class Settings
{
    /** Same words as the core SDK's BUGCAPSULE_ENABLED. */
    private const OFF = ['0', 'false', 'off', 'no'];
    private const ON = ['1', 'true', 'on', 'yes'];
    private const MAX_TRUSTED_ROUTES = 100;

    /**
     * @param array<string, mixed> $coreOptions options for BugCapsule\Client (without transport and hooks)
     * @param list<string> $trustedTraceRoutes Request::is() patterns
     * @param ?string $beforeSend class name of an invokable hook
     * @param ?string $beforeSendTransaction class name of an invokable hook
     * @param list<string> $warnings problems that fell back to a default
     * @param list<string> $errors problems that keep the client off
     */
    private function __construct(
        public readonly bool $enabled,
        public readonly array $coreOptions,
        public readonly array $trustedTraceRoutes,
        public readonly bool $httpEnabled,
        public readonly bool $reportExceptions,
        public readonly bool $queueEnabled,
        public readonly ?string $beforeSend,
        public readonly ?string $beforeSendTransaction,
        public readonly array $warnings,
        public readonly array $errors,
    ) {
    }

    /** @param mixed $config the value of config('bugcapsule') */
    public static function fromConfig(mixed $config): self
    {
        $warnings = [];
        $errors = [];
        if (!\is_array($config)) {
            if ($config !== null) {
                $warnings[] = 'bugcapsule config must be an array; the package is off';
            }

            return new self(false, [], [], false, false, false, null, null, $warnings, []);
        }

        // Fails closed: an unrecognised value (e.g. "disabled") turns the package off.
        $enabled = self::flag($config['enabled'] ?? true, 'enabled', true, $warnings, false);

        $core = [
            'enabled' => $enabled,
            'ingestKey' => self::text($config['ingest_key'] ?? null),
            'service' => self::text($config['service'] ?? null),
            'environment' => self::text($config['environment'] ?? null),
            'release' => self::text($config['release'] ?? null),
            'url' => self::text($config['url'] ?? null),
            'tracesSampleRate' => self::number($config['traces_sample_rate'] ?? null),
            'closeTimeout' => self::number($config['close_timeout'] ?? null),
        ];
        $targets = $config['trace_propagation_targets'] ?? null;
        if (\is_string($targets)) {
            $targets = array_values(array_filter(array_map('trim', explode(',', $targets)), static fn (string $t): bool => $t !== ''));
        }
        if ($targets !== null && $targets !== []) {
            $core['tracePropagationTargets'] = $targets; // the core SDK checks every entry
        }
        $core = array_filter($core, static fn (mixed $v): bool => $v !== null);

        $routes = [];
        $rawRoutes = $config['trusted_trace_routes'] ?? [];
        if (\is_string($rawRoutes)) {
            // BUGCAPSULE_TRUSTED_TRACE_ROUTES="api/*,webhooks/*"; "" means none.
            $rawRoutes = array_values(array_filter(array_map('trim', explode(',', $rawRoutes)), static fn (string $p): bool => $p !== ''));
        }
        if (!\is_array($rawRoutes)) {
            $warnings[] = 'trusted_trace_routes must be a list of path patterns; no incoming trace is continued';
            $rawRoutes = [];
        }
        foreach ($rawRoutes as $i => $pattern) {
            if (!\is_string($pattern) || trim($pattern) === '' || \strlen($pattern) > 200 || preg_match('/[\x00-\x1f\x7f]/', $pattern) === 1) {
                $warnings[] = 'trusted_trace_routes[' . (\is_int($i) ? $i : '?') . '] must be a non-empty path pattern; ignored';
                continue;
            }
            if (\count($routes) >= self::MAX_TRUSTED_ROUTES) {
                $warnings[] = 'trusted_trace_routes has more than ' . self::MAX_TRUSTED_ROUTES . ' entries; the rest are ignored';
                break;
            }
            $routes[] = ltrim(trim($pattern), '/') === '' ? '/' : ltrim(trim($pattern), '/');
        }

        $http = $config['http'] ?? [];
        $httpEnabled = self::flag(\is_array($http) ? ($http['enabled'] ?? true) : $http, 'http.enabled', true, $warnings);

        return new self(
            $enabled,
            $core,
            array_values(array_unique($routes)),
            $httpEnabled,
            self::flag($config['report_exceptions'] ?? true, 'report_exceptions', true, $warnings),
            self::flag(\is_array($queue = $config['queue'] ?? []) ? ($queue['enabled'] ?? true) : $queue, 'queue.enabled', true, $warnings),
            self::hook($config['before_send'] ?? null, 'before_send', $errors),
            self::hook($config['before_send_transaction'] ?? null, 'before_send_transaction', $errors),
            $warnings,
            $errors,
        );
    }

    /** @param list<string> $warnings */
    private static function flag(mixed $v, string $name, bool $default, array &$warnings, ?bool $invalid = null): bool
    {
        if (\is_bool($v)) {
            return $v;
        }
        if (\is_int($v) && ($v === 0 || $v === 1)) {
            return $v === 1;
        }
        if (\is_string($v)) {
            $f = strtolower(trim($v));
            if ($f === '') {
                return $default; // an empty variable (BUGCAPSULE_ENABLED=) is "not set"
            }
            if (\in_array($f, self::OFF, true)) {
                return false;
            }
            if (\in_array($f, self::ON, true)) {
                return true;
            }
        }
        if ($v === null) {
            return $default;
        }
        $use = $invalid ?? $default;
        $warnings[] = $name . ' must be a boolean; using ' . ($use ? 'true' : 'false');

        return $use;
    }

    private static function text(mixed $v): mixed
    {
        // env() gives "" for an empty variable: treat it as not set. Anything
        // else goes to the core SDK, which rejects it without echoing it.
        return $v === '' ? null : $v;
    }

    private static function number(mixed $v): mixed
    {
        if (\is_string($v)) {
            $t = trim($v);
            if ($t === '') {
                return null;
            }

            return is_numeric($t) ? (float) $t : $v; // a non-numeric string is rejected (with a warning) by the core SDK
        }

        return $v;
    }

    /** @param list<string> $errors */
    private static function hook(mixed $v, string $name, array &$errors): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (\is_string($v) && preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $v) === 1) {
            return ltrim($v, '\\');
        }
        // A hook that cannot be used may be the user's scrubber: the client
        // stays off rather than sending without it.
        $errors[] = $name . ' must be a class name';

        return null;
    }
}

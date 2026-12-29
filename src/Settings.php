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
    public const MAX_DATABASE_MODELS = 200;
    public const DEFAULT_REPEAT_THRESHOLD = 5;
    public const MIN_REPEAT_THRESHOLD = 2;
    public const MAX_REPEAT_THRESHOLD = 1000;
    private const CLASS_NAME = '/^\\\\?[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';
    private const MODEL_LABEL = '/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/D';
    private const MAX_CONSOLE_EXCLUDE = 100;
    /** Long-running or interactive commands: no command transaction. */
    public const DEFAULT_CONSOLE_EXCLUDE = ['queue:work', 'queue:listen', 'horizon', 'horizon:*', 'octane:*', 'schedule:work', 'serve', 'tinker', 'pail', 'reverb:start'];

    /**
     * @param array<string, mixed> $coreOptions options for BugCapsule\Client (without transport and hooks)
     * @param list<string> $trustedTraceRoutes Request::is() patterns
     * @param ?string $beforeSend class name of an invokable hook
     * @param ?string $beforeSendTransaction class name of an invokable hook
     * @param list<string> $warnings problems that fell back to a default
     * @param list<string> $errors problems that keep the client off
     * @param array<string, string> $databaseModels model class => label (allow-list for db.model)
     * @param list<string> $consoleExclude command-name patterns without a transaction (bugcapsule:* is always excluded on top)
     */
    private function __construct(
        public readonly bool $enabled,
        public readonly array $coreOptions,
        public readonly array $trustedTraceRoutes,
        public readonly bool $httpEnabled,
        public readonly bool $reportExceptions,
        public readonly bool $queueEnabled,
        /** Octane integration (only used when the app runs under Laravel Octane). */
        public readonly bool $octaneEnabled,
        public readonly ?string $beforeSend,
        public readonly ?string $beforeSendTransaction,
        public readonly array $warnings,
        public readonly array $errors,
        public readonly bool $queueTracing = false,
        public readonly bool $queuePropagate = false,
        public readonly bool $queueHorizon = false,
        public readonly bool $databaseEnabled = false,
        public readonly array $databaseModels = [],
        public readonly int $databaseRepeatThreshold = self::DEFAULT_REPEAT_THRESHOLD,
        public readonly bool $consoleEnabled = true,
        public readonly array $consoleExclude = self::DEFAULT_CONSOLE_EXCLUDE,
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

            return new self(false, [], [], false, false, false, false, null, null, $warnings, []);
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

        $queue = $config['queue'] ?? [];
        $queueEnabled = self::flag(\is_array($queue) ? ($queue['enabled'] ?? true) : $queue, 'queue.enabled', true, $warnings);
        // queue.tracing: one transaction per job attempt; queue.propagate:
        // traceparent in the job payload and its continuation by workers.
        $queueTracing = self::flag(\is_array($queue) ? ($queue['tracing'] ?? true) : true, 'queue.tracing', true, $warnings);
        $queuePropagate = self::flag(\is_array($queue) ? ($queue['propagate'] ?? true) : true, 'queue.propagate', true, $warnings);
        // queue.horizon: Laravel Horizon support (horizon:work workers tagged
        // queue.runner=horizon). false: no Horizon process uses the package.
        $queueHorizon = self::flag(\is_array($queue) ? ($queue['horizon'] ?? true) : true, 'queue.horizon', true, $warnings);

        // Database spans: an unrecognised switch value turns them off (like `enabled`).
        $database = $config['database'] ?? [];
        if (!\is_array($database)) {
            $databaseEnabled = self::flag($database, 'database.enabled', true, $warnings, false);
            $database = [];
        } else {
            $databaseEnabled = self::flag($database['enabled'] ?? true, 'database.enabled', true, $warnings, false);
        }

        // Before the constructor call: they append to $warnings, which is passed by value.
        $databaseModels = self::models($database['models'] ?? [], $warnings);
        $databaseThreshold = self::threshold($database['repeat_threshold'] ?? null, $warnings);

        [$consoleEnabled, $consoleExclude] = self::console($config['console'] ?? null, $warnings);

        $http = $config['http'] ?? [];
        $httpEnabled = self::flag(\is_array($http) ? ($http['enabled'] ?? true) : $http, 'http.enabled', true, $warnings);

        return new self(
            $enabled,
            $core,
            array_values(array_unique($routes)),
            $httpEnabled,
            self::flag($config['report_exceptions'] ?? true, 'report_exceptions', true, $warnings),
            $queueEnabled,
            // BUGCAPSULE_OCTANE; a config file published before this key existed means "on".
            self::flag(\is_array($octane = $config['octane'] ?? []) ? ($octane['enabled'] ?? true) : $octane, 'octane.enabled', true, $warnings),
            self::hook($config['before_send'] ?? null, 'before_send', $errors),
            self::hook($config['before_send_transaction'] ?? null, 'before_send_transaction', $errors),
            $warnings,
            $errors,
            $queueTracing,
            $queuePropagate,
            $queueHorizon,
            $databaseEnabled,
            $databaseModels,
            $databaseThreshold,
            $consoleEnabled,
            $consoleExclude,
        );
    }

    /**
     * database.models: a list of Eloquent model class names (label = class
     * basename) and/or class => label. Bad entries are skipped with a warning
     * that names the position only.
     *
     * @param list<string> $warnings
     * @return array<string, string>
     */
    private static function models(mixed $raw, array &$warnings): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        if (!\is_array($raw)) {
            $warnings[] = 'database.models must be a list of model class names; no model names are recorded';

            return [];
        }
        $models = [];
        $i = -1;
        foreach ($raw as $key => $value) {
            $i++;
            [$class, $label] = \is_int($key) ? [$value, null] : [$key, $value];
            if (!\is_string($class) || \strlen($class) > 300 || preg_match(self::CLASS_NAME, $class) !== 1) {
                $warnings[] = 'database.models[' . $i . '] must be a model class name; ignored';
                continue;
            }
            $class = ltrim($class, '\\');
            if ($label === null) {
                $pos = strrpos($class, '\\');
                $label = $pos === false ? $class : substr($class, $pos + 1);
            }
            if (!\is_string($label) || preg_match(self::MODEL_LABEL, $label) !== 1) {
                $warnings[] = 'database.models[' . $i . '] label must match [A-Za-z][A-Za-z0-9_.-]{0,63}; ignored';
                continue;
            }
            if (\count($models) >= self::MAX_DATABASE_MODELS && !isset($models[$class])) {
                $warnings[] = 'database.models has more than ' . self::MAX_DATABASE_MODELS . ' entries; the rest are ignored';
                break;
            }
            $models[$class] = $label;
        }

        return $models;
    }

    /** @param list<string> $warnings */
    private static function threshold(mixed $v, array &$warnings): int
    {
        if ($v === null || $v === '') {
            return self::DEFAULT_REPEAT_THRESHOLD;
        }
        if (\is_string($v) && preg_match('/^\s*\d{1,9}\s*$/D', $v) === 1) {
            $v = (int) trim($v);
        }
        if (\is_int($v) && $v >= self::MIN_REPEAT_THRESHOLD && $v <= self::MAX_REPEAT_THRESHOLD) {
            return $v;
        }
        $warnings[] = 'database.repeat_threshold must be an integer from ' . self::MIN_REPEAT_THRESHOLD . ' to ' . self::MAX_REPEAT_THRESHOLD . '; using ' . self::DEFAULT_REPEAT_THRESHOLD;

        return self::DEFAULT_REPEAT_THRESHOLD;
    }

    /**
     * console.enabled and console.exclude. A missing exclude key
     * (a config published before it existed) means the default list.
     *
     * @param list<string> $warnings
     * @return array{bool, list<string>}
     */
    private static function console(mixed $console, array &$warnings): array
    {
        if ($console === null) {
            return [true, self::DEFAULT_CONSOLE_EXCLUDE];
        }
        if (!\is_array($console)) {
            $warnings[] = 'console must be an array; using the defaults';

            return [true, self::DEFAULT_CONSOLE_EXCLUDE];
        }
        $enabled = self::flag($console['enabled'] ?? true, 'console.enabled', true, $warnings);
        if (($console['exclude'] ?? self::DEFAULT_CONSOLE_EXCLUDE) === self::DEFAULT_CONSOLE_EXCLUDE) {
            return [$enabled, self::DEFAULT_CONSOLE_EXCLUDE];
        }
        $raw = $console['exclude'];
        if (\is_string($raw)) {
            $raw = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $p): bool => $p !== ''));
        }
        if (!\is_array($raw)) {
            $warnings[] = 'console.exclude must be a list of command-name patterns; using the default list';

            return [$enabled, self::DEFAULT_CONSOLE_EXCLUDE];
        }
        $patterns = [];
        foreach ($raw as $i => $pattern) {
            if (!\is_string($pattern) || preg_match('/^[A-Za-z0-9:._*-]{1,200}$/D', $pattern) !== 1) {
                $warnings[] = 'console.exclude[' . (\is_int($i) ? $i : '?') . '] must be a command-name pattern; ignored';
                continue;
            }
            if (\count($patterns) >= self::MAX_CONSOLE_EXCLUDE) {
                $warnings[] = 'console.exclude has more than ' . self::MAX_CONSOLE_EXCLUDE . ' entries; the rest are ignored';
                break;
            }
            $patterns[] = $pattern;
        }

        return [$enabled, array_values(array_unique($patterns))];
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

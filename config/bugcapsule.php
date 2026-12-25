<?php

declare(strict_types=1);

/*
 * BugCapsule for Laravel.
 *
 * Environment variables are read here and only here, so the values are kept
 * by `php artisan config:cache`. After caching, changing .env has no effect
 * until you run `php artisan config:cache` (or `config:clear`) again.
 *
 * Nothing here may be a closure: config:cache cannot store closures. Hooks
 * (before_send, before_send_transaction) are class names resolved from the
 * container.
 */
return [

    // false, 0, off or no turns the package off: no client, no middleware,
    // no exception hook, nothing is sent.
    'enabled' => env('BUGCAPSULE_ENABLED', true),

    // Required. Your project's ingest key (never an account or API token).
    'ingest_key' => env('BUGCAPSULE_INGEST_KEY'),

    // Required. Name of this service, [A-Za-z0-9_.-]{1,100}, e.g. "checkout".
    'service' => env('BUGCAPSULE_SERVICE'),

    // Default: the Laravel environment (APP_ENV).
    'environment' => env('BUGCAPSULE_ENVIRONMENT', env('APP_ENV', 'production')),

    // Optional, "<service>@<semver>[+<numeric build>]", e.g. "checkout@1.2.0+42".
    'release' => env('BUGCAPSULE_RELEASE'),

    // Optional ingest base URL. Default (null): https://api.bugcapsule.com.
    // Plain http is accepted only for loopback hosts (local receivers).
    'url' => env('BUGCAPSULE_URL'),

    // Share of request transactions that are sent, 0 to 1. Errors are always sent.
    'traces_sample_rate' => env('BUGCAPSULE_TRACES_SAMPLE_RATE', 0),

    // Seconds (0-2) the package may spend sending at the end of a request or
    // an artisan command, and at shutdown.
    'close_timeout' => env('BUGCAPSULE_CLOSE_TIMEOUT', 0.5),

    // Incoming traceparent is ignored (a new trace starts) except on these
    // request paths (Laravel Request::is() patterns, e.g. "api/*"; "*" means
    // every path, for an app reachable only through your own gateway).
    // Continuing a trace only links traces; it never grants access.
    // A list, or a comma-separated string such as "api/*,webhooks/*".
    'trusted_trace_routes' => env('BUGCAPSULE_TRUSTED_TRACE_ROUTES', ''),

    // Exact origins (scheme://host[:port]) that may receive traceparent on
    // outgoing requests made through the SDK's integrations. Default: none.
    'trace_propagation_targets' => [],

    // Class names (resolved from the container) of invokable hooks:
    // before_send: __invoke(array $event, BugCapsule\EventHint $hint): ?array
    // before_send_transaction: __invoke(array $transaction): ?array
    'before_send' => null,
    'before_send_transaction' => null,

    // One transaction per HTTP request (global middleware).
    'http' => [
        'enabled' => true,
    ],

    // `queue:work`: one isolated scope per job (Laravel's own report() of the
    // job's exception included), and a flush of at most close_timeout after
    // each job.
    'queue' => [
        'enabled' => true,
    ],

    // Report exceptions that reach Laravel's exception handler (honours
    // dontReport, shouldReport and report() callbacks that return false).
    'report_exceptions' => true,

];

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
    'fpm_lazy_client' => env('BUGCAPSULE_FPM_LAZY_CLIENT', false),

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

    // Share of transactions that are sent, 0 to 1: request transactions,
    // queue job attempts ("queue.process") and artisan commands ("cli").
    // Errors are always sent.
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
    // each job. See docs/queue.md.
    'queue' => [
        'enabled' => true,

        // One "queue.process" transaction per delivery attempt (job class
        // name, connection, queue, attempt, max tries, outcome). Sent only
        // when sampled (traces_sample_rate); errors keep its trace ids.
        'tracing' => env('BUGCAPSULE_QUEUE_TRACING', true),

        // Dispatching inside a trace adds the W3C traceparent (nothing else)
        // under the job payload key "bugcapsule", and workers continue that
        // trace. Continuing only links traces; it never grants access.
        'propagate' => env('BUGCAPSULE_QUEUE_PROPAGATE', true),

        // Laravel Horizon (only when laravel/horizon is installed): workers
        // (`horizon:work`) get everything above, tagged queue.runner=horizon.
        // The `horizon` master, `horizon:supervisor` and `horizon:listen`
        // processes run no jobs and never capture or send. false: no Horizon
        // process uses the package. See docs/horizon.md.
        'horizon' => env('BUGCAPSULE_QUEUE_HORIZON', true),
    ],

    // Database spans (query builder and Eloquent): one "db.sql.query" span
    // per query inside a sampled request, a queue job attempt
    // ("queue.process", with queue.tracing on) or a transaction/span the app
    // opened, with the database family, the SQL operation keyword and the
    // duration. Artisan command ("cli") transactions do not collect them.
    // Never SQL text, bindings, table names, connection details or model
    // attributes. Active only when traces_sample_rate > 0; otherwise, or
    // with enabled false, no database listener is registered at all.
    'database' => [
        'enabled' => env('BUGCAPSULE_DATABASE_ENABLED', true),

        // Eloquent models whose name may be recorded (db.model and the span
        // description, e.g. "SELECT Post"). Exact class names; a list entry
        // uses the class basename, or give a label: [Post::class => 'Post'].
        // Empty: no model names (and no stack inspection) at all.
        'models' => [],

        // N+1 indicator: a query shape that runs this many times (2-1000)
        // in one transaction gets db.repeat_count on its spans and the
        // transaction tags db.repeated_query_max / db.repeated_query_shapes.
        'repeat_threshold' => 5,
    ],

    // Artisan commands: one "cli" transaction per top-level command (name,
    // result, duration, exit code; never argv, options or environment), and
    // exceptions reported for a command linked to it. Long-running and
    // interactive commands are excluded ("*" matches any characters);
    // bugcapsule:* is always excluded. bugcapsule:doctor, bugcapsule:test
    // and the `about` section work whatever this says.
    'console' => [
        'enabled' => env('BUGCAPSULE_CONSOLE_ENABLED', true),
        'exclude' => [
            'queue:work', 'queue:listen', 'horizon', 'horizon:*', 'octane:*',
            'schedule:work', 'serve', 'tinker', 'pail', 'reverb:start',
        ],
    ],

    // Laravel Octane (RoadRunner, FrankenPHP, Swoole). Used only when the app
    // runs under Octane and laravel/octane is installed: every request, task
    // and tick starts from the worker's clean scope, leftovers of an aborted
    // request are reset, and events are sent after the server let go of the
    // operation (at most close_timeout; with an unreachable receiver at most
    // once per 10 s). false, 0, off or no: the generic behaviour instead.
    'octane' => [
        'enabled' => env('BUGCAPSULE_OCTANE', true),
    ],

    // Report exceptions that reach Laravel's exception handler (honours
    // dontReport, shouldReport and report() callbacks that return false).
    'report_exceptions' => true,

];

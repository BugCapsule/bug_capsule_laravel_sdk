<?php

// Octane check routes (docs/octane.md, "Minimal example"): add these to
// routes/web.php of a local test application served by
// `php artisan octane:start`, call them, then remove them.
// Synthetic data only. Never deploy the status route.

declare(strict_types=1);

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Integration;
use BugCapsule\Scope;
use Illuminate\Support\Facades\Route;

// The package's Octane status for this worker. Expected inside an Octane
// worker: "worker": true, "active": true, "operation": "request".
// diagnostics() never contains the ingest key or the URL.
Route::get('/bugcapsule-octane/status', function () {
    $d = app(Integration::class)->diagnostics();

    return response()->json($d['octane'] + ['flushOnTerminate' => $d['flushOnTerminate']]);
});

// An uncaught exception: 500 for the client, one event with
// mechanism.data.source "http", sent after the response while the worker
// keeps running. The message itself is never sent (the core sends
// "[filtered]").
Route::get('/bugcapsule-octane/boom', function () {
    throw new RuntimeException('synthetic octane demo error');
});

// A tag for this request only. The worker's scope is restored after the
// request, so the next request's events do not carry it.
Route::get('/bugcapsule-octane/tagged', function () {
    BugCapsule::configureScope(static function (Scope $scope): void {
        $scope->setTag('demo.step', 'tagged');
    });

    return response('tagged', 200);
});

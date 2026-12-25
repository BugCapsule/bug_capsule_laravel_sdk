<?php

// Quickstart routes: add these to routes/web.php of a test application,
// call them, then remove them. Synthetic data only.

declare(strict_types=1);

use BugCapsule\BugCapsule;
use BugCapsule\Scope;
use Illuminate\Support\Facades\Route;

// An uncaught exception: Laravel renders its 500 page, the package reports
// one event linked to the request's transaction. The message itself is
// never sent (the core sends "[filtered]").
Route::get('/bugcapsule-demo', function () {
    throw new RuntimeException('synthetic demo error');
});

// A tag for this request only. It is discarded when the request ends.
Route::get('/bugcapsule-demo/tagged/{id}', function (string $id) {
    BugCapsule::configureScope(static function (Scope $scope): void {
        $scope->setTag('demo.step', 'tagged');
    });

    throw new RuntimeException('synthetic tagged error');
});

// Captured by hand and handled: one event, the request still answers 200.
// Capturing the same exception object again (or report($e)) in this request
// does not add a second event.
Route::get('/bugcapsule-demo/handled', function () {
    try {
        throw new RuntimeException('synthetic handled error');
    } catch (RuntimeException $e) {
        BugCapsule::captureException($e);
        report($e); // counted once together with the line above
    }

    return response('handled', 200);
});

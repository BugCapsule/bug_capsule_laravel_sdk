<?php

declare(strict_types=1);

// Dedicated PHP-FPM master with both Composer packages in the same vendor directory.
// These declarations do not load Illuminate, boot Laravel or read configuration.
(static function (): void {
    require_once dirname(__DIR__, 2) . '/sdk/examples/preload.php';
    foreach (['FpmTimings', 'Integration', 'Settings', 'Http/TraceRequests', 'Database/QueryTracer',
        'Database/RepeatCounts', 'Queue/JobTracer', 'Octane/OctaneLifecycle'] as $name) {
        opcache_compile_file(dirname(__DIR__) . '/src/' . $name . '.php');
    }
})();

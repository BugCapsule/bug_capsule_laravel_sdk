<?php

declare(strict_types=1);

// Dedicated FPM master for a single Composer project. Never require
// vendor/autoload.php here: Composer files may run application code.
(static function (): void {
    require_once __DIR__ . '/preload.php';
    $base = \dirname(__DIR__, 3) . '/laravel/framework/src/Illuminate';
    if (!is_file($base . '/Support/ServiceProvider.php')) {
        return;
    }
    // Only declarations used by the provider. Trait names vary by Laravel version.
    foreach ([
        'Support/ServiceProvider',
        'Support/InteractsWithTime',
        'Support/Traits/ReadsClassAttributes',
        'Support/Queue/Concerns/ResolvesQueueRoutes',
        'Queue/Attributes/ReadsQueueAttributes',
        'Queue/Queue',
        'Database/Events/QueryExecuted',
    ] as $class) {
        $file = $base . '/' . $class . '.php';
        if (is_file($file)) {
            opcache_compile_file($file);
        }
    }
    opcache_compile_file(\dirname(__DIR__) . '/src/BugCapsuleServiceProvider.php');
})();

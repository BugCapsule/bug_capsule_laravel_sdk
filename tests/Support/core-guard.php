<?php

declare(strict_types=1);

/*
 * Child process for WebAndConsoleProcessTest (QA-A r2 R2-3, adapted from
 * qa-r2/A/scripts/core-guard.php): calls
 * BugCapsuleServiceProvider::coreAvailable() with a sentinel error handler
 * installed and prints JSON saying whether that handler was restored.
 *
 *   php tests/Support/core-guard.php normal|missing-file|throwing
 */

$autoload = getenv('BUGCAPSULE_LARAVEL_AUTOLOAD');
$loader = require is_string($autoload) && $autoload !== '' ? $autoload : __DIR__ . '/../../vendor/autoload.php';
$mode = $argv[1] ?? 'normal';
if ($mode === 'missing-file') {
    $loader->addClassMap(['BugCapsule\\BugCapsule' => __DIR__ . '/missing-core/BugCapsule.php']);
} elseif ($mode === 'throwing') {
    spl_autoload_register(static function (string $class): void {
        if ($class === 'BugCapsule\\BugCapsule') {
            throw new RuntimeException('autoload failure');
        }
    }, true, true);
}
$sentinel = static fn (): bool => false;
set_error_handler($sentinel);
error_reporting(E_ALL);
ob_start();
$available = BugCapsule\Laravel\BugCapsuleServiceProvider::coreAvailable();
$output = ob_get_clean();
$current = set_error_handler(null);
echo json_encode([
    'mode' => $mode,
    'coreAvailable' => $available,
    'handlerRestored' => $current === $sentinel,
    'output' => $output,
    'lastError' => error_get_last()['message'] ?? null,
]), "\n";

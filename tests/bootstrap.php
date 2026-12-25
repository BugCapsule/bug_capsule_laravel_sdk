<?php

declare(strict_types=1);

// BUGCAPSULE_LARAVEL_AUTOLOAD lets the version matrix (another vendor/ with a
// different Laravel major) run this same suite.
$autoload = getenv('BUGCAPSULE_LARAVEL_AUTOLOAD');
require is_string($autoload) && $autoload !== '' ? $autoload : __DIR__ . '/../vendor/autoload.php';

// No test may build a client that sends to the hosted API: a client that
// resolves to the default endpoint throws in its constructor (core test hook).
\BugCapsule\Client::guardDefaultEndpoint(static function (): never {
    throw new \LogicException('test client resolves to the hosted default endpoint (no-network guard)');
});

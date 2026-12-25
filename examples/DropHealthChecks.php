<?php

// Example before_send_transaction hook. Copy it to app/BugCapsule/ (namespace
// App\BugCapsule), then set it in the published config/bugcapsule.php:
//
//     'before_send_transaction' => App\BugCapsule\DropHealthChecks::class,
//
// Hooks are class names, not closures, so `php artisan config:cache` works.
// The class is resolved from the container when the package boots. If it
// cannot be resolved, the package stays off rather than sending without it.

declare(strict_types=1);

namespace App\BugCapsule;

final class DropHealthChecks
{
    /**
     * @param array<string, mixed> $transaction a scrubbed copy
     * @return array<string, mixed>|null null drops the transaction
     */
    public function __invoke(array $transaction): ?array
    {
        // Laravel's default health route is /up.
        if (($transaction['name'] ?? '') === 'GET /up') {
            return null;
        }

        return $transaction;
    }
}

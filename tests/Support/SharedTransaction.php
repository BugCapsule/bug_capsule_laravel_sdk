<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use BugCapsule\BugCapsule;
use BugCapsule\Tracing\Transaction;

/**
 * One app-owned transaction kept open across several jobs or requests (as
 * a long-lived batch/report transaction would be). Neither its finish()
 * nor the queue driver's own DB transactions clean up per-scope state:
 * only the package's request/job boundary reset does.
 */
final class SharedTransaction
{
    public static ?Transaction $tx = null;

    public static function get(): Transaction
    {
        return self::$tx ??= BugCapsule::startTransaction(['name' => 'shared batch', 'op' => 'task']);
    }

    /** @param callable(): mixed $callback */
    public static function run(callable $callback): mixed
    {
        return BugCapsule::withActiveSpan(self::get(), $callback);
    }

    public static function finish(): void
    {
        self::$tx?->finish();
        self::$tx = null;
    }
}

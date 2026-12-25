<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Tests\Support\Models\Author;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Fixture job: optionally a caught failing query, then $repeats queries of
 * the same shape, optionally a caught failing query last; inside its own BugCapsule transaction when $ownTransaction
 * (as an app or a later queue integration would open one), or inside the
 * SharedTransaction kept across jobs ($shared); $leaveDbTransactionOpen
 * starts a DB transaction the job never ends.
 */
final class DbJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public string $name, public int $repeats, public bool $failCaught = false, public bool $ownTransaction = true, public bool $failLast = false, public bool $shared = false, public bool $leaveDbTransactionOpen = false)
    {
    }

    public function handle(): void
    {
        $run = function (): void {
            if ($this->leaveDbTransactionOpen) {
                DB::beginTransaction(); // never committed or rolled back by the job
            }
            if ($this->failCaught) {
                try {
                    DB::select('select * from bc_missing_table where v = ?', [DatabaseRoutes::BINDING_CANARY]);
                } catch (QueryException) {
                    // handled by the job
                }
            }
            for ($i = 0; $i < $this->repeats; $i++) {
                Author::query()->whereKey(1)->first();
            }
            if ($this->failLast) {
                try {
                    DB::select('select * from bc_missing_table');
                } catch (QueryException) {
                    // handled by the job; nothing runs on the connection afterwards
                }
            }
        };
        if ($this->shared) {
            SharedTransaction::run($run);
        } elseif ($this->ownTransaction) {
            BugCapsule::startTransaction(['name' => 'job ' . $this->name, 'op' => 'queue.process'], $run);
        } else {
            $run();
        }
    }
}

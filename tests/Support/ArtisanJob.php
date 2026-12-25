<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;

/** Fixture job that runs an artisan command (Artisan::call from a queue job). */
final class ArtisanJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /** Exit code of the last handle() in this process. */
    public static ?int $lastExit = null;

    public function __construct(public string $command = 'fixture:ok')
    {
    }

    public function handle(): void
    {
        self::$lastExit = Artisan::call($this->command);
    }
}

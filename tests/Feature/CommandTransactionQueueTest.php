<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\ArtisanJob;
use BugCapsule\Laravel\Tests\Support\ConsoleFixtures;
use BugCapsule\Laravel\Tests\Support\QueueTestCase;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;

/** Artisan::call from a queue job never opens a console transaction (queue:work excluded by default). */
class CommandTransactionQueueTest extends QueueTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app->booted(function ($app): void {
            $app->make(ConsoleKernel::class)->rerouteSymfonyCommandEvents();
            ConsoleFixtures::defineBase();
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        // The test database is migrated through artisan (`migrate` is a
        // command transaction too): start from an empty transport.
        $this->app->make(Integration::class)->flush(0.5);
        $this->memory->reset();
    }

    public function testArtisanCallInsideAJobIsNotATransaction(): void
    {
        ArtisanJob::dispatch();
        self::assertSame(0, $this->work());
        $this->app->make(Integration::class)->flush(0.5);
        self::assertSame($this->expectedNames(), $this->cliNames());
        // The job's Artisan::call('fixture:ok') is neither a transaction nor
        // a span of the worker's transaction.
        foreach ($this->transactions() as $tx) {
            foreach ($tx['spans'] as $span) {
                self::assertNotSame('fixture:ok', $span['description'] ?? null);
            }
        }
    }

    /** @return list<string> */
    protected function expectedNames(): array
    {
        return []; // queue:work is excluded by default
    }

    /** @return list<string> */
    private function cliNames(): array
    {
        $names = [];
        foreach ($this->transactions() as $tx) {
            if ($tx['op'] === 'cli') {
                $names[] = $tx['name'];
            }
        }

        return $names;
    }
}

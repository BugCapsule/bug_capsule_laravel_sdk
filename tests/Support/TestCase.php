<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Transport\InMemoryTransport;
use BugCapsule\Transport\TransportInterface;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Real Laravel application (orchestra/testbench) with the package provider
 * and an in-memory transport. Nothing leaves the process: the URL is a
 * loopback discard port and the transport is injected.
 */
abstract class TestCase extends Orchestra
{
    public const KEY = 'test-ingest-key-not-real-0001';

    protected InMemoryTransport $memory;

    /** @var array<string, mixed> overrides applied to the bugcapsule config */
    protected array $bugcapsule = [];

    protected bool $bindMemoryTransport = true;

    protected function setUp(): void
    {
        $this->memory = new InMemoryTransport();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        BugCapsule::close(0.0);
    }

    protected function getPackageProviders($app): array
    {
        return [BugCapsuleServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('bugcapsule', array_replace(
            require __DIR__ . '/../../config/bugcapsule.php',
            [
                'enabled' => true,
                'ingest_key' => self::KEY,
                'service' => 'laravel-fixture',
                'environment' => 'testing',
                'url' => 'http://127.0.0.1:9',
                'traces_sample_rate' => 1.0,
                'close_timeout' => 0.2,
            ],
            $this->bugcapsule,
        ));
        if ($this->bindMemoryTransport) {
            $app->instance(TransportInterface::class, $this->memory);
        }
    }

    protected function defineRoutes($router): void
    {
        Routes::define($router);
    }

    /** @return list<array<string, mixed>> */
    protected function events(): array
    {
        return $this->memory->events();
    }

    /** @return list<array<string, mixed>> */
    protected function transactions(): array
    {
        $out = [];
        foreach ($this->memory->envelopes() as $e) {
            foreach ($e['items'] as $item) {
                if ($item['type'] === 'transaction') {
                    $out[] = $item['payload'];
                }
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    protected function onlyTransaction(): array
    {
        $txs = $this->transactions();
        self::assertCount(1, $txs, 'exactly one transaction');

        return $txs[0];
    }
}

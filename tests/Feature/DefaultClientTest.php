<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\TestCase;
use BugCapsule\Transport\InMemoryTransport;

/**
 * An application that called BugCapsule::init() itself keeps its client:
 * the package neither replaces nor closes it, and uses it.
 */
final class DefaultClientTest extends TestCase
{
    private InMemoryTransport $appTransport;
    private bool $appInitFirst = false;
    private bool $appDisabled = false;

    protected function setUp(): void
    {
        $this->appTransport = new InMemoryTransport();
        parent::setUp();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        if ($this->appInitFirst) {
            // e.g. bootstrap/app.php or a provider registered before the package
            BugCapsule::init($this->appOptions(), []);
        }
    }

    /** @return array<string, mixed> */
    private function appOptions(): array
    {
        return ['enabled' => !$this->appDisabled, 'ingestKey' => 'app-own-key-not-real-0006', 'service' => 'app-own', 'url' => 'http://127.0.0.1:9', 'transport' => $this->appTransport, 'tracesSampleRate' => 1.0];
    }

    public function testClientCreatedBeforeTheProviderBootsIsKeptAndUsed(): void
    {
        $this->appInitFirst = true;
        BugCapsule::close(0.0);
        $this->refreshApplication();
        $appClient = BugCapsule::client();
        self::assertNotNull($appClient);
        self::assertSame('app-own', $appClient->options()->service);

        $integration = $this->app->make(Integration::class);
        self::assertSame($appClient, $integration->client());
        self::assertSame('application', $integration->clientSource());
        self::assertStringContainsString('the package uses it unchanged', implode(' ', $integration->diagnostics()['notes']));

        $this->get('/boom')->assertStatus(500);
        $appClient->flush(0.2);
        self::assertCount(1, $this->appTransport->events());
        self::assertSame('app-own', $this->appTransport->events()[0]['tags']['service.name']);
        self::assertArrayNotHasKey('framework', $this->appTransport->events()[0]['tags'], 'the app\'s base scope is not modified');
        self::assertSame(0, $this->memory->sendCount(), 'no second (package) client');

        self::assertTrue($integration->close(0.2));
        self::assertTrue($appClient->isEnabled(), 'Integration::close() lets the app\'s client go without closing it');
        self::assertSame($appClient, BugCapsule::client());
        self::assertSame(0, $this->appTransport->closeCount());
    }

    public function testClientCreatedAfterBootReplacesOursAndIsUsed(): void
    {
        $integration = $this->app->make(Integration::class);
        $ours = $integration->client();
        self::assertNotNull($ours);
        self::assertSame('package', $integration->clientSource());

        // e.g. AppServiceProvider::boot() calling BugCapsule::init() with other options
        $appClient = BugCapsule::init($this->appOptions(), []);
        self::assertFalse($ours->isEnabled(), 'the core closed our client, as BugCapsule::init() documents');

        $this->get('/boom')->assertStatus(500);
        $appClient->flush(0.2);
        self::assertSame($appClient, $integration->client());
        self::assertSame('application', $integration->clientSource());
        self::assertCount(1, $this->appTransport->events(), 'exactly one event, through the app\'s client');
        self::assertSame([], $this->events());
    }

    public function testAClosedApplicationClientIsNotAdopted(): void
    {
        $this->appInitFirst = true;
        BugCapsule::close(0.0);
        $this->refreshApplication();
        BugCapsule::close(0.0); // the app closes its own client later

        $integration = $this->app->make(Integration::class);
        self::assertFalse($integration->isActive());
        $this->get('/boom')->assertStatus(500);
        self::assertSame(0, $this->memory->sendCount());
        self::assertSame(0, $this->appTransport->sendCount() - 0, 'nothing sent after the app closed it');
    }

    /** QA-A F6: BugCapsule::init(['enabled' => false]) before boot is the app's decision. */
    public function testADisabledApplicationClientIsRespected(): void
    {
        $this->appInitFirst = true;
        $this->appDisabled = true;
        BugCapsule::close(0.0);
        $this->refreshApplication();
        $appClient = BugCapsule::client();
        self::assertNotNull($appClient);
        self::assertFalse($appClient->isEnabled());

        $integration = $this->app->make(Integration::class);
        self::assertSame('application', $integration->clientSource());
        self::assertFalse($integration->isActive());
        self::assertSame($appClient, BugCapsule::client(), 'not replaced by a package client');
        self::assertStringContainsString('the package uses it unchanged', implode(' ', $integration->diagnostics()['notes']));

        BugCapsule::captureMessage('from app code');
        $this->get('/boom')->assertStatus(500);
        $this->get('/ok')->assertOk();
        $integration->flush(0.2);
        self::assertSame(0, $this->memory->sendCount(), 'nothing through the package');
        self::assertSame(0, $this->appTransport->sendCount(), 'nothing through the disabled app client');
    }
}

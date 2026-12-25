<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\DatabaseRoutes;
use BugCapsule\Laravel\Tests\Support\DatabaseTestCase;
use BugCapsule\Transport\InMemoryTransport;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Registration of the database integration: only when active, enabled and
 * sampled; once per application however often the provider boots; once
 * per connection object; inert after close().
 */
final class DatabaseLifecycleTest extends DatabaseTestCase
{
    private const EVENTS = [
        'Illuminate\\Database\\Events\\QueryExecuted',
        'Illuminate\\Database\\Events\\ConnectionEstablished',
        'Illuminate\\Database\\Events\\TransactionBeginning',
        'Illuminate\\Database\\Events\\TransactionCommitted',
        'Illuminate\\Database\\Events\\TransactionRolledBack',
    ];

    private bool $appInitFirst = false;
    private float $appRate = 1.0;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        if ($this->appInitFirst) {
            BugCapsule::init(['ingestKey' => 'app-own-key-not-real-0020', 'service' => 'app-own', 'url' => 'http://127.0.0.1:9', 'transport' => new InMemoryTransport(), 'tracesSampleRate' => $this->appRate], []);
        }
    }

    /** @return array<string, int> raw listener count per database event */
    private function listenerCounts(): array
    {
        $raw = $this->app['events']->getRawListeners();
        $out = [];
        foreach (self::EVENTS as $event) {
            $out[$event] = \count($raw[$event] ?? []);
        }

        return $out;
    }

    private static function beforeExecuting(Connection $connection): int
    {
        return \count((new \ReflectionProperty(Connection::class, 'beforeExecutingCallbacks'))->getValue($connection));
    }

    /** @param array<string, mixed> $config */
    private function reboot(array $config, bool $withProvider = true): void
    {
        BugCapsule::close(0.0);
        $this->bugcapsule = $config;
        $this->withProvider = $withProvider;
        $this->refreshApplication();
        DatabaseRoutes::createSchema();
        DatabaseRoutes::seed();
    }

    public function testActiveIntegrationRegistersEachHookOnceEvenWhenBootedAgain(): void
    {
        $this->app->register(BugCapsuleServiceProvider::class, true);
        $this->app->register(new BugCapsuleServiceProvider($this->app), true);
        (new BugCapsuleServiceProvider($this->app))->boot();

        self::assertSame(array_fill_keys(self::EVENTS, 1), $this->listenerCounts());
        self::assertSame(1, self::beforeExecuting(DB::connection()));
        $this->get('/db/eager')->assertOk();
        self::assertCount(2, self::spans($this->onlyTransaction()), 'one span per query, not three');
        $d = $this->app->make(Integration::class)->diagnostics()['database'];
        self::assertTrue($d['registered']);
        self::assertTrue($d['active']);
        self::assertNull($d['reason']);
    }

    public function testEveryConnectionObjectIsHookedOnce(): void
    {
        $tracer = $this->app->make(Integration::class)->database();
        self::assertNotNull($tracer);
        $first = DB::connection();
        $tracer->attach($first);
        $tracer->attach($first);
        self::assertSame(1, self::beforeExecuting($first));

        DB::reconnect(); // same object, new PDO, ConnectionEstablished again
        self::assertSame($first, DB::connection());
        self::assertSame(1, self::beforeExecuting($first));

        DB::purge();
        $second = DB::connection();
        self::assertNotSame($first, $second);
        self::assertSame(1, self::beforeExecuting($second), 'a new connection object is hooked on ConnectionEstablished');

        $this->app['config']->set('database.connections.side', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $side = DB::connection('side');
        self::assertSame(1, self::beforeExecuting($side));

        $this->get('/db/eager')->assertOk();
        self::assertCount(2, self::spans($this->onlyTransaction()));
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string, 2: ?string}> */
    public static function disabledConfigs(): iterable
    {
        yield 'database.enabled false' => [['database' => ['enabled' => false]], 'database.enabled is false', null];
        yield 'database.enabled "off"' => [['database' => ['enabled' => 'off']], 'database.enabled is false', null];
        yield 'database.enabled unrecognised fails closed' => [['database' => ['enabled' => 'nope']], 'database.enabled is false', 'database.enabled must be a boolean; using false'];
        yield 'database false' => [['database' => false], 'database.enabled is false', null];
        yield 'traces_sample_rate 0' => [['traces_sample_rate' => 0], 'traces_sample_rate is 0', null];
        yield 'traces_sample_rate empty (default 0)' => [['traces_sample_rate' => ''], 'traces_sample_rate is 0', null];
        yield 'package disabled' => [['enabled' => false], 'package inactive', null];
        yield 'client rejected by the core (no key)' => [['ingest_key' => null], 'package inactive', null];
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('disabledConfigs')]
    public function testDisabledPathsRegisterNoListenerAtAll(array $config, string $reason, ?string $warning): void
    {
        $this->reboot([], false);
        $baseline = $this->listenerCounts();
        self::assertSame(0, self::beforeExecuting(DB::connection()));

        $this->reboot($config);
        self::assertSame($baseline, $this->listenerCounts(), 'no database listener beyond an app without the package');
        self::assertSame(0, self::beforeExecuting(DB::connection()));
        $integration = $this->app->make(Integration::class);
        self::assertNull($integration->database());
        $d = $integration->diagnostics()['database'];
        self::assertFalse($d['registered']);
        self::assertFalse($d['active']);
        self::assertSame($reason, $d['reason']);
        if ($warning !== null) {
            self::assertContains($warning, $integration->diagnostics()['warnings']);
        }

        $this->get('/db/n-plus-one')->assertOk()->assertJson(['counts' => [2, 2, 2, 2, 2, 2]]);
        foreach ($this->transactions() as $tx) {
            self::assertSame([], self::spans($tx));
        }
    }

    public function testApplicationClientWithoutSamplingRegistersNothing(): void
    {
        $this->appInitFirst = true;
        $this->appRate = 0.0;
        $this->reboot([]);
        $integration = $this->app->make(Integration::class);
        self::assertSame('application', $integration->clientSource());
        self::assertNull($integration->database());
        self::assertSame('traces_sample_rate is 0', $integration->diagnostics()['database']['reason']);
        self::assertSame(0, self::beforeExecuting(DB::connection()));
    }

    public function testApplicationClientWithSamplingIsUsed(): void
    {
        $this->appInitFirst = true;
        $this->appRate = 1.0;
        $this->reboot([]);
        $integration = $this->app->make(Integration::class);
        self::assertSame('application', $integration->clientSource());
        self::assertNotNull($integration->database());
        self::assertSame(1, self::beforeExecuting(DB::connection()));
    }

    public function testCloseLeavesQueriesWorkingAndRecordsNothing(): void
    {
        $integration = $this->app->make(Integration::class);
        self::assertTrue($integration->close(0.2));
        $this->get('/db/n-plus-one')->assertOk()->assertJson(['counts' => [2, 2, 2, 2, 2, 2]]);
        $this->get('/db/fail')->assertStatus(500);
        self::assertSame([], $this->transactions());
        self::assertSame([], $this->events());
        $d = $integration->diagnostics()['database'];
        self::assertTrue($d['registered'], 'listeners stay (Laravel cannot remove a beforeExecuting callback)');
        self::assertFalse($d['active']);
        self::assertSame('package inactive', $d['reason']);
        self::assertSame(0, $d['counters']['spans']);
    }

    public function testSeveralApplicationsInOneProcessEachRecordOnce(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->memory = new InMemoryTransport();
            $this->reboot([]);
            self::assertSame(array_fill_keys(self::EVENTS, 1), $this->listenerCounts());
            $this->get('/db/eager')->assertOk();
            self::assertCount(2, self::spans($this->onlyTransaction()), 'app ' . $i);
        }
    }
}

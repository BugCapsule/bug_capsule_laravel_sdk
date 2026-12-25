<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Support;

use BugCapsule\Transport\TransportInterface;

/**
 * In-process app with an SQLite file database whose path, connection name,
 * host, user and password carry canaries, the fixture schema and the
 * database routes. Default connection: DatabaseRoutes::CONNECTION_CANARY.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected string $dbDir = '';
    protected bool $withProvider = true;
    /** Replaces the in-memory transport (e.g. a failing or counting one). */
    protected ?TransportInterface $transport = null;

    protected function setUp(): void
    {
        $this->dbDir = sys_get_temp_dir() . '/bugcapsule-laravel-tests-' . DatabaseRoutes::DBPATH_CANARY . '-' . getmypid() . '-' . bin2hex(random_bytes(3));
        @mkdir($this->dbDir, 0700, true);
        touch($this->dbDir . '/app.sqlite');
        parent::setUp();
        DatabaseRoutes::createSchema();
        DatabaseRoutes::seed();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach (glob($this->dbDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dbDir);
    }

    protected function getPackageProviders($app): array
    {
        return $this->withProvider ? parent::getPackageProviders($app) : [];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        if ($this->transport !== null) {
            $app->instance(TransportInterface::class, $this->transport);
        }
        $app['config']->set('database.connections.' . DatabaseRoutes::CONNECTION_CANARY, [
            'driver' => 'sqlite',
            'database' => $this->dbDir . '/app.sqlite',
            'prefix' => '',
            'foreign_key_constraints' => false,
            'host' => DatabaseRoutes::HOST_CANARY,
            'username' => DatabaseRoutes::USER_CANARY,
            'password' => DatabaseRoutes::PASSWORD_CANARY,
        ]);
        $app['config']->set('database.default', DatabaseRoutes::CONNECTION_CANARY);
    }

    protected function defineRoutes($router): void
    {
        parent::defineRoutes($router);
        DatabaseRoutes::define($router);
    }

    /**
     * Spans of one transaction payload with the given op.
     *
     * @param array<string, mixed> $tx
     * @return list<array<string, mixed>>
     */
    protected static function spans(array $tx, string $op = 'db.sql.query'): array
    {
        return array_values(array_filter($tx['spans'] ?? [], static fn (array $s): bool => ($s['op'] ?? null) === $op));
    }
}

<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\DatabaseRoutes;
use BugCapsule\Laravel\Tests\Support\DatabaseTestCase;
use BugCapsule\Laravel\Tests\Support\Models\Author;
use BugCapsule\Laravel\Tests\Support\Models\Post;
use BugCapsule\Laravel\Tests\Support\Models\Secret;

/**
 * Canaries in SQL literals, bindings, model attributes, the database file
 * path, the connection name, host, user and password, and table names never
 * reach the wire, diagnostics or any file the package could write.
 */
final class DatabaseRedactionTest extends DatabaseTestCase
{
    /** @return list<string> */
    private static function canaries(): array
    {
        return [
            DatabaseRoutes::SQL_CANARY, DatabaseRoutes::BINDING_CANARY, DatabaseRoutes::ATTR_CANARY,
            DatabaseRoutes::PASSWORD_CANARY, DatabaseRoutes::DBPATH_CANARY, DatabaseRoutes::CONNECTION_CANARY,
            DatabaseRoutes::HOST_CANARY, DatabaseRoutes::USER_CANARY, ...DatabaseRoutes::TABLES,
            'app.sqlite', 'select *', 'insert into', 'where ', 'bc_secret_col', 'author 1', 'post 1.1',
        ];
    }

    /** @return list<string> files under $dir except Laravel's own logs */
    private static function files(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $path = (string) $f;
            if (!str_contains($path, '/logs/')) {
                $out[] = $path . ':' . filesize($path);
            }
        }
        sort($out);

        return $out;
    }

    public function testNoCanaryOnTheWireInDiagnosticsOrFiles(): void
    {
        BugCapsule::close(0.0);
        $this->bugcapsule = ['database' => ['enabled' => true, 'models' => [Author::class, Post::class, Secret::class], 'repeat_threshold' => 2]];
        $this->refreshApplication();
        DatabaseRoutes::createSchema();
        DatabaseRoutes::seed();
        $storage = self::files($this->app->storagePath());
        $dbFiles = glob($this->dbDir . '/*') ?: [];

        foreach (['/db/canary', '/db/fail', '/db/fail-caught', '/db/tx-rollback', '/db/tx-nested', '/db/n-plus-one', '/db/write'] as $path) {
            $this->get($path);
        }
        $this->get('/db/canary')->assertOk()->assertJson(['ok' => true, 'literal' => true, 'bound' => true]);

        $wire = json_encode($this->memory->envelopes(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $integration = $this->app->make(Integration::class);
        $diag = json_encode($integration->diagnostics(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        self::assertGreaterThan(0, \count($this->events()), 'QueryException and FixtureException events exist');
        self::assertStringContainsString('db.sql.query', $wire);
        self::assertStringContainsString('SELECT Secret', $wire, 'allow-listed model label only');
        foreach (self::canaries() as $canary) {
            self::assertStringNotContainsString($canary, $wire, 'wire: ' . $canary);
            self::assertStringNotContainsString($canary, $diag, 'diagnostics: ' . $canary);
        }
        self::assertSame($storage, self::files($this->app->storagePath()), 'the package writes no files');
        self::assertSame($dbFiles, glob($this->dbDir . '/*') ?: [], 'nothing next to the database');
    }

    public function testOnlyFixedKeysAndValuesAreExported(): void
    {
        $this->get('/db/write');
        $this->get('/db/n-plus-one');
        $this->get('/db/tx-nested');
        foreach ($this->transactions() as $tx) {
            foreach ($tx['spans'] as $span) {
                self::assertContains($span['op'], ['db.sql.query', 'db.sql.transaction']);
                self::assertMatchesRegularExpression('/^(SELECT|INSERT|UPDATE|DELETE|OTHER|TRANSACTION|SAVEPOINT)$/', $span['description']);
                foreach ($span['data'] as $key => $value) {
                    self::assertContains($key, ['db.system', 'db.operation', 'db.model', 'db.repeat_count']);
                    if ($key === 'db.repeat_count') {
                        self::assertIsInt($value);
                    } elseif ($key === 'db.system') {
                        self::assertSame('sqlite', $value);
                    }
                }
            }
            foreach ($tx['tags'] as $key => $value) {
                if (str_starts_with($key, 'db.')) {
                    self::assertContains($key, ['db.repeated_query_max', 'db.repeated_query_shapes']);
                    self::assertMatchesRegularExpression('/^\d+$/', $value);
                }
            }
        }
    }

    public function testInvalidConfigWarningsNeverEchoTheValue(): void
    {
        BugCapsule::close(0.0);
        $this->bugcapsule = ['database' => ['enabled' => DatabaseRoutes::PASSWORD_CANARY, 'models' => [DatabaseRoutes::PASSWORD_CANARY, 'App\\Models\\Ok' => DatabaseRoutes::PASSWORD_CANARY], 'repeat_threshold' => DatabaseRoutes::PASSWORD_CANARY]];
        $this->refreshApplication();
        $diag = json_encode($this->app->make(Integration::class)->diagnostics(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(DatabaseRoutes::PASSWORD_CANARY, $diag);
        self::assertStringContainsString('database.enabled must be a boolean; using false', $diag);
    }
}

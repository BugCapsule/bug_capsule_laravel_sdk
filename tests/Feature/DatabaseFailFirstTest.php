<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Tests\Support\DatabaseTestCase;

/**
 * Database fail-first fixture: a sampled request that runs Eloquent queries
 * on SQLite must carry one db.sql.query span per query.
 */
final class DatabaseFailFirstTest extends DatabaseTestCase
{
    public function testSampledRequestCarriesOneDbSpanPerQuery(): void
    {
        $this->get('/db/eager')->assertOk()->assertJson(['counts' => [2, 2, 2, 2, 2, 2]]);

        $tx = $this->onlyTransaction();
        $db = self::spans($tx);
        self::assertCount(2, $db, 'authors + eager posts');
        foreach ($db as $span) {
            self::assertSame('SELECT', $span['description']);
            self::assertSame('ok', $span['status']);
            self::assertSame(['db.system' => 'sqlite', 'db.operation' => 'SELECT'], $span['data']);
            self::assertSame($tx['spanId'], $span['parentSpanId']);
        }
    }
}

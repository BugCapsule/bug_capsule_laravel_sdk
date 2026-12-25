<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\Integration;
use BugCapsule\Laravel\Tests\Support\DatabaseRoutes;
use BugCapsule\Laravel\Tests\Support\DatabaseTestCase;
use BugCapsule\Laravel\Tests\Support\Models\Author;
use BugCapsule\Laravel\Tests\Support\Models\Post;

/** database.models: model names only from the allow-list; no stack inspection without one. */
final class DatabaseModelsTest extends DatabaseTestCase
{
    /** @param array<array-key, mixed> $models */
    private function withModels(array $models): void
    {
        BugCapsule::close(0.0);
        $this->bugcapsule = ['database' => ['enabled' => true, 'models' => $models, 'repeat_threshold' => 5]];
        $this->refreshApplication();
        DatabaseRoutes::createSchema();
        DatabaseRoutes::seed();
    }

    /** @return array<string, int> */
    private function counters(): array
    {
        return $this->app->make(Integration::class)->diagnostics()['database']['counters'];
    }

    public function testWithoutAllowListThereAreNoModelNamesAndNoLookups(): void
    {
        $this->get('/db/write')->assertOk();
        $this->get('/db/n-plus-one')->assertOk();
        foreach ($this->transactions() as $tx) {
            foreach (self::spans($tx) as $s) {
                self::assertArrayNotHasKey('db.model', $s['data']);
                self::assertSame($s['data']['db.operation'], $s['description']);
            }
        }
        self::assertSame(0, $this->counters()['modelLookups']);
        self::assertSame(0, $this->app->make(Integration::class)->diagnostics()['database']['models']);
    }

    public function testAllowListedModelsAreNamedWithTheirLabels(): void
    {
        $this->withModels([Author::class, Post::class => 'Article']);
        $this->get('/db/write')->assertOk();
        $this->get('/db/n-plus-one')->assertOk();
        [$write, $n1] = $this->transactions();
        self::assertSame(['INSERT Author', 'UPDATE Author', 'INSERT Article', 'DELETE Article', 'SELECT'], array_column(self::spans($write), 'description'));
        self::assertSame(['Author', 'Author', 'Article', 'Article', null], array_map(static fn (array $s): ?string => $s['data']['db.model'] ?? null, self::spans($write)), 'DB::table() has no model');
        $descriptions = array_column(self::spans($n1), 'description');
        // /db/write added a 7th author.
        self::assertSame(array_merge(['SELECT Author'], array_fill(0, 7, 'SELECT Article')), $descriptions, 'relation queries name the related model');
        self::assertSame(5 + 8, $this->counters()['modelLookups']);
        self::assertSame(2, $this->app->make(Integration::class)->diagnostics()['database']['models']);
    }

    public function testModelsOutsideTheAllowListAreNotNamed(): void
    {
        $this->withModels([Author::class]);
        $this->get('/db/eager')->assertOk();
        self::assertSame(['SELECT Author', 'SELECT'], array_column(self::spans($this->onlyTransaction()), 'description'));
    }

    public function testSubclassesAreNotMatchedImplicitly(): void
    {
        $this->withModels([\Illuminate\Database\Eloquent\Model::class]);
        $this->get('/db/eager')->assertOk();
        self::assertSame(['SELECT', 'SELECT'], array_column(self::spans($this->onlyTransaction()), 'description'));
    }

    public function testRawQueriesInsideAChunkCallbackAreNotLabelledWithTheChunkedModel(): void
    {
        $this->withModels([Author::class]);
        $this->get('/db/chunk')->assertOk()->assertJson(['raw' => 24]);
        $descriptions = array_column(self::spans($this->onlyTransaction()), 'description');
        // chunk(3) over 6 authors: page 1, raw, page 2, raw, page 3 (empty).
        self::assertSame(['SELECT Author', 'SELECT', 'SELECT Author', 'SELECT', 'SELECT Author'], $descriptions);
    }

    public function testModelLookupCostIsBounded(): void
    {
        $this->withModels([Author::class]);
        $client = $this->app->make(Integration::class)->client();
        self::assertNotNull($client);
        $tx = $client->startTransaction(['name' => 'bench', 'op' => 'task']);
        $client->withActiveSpan($tx, static function (): void {
            for ($i = 0; $i < 300; $i++) {
                Author::query()->whereKey(1)->first();
            }
        });
        $tx->finish();
        self::assertSame(300, $this->counters()['modelLookups'], 'one bounded backtrace per query (MODEL_FRAMES)');
    }
}

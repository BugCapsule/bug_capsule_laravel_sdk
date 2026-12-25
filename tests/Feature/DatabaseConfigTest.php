<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\Database\QueryTracer;
use BugCapsule\Laravel\Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** bugcapsule.database parsing: safe defaults, warnings by name/position only, never throws. */
final class DatabaseConfigTest extends TestCase
{
    /** @param array<string, mixed> $database */
    private static function settings(mixed $database): Settings
    {
        return Settings::fromConfig(['enabled' => true, 'database' => $database]);
    }

    public function testDefaults(): void
    {
        $file = require __DIR__ . '/../../config/bugcapsule.php';
        // phpunit.xml.dist sets BUGCAPSULE_DATABASE_ENABLED="" (not set): the default applies.
        self::assertSame(['models' => [], 'repeat_threshold' => 5], array_diff_key($file['database'], ['enabled' => 0]));
        self::assertTrue(self::settings($file['database'])->databaseEnabled);
        $s = Settings::fromConfig(['enabled' => true]);
        self::assertTrue($s->databaseEnabled);
        self::assertSame([], $s->databaseModels);
        self::assertSame(5, $s->databaseRepeatThreshold);
        self::assertSame([], $s->warnings);
        self::assertFalse(Settings::fromConfig('nope')->databaseEnabled, 'non-array config: package off');
    }

    /** @return iterable<string, array{0: mixed, 1: bool, 2: bool}> value, enabled, warns */
    public static function switches(): iterable
    {
        yield 'true' => [true, true, false];
        yield '"1"' => ['1', true, false];
        yield '"yes"' => ['yes', true, false];
        yield 'empty (default)' => ['', true, false];
        yield 'null (default)' => [null, true, false];
        yield 'false' => [false, false, false];
        yield '"off"' => ['off', false, false];
        yield '0' => [0, false, false];
        yield '"disabled" fails closed' => ['disabled', false, true];
        yield '2 fails closed' => [2, false, true];
        yield 'array fails closed' => [['x'], false, true];
    }

    #[DataProvider('switches')]
    public function testEnabledSwitch(mixed $value, bool $enabled, bool $warns): void
    {
        $s = self::settings(['enabled' => $value]);
        self::assertSame($enabled, $s->databaseEnabled);
        self::assertSame($warns ? ['database.enabled must be a boolean; using false'] : [], $s->warnings);
    }

    public function testNonArrayDatabaseIsTheSwitch(): void
    {
        self::assertFalse(self::settings(false)->databaseEnabled);
        self::assertFalse(self::settings('off')->databaseEnabled);
        self::assertTrue(self::settings(true)->databaseEnabled);
    }

    /** @return iterable<string, array{0: mixed, 1: int, 2: bool}> */
    public static function thresholds(): iterable
    {
        yield 'default' => [null, 5, false];
        yield '2' => [2, 2, false];
        yield '"10"' => ['10', 10, false];
        yield '1000' => [1000, 1000, false];
        yield '1 too low' => [1, 5, true];
        yield '0' => [0, 5, true];
        yield '-3' => [-3, 5, true];
        yield '1001' => [1001, 5, true];
        yield '2.5' => [2.5, 5, true];
        yield '"abc"' => ['abc', 5, true];
        yield 'true' => [true, 5, true];
        yield 'array' => [[5], 5, true];
    }

    #[DataProvider('thresholds')]
    public function testRepeatThreshold(mixed $value, int $expected, bool $warns): void
    {
        $s = self::settings(['repeat_threshold' => $value]);
        self::assertSame($expected, $s->databaseRepeatThreshold);
        self::assertSame($warns ? ['database.repeat_threshold must be an integer from 2 to 1000; using 5'] : [], $s->warnings);
        self::assertTrue($s->databaseEnabled, 'a bad threshold does not switch the integration off');
    }

    public function testModelsAllowList(): void
    {
        $s = self::settings(['models' => [
            'App\\Models\\Post',
            '\\App\\Models\\User' => 'Customer',
            'App\\Models\\Order' => 'bad label!',
            'not a class',
            42,
            'App\\Models\\Line' => 7,
            'Top',
        ]]);
        self::assertSame(['App\\Models\\Post' => 'Post', 'App\\Models\\User' => 'Customer', 'Top' => 'Top'], $s->databaseModels);
        self::assertSame([
            'database.models[2] label must match [A-Za-z][A-Za-z0-9_.-]{0,63}; ignored',
            'database.models[3] must be a model class name; ignored',
            'database.models[4] must be a model class name; ignored',
            'database.models[5] label must match [A-Za-z][A-Za-z0-9_.-]{0,63}; ignored',
        ], $s->warnings);
    }

    public function testModelsNotAListAndTooMany(): void
    {
        $s = self::settings(['models' => 'App\\Models\\Post']);
        self::assertSame([], $s->databaseModels);
        self::assertSame(['database.models must be a list of model class names; no model names are recorded'], $s->warnings);

        $many = [];
        for ($i = 0; $i < 250; $i++) {
            $many[] = 'App\\Models\\M' . $i;
        }
        $s = self::settings(['models' => $many]);
        self::assertCount(Settings::MAX_DATABASE_MODELS, $s->databaseModels);
        self::assertSame(['database.models has more than 200 entries; the rest are ignored'], $s->warnings);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function operations(): iterable
    {
        yield 'select' => ['select * from "t" where "id" = ?', 'SELECT'];
        yield 'leading space and comment' => ["  /* app */ -- note\n  SELECT 1", 'SELECT'];
        yield 'parenthesised union' => ['(select 1) union (select 2)', 'SELECT'];
        yield 'insert' => ['insert into "t" ("a") values (?)', 'INSERT'];
        yield 'update' => ['UPDATE t SET a = 1', 'UPDATE'];
        yield 'delete' => ['delete from t', 'DELETE'];
        yield 'with' => ['with recursive c(x) as (select 1) select * from c', 'WITH'];
        yield 'pragma' => ['pragma foreign_keys = on', 'PRAGMA'];
        yield 'unknown keyword' => ['VACUUM', 'OTHER'];
        yield 'identifier-looking secret' => ['CANARYSECRET123 do things', 'OTHER'];
        yield 'empty' => ['', 'OTHER'];
        yield 'only a comment' => ['/* select */', 'OTHER'];
    }

    #[DataProvider('operations')]
    public function testOperationIsAKeywordFromAFixedList(string $sql, string $operation): void
    {
        self::assertSame($operation, QueryTracer::operation($sql));
    }

    public function testSystemMap(): void
    {
        self::assertSame(
            ['sqlite', 'mysql', 'mariadb', 'postgresql', 'mssql', 'other_sql', 'other_sql'],
            array_map(QueryTracer::system(...), ['sqlite', 'mysql', 'mariadb', 'pgsql', 'sqlsrv', 'mongodb', 'canary-driver-secret']),
        );
    }
}

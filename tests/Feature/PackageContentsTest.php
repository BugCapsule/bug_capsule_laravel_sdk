<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * What a consumer gets: composer archive / path (symlink false) / dist zip
 * all apply .gitattributes export-ignore (and archive.exclude). Nothing
 * shipped may point at this machine or at the team's run folders.
 */
final class PackageContentsTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /** @return list<string> */
    private static function exportIgnored(): array
    {
        $out = [];
        foreach (file(self::ROOT . '/.gitattributes', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^(\S+)\s+export-ignore$/', $line, $m) === 1) {
                $out[] = $m[1];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function composer(): array
    {
        return json_decode((string) file_get_contents(self::ROOT . '/composer.json'), true, 32, JSON_THROW_ON_ERROR);
    }

    public function testArchiveExcludeMatchesGitattributes(): void
    {
        $ignored = self::exportIgnored();
        self::assertSame($ignored, self::composer()['archive']['exclude']);
        foreach (['/tests', '/vendor', '/composer.lock', '/phpunit.xml.dist', '/phpstan.neon.dist', '/.env', '/.phpunit.cache', '/.phpstan-cache'] as $must) {
            self::assertContains($must, $ignored);
        }
    }

    public function testShippedFilesCarryNoMachineOrTeamPaths(): void
    {
        $ignored = self::exportIgnored();
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT, \FilesystemIterator::SKIP_DOTS));
        $checked = 0;
        foreach ($it as $file) {
            $rel = '/' . ltrim(substr((string) $file, \strlen(self::ROOT)), '/');
            if (str_starts_with($rel, '/.git/') || self::excluded($rel, $ignored)) {
                continue;
            }
            $text = (string) file_get_contents((string) $file);
            foreach (['/Users/', '/home/', 'C:\\', 'output/bugcapsule-team', 'coord-D-php', 'eng-pkg', '/private/tmp'] as $needle) {
                self::assertStringNotContainsString($needle, $text, $rel);
            }
            $checked++;
        }
        self::assertGreaterThan(5, $checked);
    }

    public function testComposerJsonHasNoRepositoriesAndOctaneAndHorizonStayOptional(): void
    {
        // Development resolves the unreleased core from a Composer artifact
        // repository configured outside this file (COMPOSER_HOME config.json),
        // so the shipped composer.json names no machine or checkout path.
        $composer = self::composer();
        self::assertArrayNotHasKey('repositories', $composer);
        self::assertArrayNotHasKey('laravel/octane', $composer['require']);
        self::assertArrayHasKey('laravel/octane', $composer['require-dev']);
        self::assertArrayHasKey('laravel/octane', $composer['suggest']);
        // Horizon is optional in the same way.
        self::assertArrayNotHasKey('laravel/horizon', $composer['require']);
        self::assertArrayHasKey('laravel/horizon', $composer['require-dev']);
        self::assertArrayHasKey('laravel/horizon', $composer['suggest']);
        foreach (array_keys($composer['require']) as $package) {
            self::assertStringStartsNotWith('laravel/octane', $package);
            self::assertStringStartsNotWith('laravel/horizon', $package);
        }
    }

    /**
     * Every BUGCAPSULE_* variable the package reads is cleared for the test
     * run (so a developer shell cannot flip results), listed in
     * examples/env.example and in the README variable table.
     */
    public function testEveryEnvVariableIsClearedForTestsAndDocumented(): void
    {
        $read = [];
        foreach (['config', 'src'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (preg_match_all('/\bBUGCAPSULE_[A-Z0-9_]+\b/', (string) file_get_contents($file->getPathname()), $m) > 0) {
                    $read = array_merge($read, $m[0]);
                }
            }
        }
        $read = array_values(array_unique($read));
        sort($read);
        self::assertGreaterThanOrEqual(15, \count($read));

        preg_match_all('/<env name="(BUGCAPSULE_[A-Z0-9_]+)" value="[^"]*" force="true"\/>/', (string) file_get_contents(self::ROOT . '/phpunit.xml.dist'), $m);
        $cleared = $m[1];
        preg_match_all('/^(BUGCAPSULE_[A-Z0-9_]+)=/m', (string) file_get_contents(self::ROOT . '/examples/env.example'), $m);
        $example = $m[1];
        $readme = (string) file_get_contents(self::ROOT . '/README.md');
        foreach ($read as $name) {
            self::assertContains($name, $cleared, "$name is not cleared in phpunit.xml.dist");
            self::assertContains($name, $example, "$name is missing from examples/env.example");
            self::assertStringContainsString('| `' . $name . '`', $readme, "$name is missing from the README variable table");
        }
    }

    /** @param list<string> $ignored */
    private static function excluded(string $rel, array $ignored): bool
    {
        foreach ($ignored as $rule) {
            if (str_starts_with($rule, '/')) {
                if ($rel === $rule || str_starts_with($rel, rtrim($rule, '/') . '/') || ($rule === '/.env.*' && str_starts_with($rel, '/.env.'))) {
                    return true;
                }
            } elseif (fnmatch($rule, basename($rel))) {
                return true;
            }
        }

        return false;
    }
}

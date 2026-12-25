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

    public function testOnlyRepositoryIsTheRootOnlyDevPathToTheCoreCheckout(): void
    {
        // Composer reads "repositories" from the root package only: an app
        // that requires bugcapsule/laravel never sees this entry. It exists
        // for development of this repository and is removed before publishing.
        self::assertSame([[
            'type' => 'path',
            'url' => '../bug_capsule_php_sdk',
            'options' => ['symlink' => false, 'versions' => ['bugcapsule/sdk' => '0.1.0-dev']],
        ]], self::composer()['repositories']);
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

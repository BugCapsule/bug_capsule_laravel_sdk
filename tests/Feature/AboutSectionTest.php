<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\BugCapsule;
use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Tests\Support\ConsoleTestCase;

/** The BugCapsule section of `php artisan about`. */
final class AboutSectionTest extends ConsoleTestCase
{
    public function testAboutShowsTheSectionWithoutSecrets(): void
    {
        [$status, $out] = $this->runArtisan(['about', '--only=bugcapsule']);
        self::assertSame(0, $status, $out);
        foreach (['BugCapsule', 'Enabled', 'Active', 'Client', 'Ingest key', 'URL', 'HTTP requests', 'Exceptions', 'Queue workers', 'Console commands', 'Traces sample rate', 'Version'] as $label) {
            self::assertStringContainsString($label, $out);
        }
        self::assertStringNotContainsString(self::KEY, $out);
        self::assertStringNotContainsString('127.0.0.1', $out);
        self::assertSame(0, $this->memory->sendCount());
    }

    public function testAboutJson(): void
    {
        [$status, $json] = $this->runArtisan(['about', '--only=bugcapsule', '--json']);
        self::assertSame(0, $status);
        $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        $section = $data['bug_capsule'] ?? null;
        self::assertIsArray($section, $json);
        self::assertSame('yes', $section['enabled']);
        self::assertSame('yes', $section['active']);
        self::assertSame('set', $section['ingest_key']);
        self::assertSame('custom (loopback)', $section['url']);
        self::assertSame('on', $section['console_commands']);
        self::assertStringNotContainsString(self::KEY, $json);
    }

    public function testSectionIsAddedOnceAfterRepeatedBoot(): void
    {
        $this->app->register(BugCapsuleServiceProvider::class, true);
        $this->app->register(BugCapsuleServiceProvider::class, true);
        [, $out] = $this->runArtisan(['about', '--only=bugcapsule']);
        self::assertSame(1, substr_count($out, 'Ingest key'));
    }

    public function testDisabledPackageStillHasTheSection(): void
    {
        $this->bugcapsule = ['enabled' => false];
        BugCapsule::close(0.0);
        $this->refreshApplication();
        [$status, $out] = $this->runArtisan(['about', '--only=bugcapsule', '--json']);
        self::assertSame(0, $status);
        $section = json_decode($out, true, 16, JSON_THROW_ON_ERROR)['bug_capsule'];
        self::assertSame('no', $section['enabled']);
        self::assertSame('none', $section['client']);
    }
}

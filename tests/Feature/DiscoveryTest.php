<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use BugCapsule\Laravel\BugCapsuleServiceProvider;
use BugCapsule\Laravel\Tests\Support\TestCase;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Support\ServiceProvider;

/**
 * Package auto-discovery through Laravel's own PackageManifest, fed with this
 * repository's composer.json exactly as Composer writes it into
 * vendor/composer/installed.json.
 */
final class DiscoveryTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/bc-laravel-discovery-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/vendor/composer', 0o700, true);
        mkdir($this->dir . '/bootstrap/cache', 0o700, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function testPackageManifestDiscoversTheProvider(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../../composer.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('bugcapsule/laravel', $composer['name']);
        file_put_contents($this->dir . '/vendor/composer/installed.json', json_encode(['packages' => [$composer + ['version' => '0.1.0-dev']]], JSON_THROW_ON_ERROR));
        file_put_contents($this->dir . '/composer.json', '{}');

        $manifest = new PackageManifest(new Filesystem(), $this->dir, $this->dir . '/bootstrap/cache/packages.php');

        self::assertSame([BugCapsuleServiceProvider::class], $manifest->providers());
        self::assertTrue(class_exists($manifest->providers()[0]));
    }

    public function testDontDiscoverRemovesIt(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__ . '/../../composer.json'), true, 32, JSON_THROW_ON_ERROR);
        file_put_contents($this->dir . '/vendor/composer/installed.json', json_encode(['packages' => [$composer]], JSON_THROW_ON_ERROR));
        file_put_contents($this->dir . '/composer.json', json_encode(['extra' => ['laravel' => ['dont-discover' => ['bugcapsule/laravel']]]], JSON_THROW_ON_ERROR));

        $manifest = new PackageManifest(new Filesystem(), $this->dir, $this->dir . '/bootstrap/cache/packages.php');

        self::assertSame([], $manifest->providers());
    }

    public function testProviderIsLoadedAndConfigIsPublishable(): void
    {
        self::assertArrayHasKey(BugCapsuleServiceProvider::class, $this->app->getLoadedProviders());
        $paths = ServiceProvider::pathsToPublish(BugCapsuleServiceProvider::class, 'bugcapsule-config');
        self::assertCount(1, $paths);
        $source = (string) array_key_first($paths);
        self::assertSame(realpath(BugCapsuleServiceProvider::configFile()), realpath($source));
        self::assertFileEquals(__DIR__ . '/../../config/bugcapsule.php', $source);
        self::assertSame($this->app->configPath('bugcapsule.php'), $paths[$source]);
        self::assertSame('laravel-fixture', $this->app['config']->get('bugcapsule.service'));
    }
}

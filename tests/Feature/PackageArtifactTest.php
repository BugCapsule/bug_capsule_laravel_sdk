<?php

declare(strict_types=1);

namespace BugCapsule\Laravel\Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * tests/Package/build-artifact.php: the distributable zip (docs/packaging.md).
 * Runs the script as a child process with COMPOSER_PHAR (skipped without
 * it), writing only to a temporary folder outside the checkout; uses no
 * network.
 */
final class PackageArtifactTest extends TestCase
{
    /** Keep equal to SHIPPED in tests/Package/build-artifact.php. */
    private const SHIPPED_TOP_LEVEL = ['CHANGELOG.md', 'LICENSE', 'README.md', 'composer.json', 'config', 'docs', 'examples', 'src'];
    private const VERSION = '0.1.0';

    private static ?string $work = null;
    /** @var list<string>|null */
    private static ?array $files = null;

    public static function tearDownAfterClass(): void
    {
        if (self::$work !== null) {
            self::removeTree(self::$work);
            self::$work = null;
        }
        self::$files = null;
    }

    public function testBuildScriptAllowListMatchesThisTest(): void
    {
        $script = (string) file_get_contents(self::root() . '/tests/Package/build-artifact.php');
        self::assertSame(1, preg_match('/^const SHIPPED = \[(.*)\];$/m', $script, $m));
        preg_match_all("/'([^']+)'/", $m[1], $names);
        self::assertSame(self::SHIPPED_TOP_LEVEL, $names[1]);
    }

    public function testZipShipsTheLibraryItsConfigAndItsDocs(): void
    {
        $files = self::files();
        $top = array_values(array_unique(array_map(static fn (string $n): string => explode('/', $n)[0], $files)));
        sort($top);
        self::assertSame(self::SHIPPED_TOP_LEVEL, $top);

        $expected = ['CHANGELOG.md', 'LICENSE', 'README.md', 'composer.json'];
        foreach (['config', 'docs', 'examples', 'src'] as $dir) {
            $expected = [...$expected, ...self::sourceFiles($dir)];
        }
        sort($expected);
        self::assertSame($expected, $files, 'CHANGELOG.md, LICENSE, README.md, composer.json and every file under config/, docs/, examples/ and src/ ship, nothing else');
        self::assertContains('docs/packaging.md', $files);
    }

    public function testZipComposerJsonHasTheVersionLineAndIsOtherwiseTheCheckouts(): void
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open(self::zipPath()) === true);
        $shipped = (string) $zip->getFromName('composer.json');
        $zip->close();
        $checkout = (string) file_get_contents(self::root() . '/composer.json');

        self::assertStringNotContainsString('"version"', $checkout, 'the checkout keeps no version field');
        self::assertSame(
            str_replace("    \"name\": \"bugcapsule/laravel\",\n", "    \"name\": \"bugcapsule/laravel\",\n    \"version\": \"" . self::VERSION . "\",\n", $checkout),
            $shipped,
            'one line added after "name", everything else byte-identical',
        );
        self::assertSame(self::VERSION, json_decode($shipped, true, 512, JSON_THROW_ON_ERROR)['version']);
    }

    public function testBuildPrintsTheZipChecksum(): void
    {
        $out = self::work() . '/dist-json';
        [$code, $output] = self::build(self::root(), $out);
        self::assertSame(0, $code, $output);
        $result = json_decode($output, true, 8, JSON_THROW_ON_ERROR);
        $zip = $out . '/bugcapsule-laravel-' . self::VERSION . '.zip';
        self::assertSame(realpath($zip), $result['path']);
        self::assertSame(hash_file('sha256', $zip), $result['sha256']);
        self::assertSame(\count(self::files()), $result['files']);
        self::assertSame(['bugcapsule-laravel-' . self::VERSION . '.zip'], array_values(array_diff(scandir($out) ?: [], ['.', '..'])), 'no work folder left in --out');
    }

    /** @return iterable<string, array{string}> */
    public static function refusedOutFolders(): iterable
    {
        yield 'inside the checkout' => ['{root}/build/dist'];
        yield 'the checkout itself' => ['{root}'];
        yield '".." segment' => ['{work}/missing/../dist'];
        yield '".." back into the checkout' => ['{work}/../' . 'x/../{rootname}/dist'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedOutFolders')]
    public function testBuildRefusesAnOutFolderInsideTheCheckoutOrWithDotDot(string $out): void
    {
        $copy = self::checkoutCopy('refuse-' . substr(md5($out), 0, 8), []);
        $before = self::treeFiles($copy);
        $out = strtr($out, ['{root}' => $copy, '{work}' => self::work(), '{rootname}' => basename($copy)]);
        [$code, $output] = self::build($copy, $out);
        self::assertSame(1, $code, $output);
        self::assertMatchesRegularExpression('/--out must (be a folder outside the checkout|not contain "\.\." segments)/', $output);
        self::assertSame($before, self::treeFiles($copy), 'nothing was created in the checkout');
    }

    public function testBuildFailsOnAStrayTopLevelFile(): void
    {
        $copy = self::checkoutCopy('stray', ['notes.txt' => "synthetic stray file\n"]);
        [$code, $output] = self::build($copy, $copy . '-dist');
        self::assertSame(1, $code, $output);
        self::assertStringContainsString('unexpected top-level entries in the archive: notes.txt', $output);
    }

    public function testBuildLeavesOutAnEnvFileInTheCheckout(): void
    {
        $canary = 'synthetic-env-canary-not-a-real-key';
        $copy = self::checkoutCopy('env', ['.env' => 'BUGCAPSULE_INGEST_KEY=' . $canary . "\n"]);
        [$code, $output] = self::build($copy, $copy . '-dist');
        self::assertSame(0, $code, $output);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($copy . '-dist/bugcapsule-laravel-' . self::VERSION . '.zip') === true);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            self::assertStringNotContainsString($canary, (string) $zip->getFromIndex($i));
            self::assertStringNotContainsString('.env', (string) $zip->getNameIndex($i));
        }
        $zip->close();
    }

    public function testBuildRequiresComposerAndAValidVersion(): void
    {
        [$code, $output] = self::exec([PHP_BINARY, self::root() . '/tests/Package/build-artifact.php', '--out=' . self::work() . '/x'], self::root());
        self::assertSame(1, $code);
        self::assertStringContainsString('--composer must point to composer.phar', $output);
        [$code, $output] = self::exec([PHP_BINARY, self::root() . '/tests/Package/build-artifact.php', '--composer=' . self::composerPhar(), '--out=' . self::work() . '/y', '--version=latest'], self::root());
        self::assertSame(1, $code);
        self::assertStringContainsString('--version must look like', $output);
    }

    // ------------------------------------------------------------ helpers

    private static function composerPhar(): string
    {
        $phar = getenv('COMPOSER_PHAR');
        if (!\is_string($phar) || $phar === '' || !is_file($phar)) {
            self::markTestSkipped('COMPOSER_PHAR is not set: set it to the path of composer.phar to run the build tests');
        }

        return $phar;
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 2);
    }

    private static function work(): string
    {
        if (self::$work === null) {
            $dir = sys_get_temp_dir() . '/bugcapsule-laravel-package-test-' . bin2hex(random_bytes(6));
            mkdir($dir, 0o700);
            self::$work = (string) realpath($dir);
        }

        return self::$work;
    }

    private static function zipPath(): string
    {
        self::files();

        return self::work() . '/dist/bugcapsule-laravel-' . self::VERSION . '.zip';
    }

    /** @return list<string> files in the zip built from this checkout, sorted */
    private static function files(): array
    {
        if (self::$files !== null) {
            return self::$files;
        }
        [$code, $output] = self::build(self::root(), self::work() . '/dist');
        self::assertSame(0, $code, $output);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open(self::work() . '/dist/bugcapsule-laravel-' . self::VERSION . '.zip') === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (!str_ends_with($name, '/')) {
                $files[] = $name;
            }
        }
        $zip->close();
        sort($files);

        return self::$files = $files;
    }

    /** @return list<string> */
    private static function sourceFiles(string $dir): array
    {
        $files = [];
        $root = self::root();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && $file->getFilename() !== '.DS_Store') {
                $files[] = substr($file->getPathname(), \strlen($root) + 1);
            }
        }

        return $files;
    }

    /** @return list<string> */
    private static function treeFiles(string $dir): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $file) {
            /** @var \SplFileInfo $file */
            $files[] = substr($file->getPathname(), \strlen($dir) + 1);
        }
        sort($files);

        return $files;
    }

    /**
     * Copies what the build needs (not vendor/) into a temporary folder and
     * adds $extra files at its top level.
     *
     * @param array<string, string> $extra
     */
    private static function checkoutCopy(string $label, array $extra): string
    {
        $copy = self::work() . '/copy-' . $label;
        mkdir($copy, 0o700);
        foreach (['config', 'docs', 'examples', 'src', 'tests/Package', 'CHANGELOG.md', 'LICENSE', 'README.md', 'composer.json', '.gitattributes'] as $item) {
            $from = self::root() . '/' . $item;
            if (is_file($from)) {
                copy($from, $copy . '/' . $item);
                continue;
            }
            @mkdir($copy . '/' . $item, 0o700, true);
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST) as $file) {
                /** @var \SplFileInfo $file */
                $target = $copy . '/' . $item . '/' . substr($file->getPathname(), \strlen($from) + 1);
                $file->isDir() ? @mkdir($target, 0o700, true) : copy($file->getPathname(), $target);
            }
        }
        foreach ($extra as $name => $contents) {
            file_put_contents($copy . '/' . $name, $contents);
        }

        return $copy;
    }

    /** @return array{int, string} exit code and stdout+stderr */
    private static function build(string $checkout, string $out): array
    {
        return self::exec([PHP_BINARY, $checkout . '/tests/Package/build-artifact.php', '--composer=' . self::composerPhar(), '--out=' . $out, '--version=' . self::VERSION], $checkout);
    }

    /**
     * @param list<string> $cmd
     * @return array{int, string}
     */
    private static function exec(array $cmd, string $cwd): array
    {
        $env = [
            'PATH' => (string) getenv('PATH'),
            'COMPOSER_HOME' => self::work() . '/composer-home',
            'COMPOSER_CACHE_DIR' => self::work() . '/composer-cache',
            'COMPOSER_DISABLE_NETWORK' => '1',
            'COMPOSER_NO_INTERACTION' => '1',
        ];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $out . $err];
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}

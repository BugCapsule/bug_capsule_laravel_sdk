<?php

declare(strict_types=1);

/*
 * Builds the distributable zip of bugcapsule/laravel from this checkout
 * (the same steps as the core SDK's tests/Package/build-artifact.php).
 *
 *     php tests/Package/build-artifact.php --composer=<path to composer.phar> --out=<dir outside the checkout> [--version=0.1.0]
 *
 * 1. `composer archive --format=zip` applies the export-ignore rules of
 *    .gitattributes and composer.json "archive.exclude".
 * 2. The composer.json inside the zip (only there, not in the checkout) gets
 *    a "version" line, because a Composer "artifact" repository refuses a
 *    package without one ("Package bugcapsule/laravel has no version defined").
 *    The checkout keeps no version field: Packagist takes versions from tags.
 *
 * 3. The build fails when the zip's top level holds anything other than
 *    SHIPPED below. The exclude rules are a deny list; this allow list stops
 *    a stray file (.env, notes, dumps) in the checkout from shipping even
 *    when nobody runs the package test suite.
 *
 * Prints one JSON object: path, sha256, files, uncompressed and zip bytes.
 * Uses no network. Exit 0 on success, 1 on any failure.
 */

/** Keep equal to Tests\Feature\PackageArtifactTest::SHIPPED_TOP_LEVEL. */
const SHIPPED = ['CHANGELOG.md', 'LICENSE', 'README.md', 'composer.json', 'config', 'docs', 'examples', 'src'];

function fail(string $message): never
{
    fwrite(STDERR, 'build-artifact: ' . $message . "\n");
    exit(1);
}

/** Absolute path with "." and ".." collapsed as text, the way mkdir() does. */
function textPath(string $path): string
{
    if (!str_starts_with($path, '/')) {
        $path = (string) getcwd() . '/' . $path;
    }
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }

    return '/' . implode('/', $parts);
}

/**
 * True when $path, or the nearest existing folder above it, is $root or lies
 * under it. Walks up the real parents comparing device and inode.
 *
 * @param array<int|string, int> $root stat() of the checkout
 */
function isInside(string $path, array $root): bool
{
    $p = $path;
    while (!file_exists($p) && dirname($p) !== $p) {
        $p = dirname($p);
    }
    $p = realpath($p);
    if ($p === false) {
        return true; // cannot tell: refuse
    }
    while (true) {
        $st = @stat($p);
        if ($st !== false && $st['dev'] === $root['dev'] && $st['ino'] === $root['ino']) {
            return true;
        }
        $up = dirname($p);
        if ($up === $p) {
            return false;
        }
        $p = $up;
    }
}

function removeTree(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($items as $item) {
        /** @var SplFileInfo $item */
        $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

$opts = getopt('', ['composer:', 'out:', 'version::']);
$composer = is_string($opts['composer'] ?? null) ? $opts['composer'] : '';
$out = is_string($opts['out'] ?? null) ? $opts['out'] : '';
$version = is_string($opts['version'] ?? null) ? $opts['version'] : '0.1.0';

if ($composer === '' || !is_file($composer)) {
    fail('--composer must point to composer.phar');
}
if ($out === '') {
    fail('--out is required');
}
// mkdir() resolves ".." as text while the guard below walks real folders, so
// "<outside>/missing/../<checkout>/docs/dist" could pass the guard and still
// create a folder in the checkout. Refuse ".." outright.
if (in_array('..', preg_split('#[/\\\\]+#', $out) ?: [], true)) {
    fail('--out must not contain ".." segments; give the folder without them');
}
if (!preg_match('/^\d+\.\d+\.\d+(-(dev|alpha\d*|beta\d*|RC\d*))?$/', $version)) {
    fail('--version must look like 1.2.3 or 1.2.3-dev / -beta1 / -RC1');
}
if (!class_exists(ZipArchive::class)) {
    fail('ext-zip is required');
}
$root = dirname(__DIR__, 2);
$rootStat = @stat($root);
if ($rootStat === false) {
    fail('cannot stat the checkout');
}
// Checked before the folder is created: composer archive would pack it.
// Compared by file identity (device + inode), not by path text, so a case
// variant of the checkout path on a case-insensitive file system, symlinks
// and ".." segments cannot get past it.
if (isInside($out, $rootStat)) {
    fail('--out must be a folder outside the checkout');
}
// A dangling symlink as --out (or on its path) makes mkdir() fail here.
$created = [];
for ($p = textPath($out); !file_exists($p) && dirname($p) !== $p; $p = dirname($p)) {
    $created[] = $p;
}
if (!is_dir($out) && !mkdir($out, 0o755, true)) {
    fail('cannot create --out directory');
}
// Re-check the folder that now exists, by its real path. If it is inside the
// checkout after all, remove only the empty folders created just now.
$outReal = realpath($out);
if ($outReal === false || isInside($outReal, $rootStat)) {
    foreach ($created as $dir) {
        @rmdir($dir); // deepest first; fails, and keeps it, if not empty
    }
    fail('--out must be a folder outside the checkout');
}

$name = 'bugcapsule-laravel-' . $version;
// The work folder lives inside --out (outside the checkout), never in TMPDIR:
// a TMPDIR inside the checkout would otherwise be packed into the zip.
$work = rtrim($out, '/') . '/.bugcapsule-laravel-build-' . bin2hex(random_bytes(6));
if (!mkdir($work, 0o700)) {
    fail('cannot create the work directory in --out');
}
register_shutdown_function(static function () use ($work): void {
    removeTree($work);
});

$env = [
    'PATH' => (string) getenv('PATH'),
    'COMPOSER_ROOT_VERSION' => $version,
    'COMPOSER_DISABLE_NETWORK' => '1',
    'COMPOSER_NO_INTERACTION' => '1',
    'TMPDIR' => $work,
    'COMPOSER_HOME' => (string) (getenv('COMPOSER_HOME') ?: $work . '/composer-home'),
    'COMPOSER_CACHE_DIR' => (string) (getenv('COMPOSER_CACHE_DIR') ?: $work . '/composer-cache'),
];
$cmd = [PHP_BINARY, $composer, 'archive', '--format=zip', '--dir=' . $work, '--file=' . $name,
    '--working-dir=' . $root, '--no-interaction', '--no-ansi'];
$errFile = $work . '/composer-stderr.txt';
$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, $root, $env);
if (!is_resource($proc)) {
    fail('cannot start composer');
}
fclose($pipes[0]);
$stdout = (string) stream_get_contents($pipes[1]);
fclose($pipes[1]);
$code = proc_close($proc);
$stderr = (string) @file_get_contents($errFile);
$zipPath = $work . '/' . $name . '.zip';
if ($code !== 0 || !is_file($zipPath)) {
    fail("composer archive failed (exit $code):\n" . $stdout . $stderr);
}

$zip = new ZipArchive();
if ($zip->open($zipPath) !== true) {
    fail('cannot open the archive');
}
$unexpected = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $top = explode('/', (string) $zip->getNameIndex($i))[0];
    if (!in_array($top, SHIPPED, true)) {
        $unexpected[$top] = true;
    }
}
if ($unexpected !== []) {
    $zip->close();
    fail('unexpected top-level entries in the archive: ' . implode(', ', array_keys($unexpected))
        . ' (add them to .gitattributes and composer.json archive.exclude, or to SHIPPED if they must ship)');
}
// Every entry, at any depth: no environment files, no build leftovers, no
// path of this machine (checkout, its parent, home, temp, --out).
$machine = array_values(array_unique(array_filter([
    realpath($root) ?: null,
    dirname((string) realpath($root)),
    (string) getenv('HOME'),
    realpath(sys_get_temp_dir()) ?: null,
    realpath($out) ?: null,
], static fn (?string $v): bool => $v !== null && strlen($v) > 4)));
$bad = [];
for ($i = 0; $i < $zip->numFiles; $i++) {
    $entry = (string) $zip->getNameIndex($i);
    $base = basename($entry);
    if (str_starts_with($base, '.env') || str_contains($entry, 'bugcapsule-laravel-build-')
        || str_starts_with($base, 'composer_archive') || $base === 'composer-stderr.txt') {
        $bad[] = "$entry (environment or build file)";
        continue;
    }
    $contents = (string) $zip->getFromIndex($i);
    foreach ($machine as $path) {
        if (str_contains($contents, $path)) {
            $bad[] = "$entry (contains a path of this machine)";
            break;
        }
    }
}
if ($bad !== []) {
    $zip->close();
    fail("files that must not ship:\n  " . implode("\n  ", $bad));
}
$json = $zip->getFromName('composer.json');
if (!is_string($json)) {
    fail('composer.json is missing from the archive');
}
$decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
if (!is_array($decoded) || array_key_exists('version', $decoded)) {
    fail('composer.json must be an object without a "version" field');
}
// Insert the line textually so the rest of the file stays byte-identical.
$stamped = preg_replace(
    '/^(    "name": "bugcapsule\/laravel",\n)/m',
    '$1    "version": ' . json_encode($version) . ",\n",
    $json,
    1,
    $count,
);
if (!is_string($stamped) || $count !== 1) {
    fail('could not find the "name" line in composer.json');
}
$check = json_decode($stamped, true, 512, JSON_THROW_ON_ERROR);
$withoutVersion = is_array($check) ? $check : [];
unset($withoutVersion['version']);
if (!is_array($check) || ($check['version'] ?? null) !== $version || $withoutVersion !== $decoded) {
    fail('stamped composer.json differs from the original beyond the version');
}
$zip->addFromString('composer.json', $stamped);
$zip->close();

$zip = new ZipArchive();
$zip->open($zipPath);
$files = 0;
$bytes = 0;
for ($i = 0; $i < $zip->numFiles; $i++) {
    $stat = $zip->statIndex($i);
    if (is_array($stat) && !str_ends_with($stat['name'], '/')) {
        $files++;
        $bytes += $stat['size'];
    }
}
$zip->close();

$target = rtrim($out, '/') . '/' . $name . '.zip';
if (!rename($zipPath, $target)) {
    fail('cannot move the archive to --out');
}
removeTree($work);

echo json_encode([
    'path' => realpath($target),
    'sha256' => hash_file('sha256', $target),
    'files' => $files,
    'uncompressedBytes' => $bytes,
    'zipBytes' => filesize($target),
], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";

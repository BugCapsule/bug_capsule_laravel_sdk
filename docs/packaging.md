# Packaging: build the `bugcapsule/laravel` zip

Package status: **experimental, local only, not published.** These steps
build the zip that the README's "From built zips" install uses.

## What ships

The zip holds `README.md`, `CHANGELOG.md`, `composer.json`, `config/`,
`docs/`, `examples/` and `src/`. Tests, `vendor/`, the lock file and tool
configs are left out by the `export-ignore` rules in `.gitattributes`,
which equal `archive.exclude` in `composer.json`.

## Build

From a clean checkout, with PHP 8.3+ (with ext-zip) and `composer.phar`
(Composer 2), write the zip **outside** the checkout. `--out` must be a
folder outside the checkout, given without `..` segments, so resolve it
first (here a `dist` folder next to the checkout):

```sh
mkdir -p ../dist && OUT="$(cd ../dist && pwd)"
php tests/Package/build-artifact.php --composer=/path/to/composer.phar --out="$OUT"
cd "$OUT"
shasum -a 256 bugcapsule-laravel-0.1.0-dev.zip > bugcapsule-laravel-0.1.0-dev.zip.sha256
```

`--composer` must be the path to the `composer.phar` file (the script runs
it with the same PHP); a `composer` shell wrapper is refused or fails.
`--version` defaults to `0.1.0-dev`. The script prints one JSON object with
the zip's path, sha256 and sizes, and exits 1 on any problem. It:

1. runs `composer archive --format=zip`, which applies the `export-ignore`
   rules;
2. adds the line `"version": "0.1.0-dev",` after `"name"` in the zip's
   `composer.json` only. Without it a Composer `artifact` repository
   refuses the zip (`Package bugcapsule/laravel has no version defined`);
   the checkout keeps no version field;
3. fails if the zip's top level holds anything other than the files listed
   in [What ships](#what-ships), or if it contains environment files,
   build leftovers or paths of the build machine;
4. refuses an `--out` folder inside the checkout or with `..` segments.

The script is in `tests/`, so it is not part of the zip; build from a
checkout.

## Verify the contents

```sh
unzip -Z1 bugcapsule-laravel-0.1.0-dev.zip | grep -v '/$' | sort
unzip -p bugcapsule-laravel-0.1.0-dev.zip composer.json | grep '"version"'
```

You want only the paths listed in "What ships" and the line
`"version": "0.1.0-dev",`. Give every new build a new version; never
replace a zip with a different build of the same version.

The shipped `composer.json` has no `repositories` block: the core
(`bugcapsule/sdk`) comes from the repository your application configures,
for example the `artifact` repository in the README
([From built zips](../README.md#from-built-zips-recommended)).
`unzip -p bugcapsule-laravel-0.1.0-dev.zip composer.json | grep -c repositories`
prints `0`.

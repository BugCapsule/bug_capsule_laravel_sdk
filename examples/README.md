# Examples

Synthetic values only: made-up keys (`bc_test_synthetic_...`) and loopback
URLs. None of these files is loaded by the package.

| File | What it is |
|---|---|
| `env.example` | Every `BUGCAPSULE_*` variable with a synthetic value |
| `composer-repositories.json` | The `repositories` fragment to install the core zip and this package from local copies |
| `routes-quickstart.php` | Demo routes for the README quickstart: uncaught, tagged and handled errors |
| `routes-octane.php` | Local check routes for an Octane worker: status (`diagnostics()['octane']`), an uncaught error, a request-only tag. See [docs/octane.md](../docs/octane.md) |
| `DropHealthChecks.php` | A `before_send_transaction` hook that drops `GET /up` |
| `DropNoisyErrors.php` | A `before_send` hook that drops one exception class |

For a local receiver, use the core's `vendor/bugcapsule/sdk/examples/local-receiver.php`
(see the package README, "Quickstart").

## PHP-FPM preloading

On a dedicated FPM master, include `vendor/bugcapsule/laravel/examples/preload.php`
from your OPcache preload script. Use matching SDK packages that both ship the
example with a standard Composer installation. The script also preloads the core
SDK. It does not boot the application or read configuration. Restart the master
after each deployment or rollback. Avoid this on a shared master serving different
SDK versions. Measure both latency and requests per second on your routes.

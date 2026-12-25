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

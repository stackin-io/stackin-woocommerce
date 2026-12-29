# stackin-woocommerce

WordPress plugin that will issue the NF-e of paid WooCommerce orders through the [Stackin](https://stackin.io) API.

**Status: foundation only.** Version 0.1.0 does not issue invoices, adds no screen and sends no data out of the site.

The [plan](https://github.com/stackin-io/strategy/blob/master/integrations/woocommerce/PLAN_WOOCOMMERCE.md) says what comes next, and the [issues](https://github.com/stackin-io/stackin-woocommerce/issues) track it. When the plan and an issue differ, the plan wins.

## What works today

- The plugin activates on a store that meets the requirements, and shows an administrator what is missing on one that does not.
- It declares its compatibility with high-performance order storage and with the cart and checkout blocks.
- It carries the [Stackin PHP SDK](https://github.com/stackin-io/stackin-php-sdk) and Guzzle under its own namespace, so another plugin can load a different Guzzle.

## Limits of the planned MVP

These cases stay out of the first version that issues:

- NFS-e. Only the NF-e of goods is planned.
- Companies outside the Simples Nacional, DIFAL, and sales to resellers.
- Return invoices. A partial refund does not cancel the NF-e.
- A fiscal classification for each product variation. A variation uses its parent product's.
- Several stores in one WordPress multisite.

## Requirements

| | Minimum | Tested up to |
|---|---|---|
| WordPress | 6.5 | 7.2 |
| WooCommerce | 8.9 | 11.4 |
| PHP | 8.1 | 8.5 |

The version that issues will also need a public site on HTTPS: Stackin sends the result of each invoice by webhook, refuses an address that is not public HTTPS, and follows no redirect.

## Local setup

You need PHP 8.1 or later, Composer, Node 20 or later and a running Docker.

```bash
composer install
npm install
composer prefix
npx wp-env start
```

The store opens at <http://localhost:8888>, with the user `admin` and the password `password`.

Run the checks and the tests:

```bash
composer check
composer test
```

[CONTRIBUTING.md](CONTRIBUTING.md) lists every command, the test matrix and the git flow.

## Homologation

Issuing a homologation NF-e from a local order is not possible yet: it needs the connection ([#4](https://github.com/stackin-io/stackin-woocommerce/issues/4)), the webhook route ([#6](https://github.com/stackin-io/stackin-woocommerce/issues/6)), the order mapping ([#11](https://github.com/stackin-io/stackin-woocommerce/issues/11)) and the issuing job ([#12](https://github.com/stackin-io/stackin-woocommerce/issues/12)). The pull request that completes the path adds the steps here.

A local store will need a public HTTPS tunnel to receive the webhooks. Until then the tests use a fake Stackin and signed webhook deliveries, and never reach the network.

## Layout

| Path | Content |
|---|---|
| `stackin-nfe-for-woocommerce.php` | plugin headers, PHP version guard and start |
| `src/` | the plugin, namespace `Stackin\WooCommerce` |
| `vendor-prefixed/` | the SDK and its dependencies, namespace `Stackin\WooCommerce\Vendor` (generated, not committed) |
| `tests/` | PHPUnit tests; `tests/Support` has the order factory, the fake Stackin and the signed webhooks |
| `bin/` | build, lint, test and Plugin Check scripts |
| `readme.txt` | the readme that ships in the package |

## Release

There is no published release and no release pipeline yet ([#21](https://github.com/stackin-io/stackin-woocommerce/issues/21)). To cut one:

1. In a pull request to `develop`, set the same version in the plugin header and in the `Stable tag` of `readme.txt`, and move the `Unreleased` entries of [CHANGELOG.md](CHANGELOG.md) and the changelog of `readme.txt` under it.
2. Promote `develop` to `master` with a pull request.
3. Create the release from `master`. It tags the version and publishes nothing.

`composer build` writes the installable zip to `build/`.

## License

[GPL-2.0-or-later](LICENSE).

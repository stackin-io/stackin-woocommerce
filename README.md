<div align="center">

<img alt="Stackin NF-e for WooCommerce" src="assets/stackin.png" width="120" />

**Integrate once. Issue everywhere.**

[![PHP](https://img.shields.io/badge/php-%3E%3D8.1-777bb4?style=flat-square)](composer.json)
[![WordPress](https://img.shields.io/badge/wordpress-%3E%3D6.5-21759b?style=flat-square)](readme.txt)
[![License](https://img.shields.io/badge/license-GPL--2.0--or--later-informational?style=flat-square)](LICENSE)

[Stackin API reference for NF-e and NFS-e](https://docs.stackin.io) · [Stackin PHP SDK](https://github.com/stackin-io/stackin-php-sdk)

</div>

---

# Stackin NF-e for WooCommerce

WordPress plugin that will issue the NF-e (nota fiscal eletronica) of paid WooCommerce orders through the [Stackin](https://stackin.io) API. Stackin builds, signs and sends the document; the plugin never handles a certificate, XML or the SEFAZ.

> **Em portugues:** plugin WordPress que vai emitir a NF-e dos pedidos pagos do WooCommerce pela API da Stackin, sem lidar com certificado digital, XML ou SEFAZ.

**Status: foundation only.** Version 0.1.0 does not issue invoices, adds no screen and sends no data out of the site.

## What works today

- The plugin activates on a store that meets the requirements, and shows an administrator what is missing on one that does not.
- It declares its compatibility with high-performance order storage and with the cart and checkout blocks.
- It carries the [Stackin PHP SDK](https://github.com/stackin-io/stackin-php-sdk) and Guzzle under its own namespace, so another plugin can load a different Guzzle.

## Install

There is no published release yet, so the plugin is not on wordpress.org and has no installable download. To try the development version, follow the quick start below, or build the zip with `composer build` and upload `build/stackin-nfe-for-woocommerce.zip` in Plugins, Add New.

## Requirements

| | Minimum | Tested up to |
|---|---|---|
| WordPress | 6.5 | 7.2 |
| WooCommerce | 8.9 | 11.4 |
| PHP | 8.1 | 8.5 |

The version that issues will also need a public site on HTTPS: Stackin sends the result of each invoice by webhook, refuses an address that is not public HTTPS, and follows no redirect.

## Quick start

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

## Roadmap

Nothing below exists yet. The [open issues](https://github.com/stackin-io/stackin-woocommerce/issues) are the roadmap: connecting the store to Stackin, the signed webhook route, mapping an order to an NF-e, issuing on a paid order, the DANFE in the order screen, cancellation and the wordpress.org submission.

Issuing a homologation NF-e from a local order is not possible until the connection ([#4](https://github.com/stackin-io/stackin-woocommerce/issues/4)), the webhook route ([#6](https://github.com/stackin-io/stackin-woocommerce/issues/6)), the order mapping ([#11](https://github.com/stackin-io/stackin-woocommerce/issues/11)) and the issuing job ([#12](https://github.com/stackin-io/stackin-woocommerce/issues/12)) land. Until then the tests use a fake Stackin and signed webhook deliveries, and never reach the network.

### Limits of the planned first version

These cases stay out of the first version that issues:

- NFS-e. Only the NF-e of goods is planned.
- Companies outside the Simples Nacional, DIFAL, and sales to resellers.
- Return invoices. A partial refund does not cancel the NF-e.
- A fiscal classification for each product variation. A variation uses its parent product's.
- Several stores in one WordPress multisite.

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

## Docs and support

- API reference: <https://docs.stackin.io>
- Bugs and questions: [open an issue](https://github.com/stackin-io/stackin-woocommerce/issues)
- Contributing: [CONTRIBUTING.md](CONTRIBUTING.md)

## License

[GPL-2.0-or-later](LICENSE).

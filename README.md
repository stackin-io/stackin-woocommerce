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

**Status: connection, checkout fields and order list.** Version 0.1.0 connects the store to a Stackin company, asks the buyer for the fiscal data, shows the orders in the Stackin panel, and does not issue invoices.

## Download

**[Download stackin-nfe-for-woocommerce.zip](https://github.com/stackin-io/stackin-woocommerce/releases/latest/download/stackin-nfe-for-woocommerce.zip)**, the installable package of the latest release.

1. In WordPress, open Plugins, Add New Plugin, Upload Plugin.
2. Choose the zip, click Install Now and then Activate.
3. Open WooCommerce > Settings > Stackin and connect the store.

The link always serves the zip of the newest [release](https://github.com/stackin-io/stackin-woocommerce/releases). To build the package from the source instead, run `composer build` and upload `build/stackin-nfe-for-woocommerce.zip`. The plugin is not on wordpress.org yet.

## What works today

- The plugin activates on a store that meets the requirements, and shows an administrator what is missing on one that does not.
- It declares its compatibility with high-performance order storage and with the cart and checkout blocks.
- **WooCommerce > Settings > Stackin** connects the store to one Stackin company and shows its environment and what it still needs to issue an NF-e. The store then appears in the integrations of the company at app.stackin.io. Nothing goes to Stackin before the merchant clicks Connect.
- The checkout of a connected store asks for the CPF or CNPJ, the state registration, and the number and the neighborhood of the address. See [Checkout fields](#checkout-fields).
- Each order created or changed while the store is connected appears in the integration of the store at app.stackin.io. See [Orders in the Stackin panel](#orders-in-the-stackin-panel).
- It carries the [Stackin PHP SDK](https://github.com/stackin-io/stackin-php-sdk) and Guzzle under its own namespace, so another plugin can load a different Guzzle.

## Connection

The merchant approves the connection on a Stackin page (OAuth2 with PKCE) and picks one company and the environment there. The store registers its own OAuth client once and keeps the client id.

- The tokens are stored encrypted with a key derived from the salts of `wp-config.php`. When the salts are defined there, the encryption protects a leaked database dump. It does not protect a site where someone else runs code.
- Every renewal replaces both tokens. The new pair is saved before it is used, under a database lock that all PHP processes of the store share. The daily Action Scheduler job also keeps the connection alive, because a refresh token expires after 30 days without use.
- To connect with an API key, define it in `wp-config.php`. It takes the place of the button, and the plugin does not store it:

  ```php
  define( 'STACKIN_API_KEY', '...' );
  ```

- Connecting lists the store in the Stackin panel and registers its webhook address, `/wp-json/stackin/v1/webhook`, with a random secret. A public HTTPS site is needed for the webhook; without it the settings tab says so. A daily job repairs both.
- The route accepts only a delivery signed by Stackin in the last five minutes, ignores a repeated one and what is about another store, and handles the rest in the background. Today it handles one event: the disconnection asked for in the Stackin panel.
- Deactivating the plugin takes the store out of the panel and removes the webhook address. The connection stays, and activating the plugin again restores both.
- Disconnecting, or deleting the plugin, revokes the connection at Stackin.
- The connection belongs to the address of the site. On a copy with another address the plugin sends nothing, and disconnecting it does not touch the original store.

The admin address must use HTTPS; Stackin accepts plain HTTP only on `localhost`.

## Checkout fields

The fields appear in the classic and in the block checkout once the store is connected, and the server checks them only for a billing address in Brazil.

- The CPF or CNPJ is required, unless **Require a CPF or CNPJ** is unticked in the settings tab. A CNPJ with letters is accepted.
- The state registration (IE) is required from a buyer who ticks that they pay ICMS, and is optional for the others.
- The payment page of an order created by the merchant does not ask for these fields.
- The answers are stored in the order and in the account of the customer, under the same names in both checkouts. They are not sent to Stackin.
- With [Brazilian Market on WooCommerce](https://wordpress.org/plugins/woocommerce-extra-checkout-fields-for-brazil/) active, its own fields stay in the classic checkout and this plugin adds none there. When the checkout page of the store is the block checkout, where Brazilian Market has no fields, this plugin adds its own.
- The texts are in English. The translation to Brazilian Portuguese is [#19](https://github.com/stackin-io/stackin-woocommerce/issues/19).

## Orders in the Stackin panel

When an order is created or its status changes, a background job of Action Scheduler sends its number and its status to Stackin. Nothing about the buyer, the products or the amounts is sent.

| Order in WooCommerce | Status in the panel |
|---|---|
| Pending payment, on hold, failed | Awaiting payment |
| Processing, completed | Received |
| Cancelled, refunded, in the trash | Cancelled |
| A status added by another plugin | Received when the order is paid, awaiting payment otherwise |

- Each report carries the whole state of the order, so a repeated one changes nothing. Drafts of the checkout are not sent.
- When Stackin does not answer, the report is tried again up to nine times, over about 43 hours. A refusal is not tried again. Both are in the WooCommerce logs, source `stackin`.
- An order from before the connection, or changed while the store was disconnected, appears when its status changes again. A partial refund does not change the status.
- An order deleted without going through the trash keeps its last status in the panel.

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

Nothing below exists yet. The [open issues](https://github.com/stackin-io/stackin-woocommerce/issues) are the roadmap: mapping an order to an NF-e, issuing on a paid order, the DANFE in the order screen, cancellation and the wordpress.org submission.

Issuing a homologation NF-e from a local order is not possible until the order mapping ([#11](https://github.com/stackin-io/stackin-woocommerce/issues/11)) and the issuing job ([#12](https://github.com/stackin-io/stackin-woocommerce/issues/12)) land. Until then the panel shows no invoice for an order. The tests use a fake Stackin and signed webhook deliveries, and never reach the network.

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
| `bin/` | build, package check, Subversion release, lint, test and Plugin Check scripts |
| `readme.txt` | the readme that ships in the package |

## Release

The newest release is the one the download link serves. To cut one:

1. In a pull request to `develop`, set the same version in the plugin header and in the `Stable tag` of `readme.txt`, and move the `Unreleased` entries of [CHANGELOG.md](CHANGELOG.md) and the changelog of `readme.txt` under it.
2. Promote `develop` to `master` with a pull request.
3. Create the release from `master`, with a tag of the version, such as `v0.1.0`.

The tag starts `.github/workflows/release.yml`: it builds the package, compares its versions with the tag, runs Plugin Check, rehearses the release in a temporary Subversion repository, attaches the zip to the release and publishes the version on wordpress.org.

The last step needs the secret `SVN_PASSWORD` in the environment `wordpress-org` of this repository, the Subversion password of the account `stackinio`. Without it the workflow publishes nothing and says so. The password exists only after the directory approves the plugin; storing it is one command, which asks for the value:

```bash
gh secret set SVN_PASSWORD --env wordpress-org --repo stackin-io/stackin-woocommerce
```

`composer publish-dry-run` runs the same steps on your machine without a credential, and sends nothing.

## Docs and support

- API reference: <https://docs.stackin.io>
- Bugs and questions: [open an issue](https://github.com/stackin-io/stackin-woocommerce/issues)
- Contributing: [CONTRIBUTING.md](CONTRIBUTING.md)
- Submission to the plugin directory: [docs/SUBMISSION.md](docs/SUBMISSION.md)
- Submission to the WooCommerce Marketplace: [docs/WOOCOMMERCE_MARKETPLACE.md](docs/WOOCOMMERCE_MARKETPLACE.md)

## License

[GPL-2.0-or-later](LICENSE).

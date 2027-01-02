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

WordPress plugin that issues the NF-e (nota fiscal eletronica) of paid WooCommerce orders through the [Stackin](https://stackin.io) API. Stackin builds, signs and sends the document; the plugin never handles a certificate, XML or the SEFAZ.

> **Em portugues:** plugin WordPress que emite a NF-e dos pedidos pagos do WooCommerce pela API da Stackin, sem lidar com certificado digital, XML ou SEFAZ.

**Status: issues the NF-e of paid orders.** For companies of the Simples Nacional and the MEI that sell goods to buyers in Brazil. Start in homologation, which has no fiscal value.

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
- When an order is paid, a background job issues its NF-e. See [Issuing](#issuing).
- Each order created or changed while the store is connected appears in the integration of the store at app.stackin.io. See [Orders in the Stackin panel](#orders-in-the-stackin-panel).
- The images of the products in the catalog sync with Stackin, both ways. See [Images of the products](#images-of-the-products).
- The name, SKU and price of a product in the catalog can follow the store, when the merchant turns it on. See [Products](#products).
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
- The route accepts only a delivery signed by Stackin in the last five minutes, ignores a repeated one and what is about another store, and handles the rest in the background. It handles the disconnection asked for in the Stackin panel, the buttons that issue an order or try it again there, and the notices that an NF-e was authorized, rejected or cancelled. A notice only makes the plugin read the invoice at Stackin.
- Deactivating the plugin takes the store out of the panel and removes the webhook address. The connection stays, and activating the plugin again restores both.
- Disconnecting, or deleting the plugin, revokes the connection at Stackin.
- The connection belongs to the address of the site. On a copy with another address the plugin sends nothing, and disconnecting it does not touch the original store.

The admin address must use HTTPS; Stackin accepts plain HTTP only on `localhost`.

## Checkout fields

The fields appear in the classic and in the block checkout once the store is connected, and the server checks them only for a billing address in Brazil.

- The CPF or CNPJ is required, unless **Require a CPF or CNPJ** is unticked in the settings tab. A CNPJ with letters is accepted.
- The state registration (IE) is required from a buyer who ticks that they pay ICMS, and is optional for the others.
- The payment page of an order created by the merchant does not ask for these fields.
- The answers are stored in the order and in the account of the customer, under the same names in both checkouts. They go to Stackin only in the request that issues the NF-e.
- With [Brazilian Market on WooCommerce](https://wordpress.org/plugins/woocommerce-extra-checkout-fields-for-brazil/) active, its own fields stay in the classic checkout and this plugin adds none there. When the checkout page of the store is the block checkout, where Brazilian Market has no fields, this plugin adds its own.
- The texts are in English, and come in Brazilian Portuguese when the language of the site is Português do Brasil. The files are in `languages/`. The text of an order that waits, sent to the Stackin panel, uses the language of the site. An order that was already held keeps its old text until the plugin looks at it again.

## Issuing

An order that becomes paid (processing, completed, or a paid status of another plugin) queues one job of Action Scheduler. An order on hold does not. With **Issue the NF-e** set to the manual option in the settings tab, no order issues by itself.

The job, one process at a time for each order:

1. asks Stackin whether the order already has a valid NF-e, and takes that one;
2. checks that the company can issue and is of the Simples Nacional or the MEI;
3. finds the item of each product in the catalog of the company, or adds it with its name, SKU and price. The plugin never sends a fiscal code: the NCM and the CFOP are filled in at Stackin, once for each product and environment. A CFOP with only its last three digits, such as 102, gets its first digit from the state of the buyer; one with four digits works only for its destination;
4. sends the request with the key `woocommerce:{store}:order:{order}:{attempt}`.

The answer never makes an NF-e authorized. The status comes from Stackin, after its notice or after 30 minutes, and each change adds a note to the order.

**When the outcome is not known** (no answer, 402, 408, 409, 425, 429 or 5xx) the same request goes again with the same key after 15, 30, 60, 120 and 240 minutes. It stays encrypted in the order until then. When Stackin names a document that may exist, the plugin asks the SEFAZ about it and never sends the request again while it may be there; only when the SEFAZ does not have it does another attempt start. After six tries the plugin stops and asks the merchant to write to the support.

**An order waits** when something is missing: the document or the address of the buyer, the fiscal codes of a product, or what the company needs to issue. The plugin looks at it again by itself after 10, 20, 40, 80, 160, 320, 640 and 1280 minutes, at most ten orders in each run, and then only when the merchant asks. It is also held, without another look, when the plugin cannot write it as an NF-e: fees, taxes added by the store, another currency, a buyer abroad, a refund, a deleted product, or a total that does not add up.

**Issue NF-e now** and **Try the NF-e again** are in the actions of the order, and the first one also in the bulk actions of the list of orders. They work for an unpaid or a refunded order too, which never issue by themselves, and not for a cancelled one. After a rejection the note says what Stackin explains about it; trying again uses a new key only after Stackin confirms that the order has no valid NF-e.

A store with few visits needs a real cron, because WordPress runs its jobs only during a visit: `define( 'DISABLE_WP_CRON', true );` in `wp-config.php`, and `wp-cron.php` called every minute by the server.

## The NF-e on the order screen

When the NF-e of an order is authorized, the order screen of WooCommerce, with either order storage, has an NF-e box with the number, the series and the access key, and a button to copy the key. The number and the series are read from the access key.

**Download DANFE (PDF)** goes through an address of the admin with a nonce and the capability `edit_shop_orders`. The plugin asks Stackin for the PDF with the credential of the store, checks that it is a PDF and sends it to the browser; nothing is kept and no address of the PDF is public. The button appears only when the connected store is the one that issued the NF-e. When Stackin does not deliver the PDF, the merchant gets an error page and nothing is downloaded.

## Images of the products

**Sync the images now**, in the settings tab, queues every product that already has an item in the catalog of the company, twenty a minute. With **Sync automatically** ticked, a product is also queued when it is saved with other images or another main image, and when it gets its item. A file replaced in the same attachment needs the button. It is off at first. Stackin sends no notice when an image changes there, so the button brings those changes. The permissions the merchant approved to connect are enough.

| | In the store | At Stackin |
|---|---|---|
| New image in the store | | Stackin downloads it from its public address and adds it to the item |
| New image at Stackin | Saved in the media library and put in the product | |
| Image of the store removed from the product, or with another file | | Removed, and the new file is sent |
| Image of Stackin removed from the product | Does not come back | Stays |
| Image of the store removed at Stackin | Stays, and is not sent again | |
| Image of Stackin removed there | Leaves the product; the file stays in the media library | |
| Another main image | Follows the choice made at Stackin | Follows the choice made in the store, which wins when both changed |

- The product keeps which attachment is which image, and each image sent has the reference `{store}:{attachment}:{file}`. A repeated sync, or one whose answer was lost, adds nothing again. The same file on both sides is one image.
- A product screen that was open before a sync saves the images it had: those that arrived meanwhile leave the product, as if they were removed by hand.
- The plugin never deletes a file of the store, and at Stackin it removes only images with a reference of this store. The link of the product to its item decides which item it syncs, whatever reference the item carries.
- An item takes 10 images, in JPEG, PNG or WebP. In a full item, a replaced image leaves before the new one is sent, and one that the plugin knows Stackin does not take removes nothing. An image over the limits goes in the largest copy of WordPress that fits. The tab lists the products whose images were not synced, with the reason, up to 20 at a time.
- An image of Stackin is downloaded with `wp_safe_remote_get`, only over HTTPS from a host with public IPv4 addresses, without following a redirect, up to 5 MB, and is accepted only with the SHA-256 that the API gave and as a JPEG, PNG or WebP. Its address is signed and expires, and is never stored or logged.
- When Stackin does not answer, the product is tried again up to four times, over about 75 minutes.

## Products

The link of a product to its item is kept in the product, by company and environment, together with the name, SKU and price last seen on each side. A save compares the product with its own last values, so the save that follows a write finds nothing to send.

**Changes in the store**, in the Products section of the settings tab, is off at first. Once it is on, a product in the catalog whose name, SKU or price changed queues a job that sends each changed field to the item, one request per field, and no other field. A save that changes only the stock sends nothing. Turning the option on records the current values and writes nothing.

- The store wins: the field is sent whatever the item holds.
- A price taken out of the product is not cleared at Stackin. A variable product has no price of its own, so its price is never sent.
- Stackin refusing a field, as for a SKU another item already has, is logged and is not sent again until the value changes. When Stackin does not answer, the product is tried again up to four times, over about 75 minutes.
- An item deleted at Stackin ends the link, and the product enters the catalog again when it is sold.

**New products** is off at first. Once it is on, a product that is published and has no item gets one as soon as it is saved. **Send the products now** does the same for every published product without an item, in a background job, whatever the option says. The item is created with the name, SKU and price of the product and no fiscal code.

**Inactive items** is off at first. With it on, **Update the products from Stackin** reads the item of each linked product in a background job and takes to draft the published product whose item is inactive. It publishes again only a product it took to draft itself, once the item is active again. A product in draft or in the trash is never published by the plugin, and never deactivates an item. Stackin does not tell the store when an item changes, so the button is the only way this happens.

## Orders in the Stackin panel

When an order is created or its status changes, a background job of Action Scheduler sends its number, its status and, when it waits, the reason and the page that solves it. The report has no data of the buyer and no amount; a reason can name a product.

| Order in WooCommerce | Status in the panel |
|---|---|
| Pending payment, on hold, failed | Awaiting payment |
| Processing, completed | The status of the NF-e: received, issuing, authorized, rejected, failed, or what it waits for. In a store that issues manually, awaiting the merchant |
| Cancelled, refunded, in the trash | Cancelled, or authorized while its NF-e is still valid |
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

A public site on HTTPS gets the result of each NF-e at once, by webhook. Stackin refuses an address that is not public HTTPS and follows no redirect; on such a site the plugin asks for the result one minute after the request.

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

Nothing below exists yet. The [open issues](https://github.com/stackin-io/stackin-woocommerce/issues) are the roadmap: cancellation and the wordpress.org submission.

The tests use a fake Stackin and signed webhook deliveries, and never reach the network.

### Limits

The plugin does not cover:

- NFS-e. It issues only the NF-e of goods.
- Companies outside the Simples Nacional, DIFAL, and sales to resellers.
- Return invoices. A partial refund does not cancel the NF-e.
- A fiscal classification for each product variation. A variation uses its parent product's.
- The images of variations, and the order of the gallery.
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

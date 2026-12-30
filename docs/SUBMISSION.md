# Submission to the wordpress.org plugin directory

How the plugin goes from this repository to [wordpress.org/plugins](https://wordpress.org/plugins/). The rules it has to meet, and what proves each one, are in [WORDPRESS_STANDARDS.md](WORDPRESS_STANDARDS.md). Checked against the official pages on 2026-12-29.

## Before sending

| Check | How |
|---|---|
| The plugin does what its page says, and is complete | Guideline 16. This version connects the store, asks for the fiscal data and lists the orders in the Stackin panel; it issues no invoice, and every text says so. Issuing is [#12](https://github.com/stackin-io/stackin-woocommerce/issues/12) |
| No error and no warning | `composer plugin-check` |
| `readme.txt` is valid | the same command, and the [readme validator](https://wordpress.org/plugins/developers/readme-validator/) |
| The tests pass on the supported versions | the checks of `master` on GitHub Actions |
| The package is right | `composer build`, which writes `build/stackin-nfe-for-woocommerce.zip` |
| The security review is done | [#22](https://github.com/stackin-io/stackin-woocommerce/issues/22) |

## Name and slug

- Name: **Stackin NF-e for WooCommerce**. It starts with our brand, and "for WooCommerce" only says what it extends, as the directory accepts.
- Slug: **`stackin-nfe-for-woocommerce`**, the text domain, the folder and the main file. On 2026-12-29 the directory had no plugin with it.
- The directory builds the slug from the name, and "NF-e" would give `stackin-nf-e-for-woocommerce`. The [submission page](https://wordpress.org/plugins/developers/add/) lets the author change the slug once before the review starts. After the approval nobody can.

## Send it

A person does these steps, signed in as `stackinio`, the account of the company. The directory asks for the account of the organization.

1. Open [Add your plugin](https://wordpress.org/plugins/developers/add/) and upload the zip.
2. On the same page, change the slug to `stackin-nfe-for-woocommerce`.
3. Keep the e-mail of the account under watch, spam folder included, and allow `plugins@wordpress.org`.
4. Answer the review in the same e-mail thread. Each correction is a normal pull request here; upload the new zip on the same page. The team aims to answer within 10 business days, and closes a submission that stays 3 months without an answer.

Text for the reviewer, when the form or the e-mail asks what the plugin does:

> Stackin NF-e for WooCommerce connects a WooCommerce store in Brazil to one company at Stackin, a Brazilian service for fiscal documents, and adds the fiscal fields a Brazilian invoice needs (CPF or CNPJ, state registration, number and neighborhood) to the classic and to the block checkout. When an order is paid it issues the NF-e, the Brazilian invoice of goods, through Stackin, and sends the data of the buyer and the products only for that. It also lists the orders of the store, by number and status, in the Stackin panel. Nothing is sent to Stackin before a store manager clicks Connect and approves on a Stackin page (OAuth2 with PKCE); the readme lists what is sent afterwards, with the terms and the privacy policy. No feature is locked behind a payment. To test it, activate it next to WooCommerce and open WooCommerce > Settings > Stackin; the checkout fields and the issuing work after the connection; the homologation environment has no fiscal value. The bundled libraries are MIT, moved to the namespace of the plugin with Strauss. Source and build tools: https://github.com/stackin-io/stackin-woocommerce.

## After the approval

1. Set the Subversion password of `stackinio` in the [account settings of wordpress.org](https://profiles.wordpress.org/me/profile/edit/group/3/?screen=svn-password). It is not the password of the account.
2. Store it once, as "Release" in the [README](../README.md#release) says: the secret `SVN_PASSWORD` of the environment `wordpress-org`.
3. Create the release. Its tag publishes the version and the images of `.wordpress-org/`.
4. Confirm the release when wordpress.org sends an e-mail for it.

## Images

| File | Size | State |
|---|---|---|
| `.wordpress-org/icon-128x128.png`, `icon-256x256.png` | 128x128, 256x256 | ready |
| `.wordpress-org/banner-772x250.png`, `banner-1544x500.png` | 772x250, 1544x500 | ready |
| `.wordpress-org/screenshot-1.png` to `screenshot-3.png` | about 1280 wide | to be taken, see below |

### Screenshots

They are taken in a store with a company of tests in homologation and invented buyer data: no real CPF, CNPJ, name or address. The directory needs one image for each line of the readme, so the section enters `readme.txt`, before the changelog, in the same pull request as the three files.

| File | What it shows |
|---|---|
| `screenshot-1.png` | WooCommerce > Settings > Stackin of a connected store: company, CNPJ, environment, NF-e and Stackin panel |
| `screenshot-2.png` | the block checkout with a billing address in Brazil and the fields filled |
| `screenshot-3.png` | WooCommerce > Settings > Stackin before the connection, with the button and the links to the terms and the privacy policy |

```
== Screenshots ==

1. The settings tab of a connected store, with the company, the environment and what it needs to issue an NF-e.
2. The fiscal fields in the block checkout.
3. The settings tab before the connection. Nothing is sent before you click.
```

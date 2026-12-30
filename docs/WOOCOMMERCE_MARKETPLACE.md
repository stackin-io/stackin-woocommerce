# Submission to the WooCommerce Marketplace

The [Marketplace of WooCommerce.com](https://developer.woocommerce.com/docs/woo-marketplace/) is separate from the plugin directory of wordpress.org: another account, another review, other rules. This page has the texts to paste and where the plugin stands. Checked against the official pages on 2026-12-29.

## Where the plugin stands

| Requirement | State |
|---|---|
| Vendor account, approved by the Woo team | Open. A person applies at [woocommerce.com/partners](https://woocommerce.com/partners/) |
| [Way of charging](https://developer.woocommerce.com/docs/woo-marketplace/monetization-expectations/) | Open. See [Monetization](#monetization) |
| [PHP 7.4 or later](https://developer.woocommerce.com/docs/woo-marketplace/submitting-your-product/) as the minimum | **Not met.** The plugin and the Stackin PHP SDK need PHP 8.1. Ask the Marketplace team whether 8.1 is accepted before submitting |
| The two latest major releases of WordPress and WooCommerce | Met. See [Compatibility](#compatibility) |
| High-performance order storage | Met, declared in `src/Plugin.php` and tested in both storages |
| Accessibility | See [Accessibility](#accessibility) |
| Quality Insights Toolkit: activation, security, PHP compatibility, malware, validation, API and end-to-end tests | Open. It runs with the vendor account |
| No affiliate or upsell link | Met |
| Solves a real problem of the merchant | This version issues no invoice. Submit after [#12](https://github.com/stackin-io/stackin-woocommerce/issues/12) |

## Steps

1. Apply for the vendor account and wait for the approval.
2. Ask the team about the way of charging and about PHP 8.1.
3. In the vendor dashboard, open Submissions, Submit Product, and choose the type **Extension**.
4. Fill in the form with the texts below and upload `build/stackin-nfe-for-woocommerce.zip`.
5. Fix what the automated tests refuse, with **Replace**, and answer the review in the discussion of the submission.

## Vendor profile

| Field | Text |
|---|---|
| Name | Stackin |
| Site | https://stackin.io |
| Support e-mail | support@stackin.io |
| What you do | Stackin is a Brazilian service for fiscal documents. Companies use its API and its dashboard to issue NF-e, the invoice of goods, and NFS-e, the invoice of services. |
| What you want to sell | A connector between WooCommerce stores in Brazil and Stackin, built and maintained by Stackin, the company that operates the service. |

## Product

**Name.** Stackin NF-e for WooCommerce

**Short description.** Connect your store in Brazil to Stackin and ask for CPF, CNPJ and address data at the checkout.

**Long description.**

> **What is Stackin NF-e for WooCommerce?**
>
> It connects your WooCommerce store to your company at Stackin collects, at the checkout, the data that a Brazilian invoice needs, and issues the NF-e of each paid order through Stackin.
>
> **What it does**
>
> - Connects the store in a few clicks: you approve on a Stackin page and choose one company and the environment. There is no key to copy.
> - Asks for the CPF or CNPJ, the state registration, the number and the neighborhood, in the block and in the classic checkout.
> - Checks the digits of the CPF and of the CNPJ, letters included, before the order is placed.
> - Shows in the settings whether the company is ready to issue an NF-e and what is missing.
> - Lists your orders in the Stackin panel by number and status, without data of the buyer.
> - Works next to Brazilian Market on WooCommerce without repeating its fields.
>
> **How to start**
>
> 1. Install and activate the plugin.
> 2. Open WooCommerce > Settings > Stackin and click Connect with Stackin.
> 3. Choose the company and the environment and approve.
>
> **What you need**
>
> A company registered at Stackin, whose plans and prices are set by Stackin, and an admin address with HTTPS.

**Category.** The form shows the list. Prefer the one of accounting, taxes or invoicing; otherwise, store management.

**Images.** [`marketplace/icon-160x160.png`](marketplace/icon-160x160.png) is the icon, and [`marketplace/featured-1792x1100.png`](marketplace/featured-1792x1100.png) is the featured image and goes first. The [screenshots](SUBMISSION.md#screenshots) come after it, with at least 896x550.

**Testing instructions.**

> 1. Use a site with HTTPS and a WooCommerce store whose country is Brazil.
> 2. Register a company at https://app.stackin.io. Homologation is enough: it has no fiscal value.
> 3. Open WooCommerce > Settings > Stackin, click Connect with Stackin, choose the company and homologation, and approve.
> 4. The tab shows the company, the environment and what is missing.
> 5. Place an order with a billing address in Brazil, in the block and in the classic checkout. A CPF with wrong digits is refused.
> 6. Click Open in the Stackin panel. The order is listed with its number and status.
> 7. Click Disconnect. The fields leave the checkout.

## Compatibility

| | WordPress | WooCommerce | PHP | Order storage |
|---|---|---|---|---|
| Latest | 7.2 | 11.4 | 8.5 | HPOS and posts |
| Previous | 7.1 | 11.3 | 8.3 | HPOS and posts |
| Minimum | 6.5 | 8.9 | 8.1 | HPOS and posts |

The whole test suite runs on each row for every pull request, in `.github/workflows/test.yml`. Update `.wp-env.previous.json` when a new major release comes out.

## Accessibility

The Marketplace asks for the [WordPress Accessibility Coding Standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/accessibility/).

| Point | Checked in the code |
|---|---|
| Every field has a visible label | The classic checkout uses `woocommerce_form_field` and the block checkout the additional fields of WooCommerce |
| An error names its field and says what to do | `src/Checkout/FieldRules.php`; in the classic checkout the message carries the id of the field |
| No meaning by colour alone | Every state of the settings tab is a sentence |
| Everything works with the keyboard | Only native buttons, links and fields, with no script of the plugin |
| Headings and tables have a structure | A heading for the section, and a row header in each row |
| A link says where it goes, and none opens another window without saying so | `src/Admin/SettingsTab.php` |
| Contrast and focus | The plugin has no style of its own: they are those of WordPress and of the theme |

Open: a pass with a screen reader on the settings tab and on both checkouts.

## Monetization

The Marketplace refuses a free plugin without a way of charging. For a connector to a service it accepts two:

| Way | What it means here |
|---|---|
| Partnership Agreement | The plugin is listed free and Stackin keeps billing its own service. It is an exception that needs a formal agreement |
| Billing API | Woo bills the subscription and pays the vendor its share. It needs a billing integration that does not exist yet |

A license sold by the Marketplace is not accepted for a service billed outside Woo. Freemium, a free version with a paid upgrade, is meant for plugins that work without an external service, and is sent as two products, the paid one first; the plugin has no paid version.

The company decides the way before the submission. The Partnership Agreement is the one that fits the plugin as it is today.

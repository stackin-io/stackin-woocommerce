=== Stackin NF-e for WooCommerce ===
Contributors: stackinio
Tags: nfe, nota fiscal, invoice, brazil, woocommerce
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects a store in Brazil to Stackin and asks for CPF, CNPJ and address data at the checkout. It does not issue invoices yet.

== Description ==

This is a development version. In WooCommerce > Settings > Stackin you connect the store to one Stackin company and see its environment and what it still needs to issue an NF-e.

Once the store is connected, the checkout asks a buyer in Brazil for the CPF or CNPJ, the state registration, and the number and the neighborhood of the address. A setting makes the CPF or CNPJ optional. The answers stay in your store, in the order and in the account of the customer.

The orders created or changed while the store is connected appear in the Stackin panel with their number and status.

It does not issue invoices.

= What you need =

* A company registered at [Stackin](https://app.stackin.io), with an account of your own. The plugin is free; Stackin is a paid service with its own plans.
* An admin address with HTTPS. A site on localhost can connect too, but receives no notices from Stackin.

== Installation ==

1. Install and activate WooCommerce, then install and activate this plugin.
2. Open WooCommerce > Settings > Stackin and click Connect with Stackin.
3. On the page of Stackin, choose one company and the environment, and approve. Choose homologation to try it: it has no fiscal value.
4. Back in the store, the tab shows the company, the environment and what the company still needs to issue an NF-e.
5. Choose in the same tab whether a buyer in Brazil has to give a CPF or CNPJ.

To connect with an API key instead of the button, define STACKIN_API_KEY in wp-config.php.

== Frequently Asked Questions ==

= Does it issue the NF-e of my orders? =

No. This version connects the store and collects the data. It issues no invoice, so it uses no invoice or credit of your Stackin account.

= Does it work with the block checkout? =

Yes. The same fields appear in the block and in the classic checkout, and the server checks them in both.

= I use Brazilian Market on WooCommerce. Do the fields appear twice? =

No. While that plugin is active, its fields stay in the classic checkout and this plugin adds none there. The block checkout gets the fields of this plugin.

= Where is the access to Stackin kept? =

In the database of your store, encrypted with a key that comes from the security keys of wp-config.php. An API key defined in wp-config.php is not copied to the database.

= How do I end the connection? =

Click Disconnect in the settings tab, or delete the plugin. Both end the access at Stackin. Deleting the plugin also removes its settings. The fiscal data of past orders stays in the orders.

= Can several stores of one multisite network use it? =

A network with several stores is not supported yet.

== External services ==

This plugin connects to Stackin (api.stackin.io and sdk.stackin.io; its panel is at app.stackin.io), the service that will issue the invoices of the store.

* When you click Connect, it sends the name of the site and the address of its admin callback, to register the store and ask for your approval.
* Once the store is connected, it sends the title of the site, a random id of the store and the address that receives the notices of Stackin, so that the store appears in the Stackin panel. It sends them again once a day.
* When the title of the site changes, it sends the new one.
* When an order is created or its status changes in a connected store, it sends the id, the number and the status of the order, with the reason when the payment failed or the order was refunded or moved to the trash, so that the order appears in the Stackin panel.
* It asks Stackin to remove the store when you disconnect, deactivate or delete the plugin.
* When you click Open in the Stackin panel, it asks for a code that works once and sends your browser with it to app.stackin.io.
* When you open the settings tab, it reads the company name, CNPJ and environment, and whether the company can issue.

It sends nothing before you click Connect, and no data of your customers: not their names, documents, contacts or addresses, nor what they bought.

Stackin sets the limits of its service: the production environment, for example, can depend on the plan of the company at Stackin. The plugin locks nothing by itself. Its settings tab shows what Stackin answers.

Service of Stackin: [terms of use](https://app.stackin.io/terms), [privacy policy](https://app.stackin.io/privacy).

== Source code ==

The source code and the build tools are public: [stackin-io/stackin-woocommerce](https://github.com/stackin-io/stackin-woocommerce). Its CONTRIBUTING.md explains how to build this package and how to run the checks. Report a problem in its issues.

The folder vendor-prefixed holds the [Stackin PHP SDK](https://github.com/stackin-io/stackin-php-sdk) and the libraries it needs, all under the MIT license, copied by [Strauss](https://github.com/BrianHenryIE/strauss) into the namespace of the plugin.

== Upgrade Notice ==

= 0.1.0 =
First version. It connects the store and does not issue invoices.

== Changelog ==

= 0.1.0 =
* Development version: plugin foundation, connection to Stackin, the fiscal fields of the checkout and the orders in the Stackin panel.

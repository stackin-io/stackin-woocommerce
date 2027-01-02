=== Stackin NF-e for WooCommerce ===
Contributors: stackinio
Tags: nfe, nota fiscal, invoice, brazil, woocommerce
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.5.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Issues the NF-e of paid orders of a store in Brazil through Stackin, and asks for CPF, CNPJ and address data at the checkout.

== Description ==

When an order is paid, the plugin asks Stackin to issue its NF-e. Stackin builds, signs and sends the document to the SEFAZ; the plugin handles no certificate. The result is in the notes of the order and in the Stackin panel.

It works for companies of the Simples Nacional and the MEI that sell goods to buyers in Brazil. It does not issue NFS-e, and it does not cancel an NF-e.

In WooCommerce > Settings > Stackin you connect the store to one Stackin company and see its environment and what it still needs to issue an NF-e.

Once the store is connected, the checkout asks a buyer in Brazil for the CPF or CNPJ, the state registration, and the number and the neighborhood of the address. A setting makes the CPF or CNPJ optional. The answers are kept in your store, in the order and in the account of the customer, and go to Stackin only in the request that issues the NF-e.

The first time a product is sold, the plugin adds it to the catalog of your company at Stackin, without any fiscal code. You fill in the NCM and the CFOP there; a CFOP with only its last three digits, such as 102, works for buyers in any state. Until then its orders wait: the plugin never guesses a fiscal code.

The images of those products can be synced with the catalog, both ways: the main image and the gallery go to Stackin, and the images added there come to the media library and to the product.

Once the NF-e of an order is authorized, the order screen shows its number, its series and its access key, and a button that downloads the DANFE in PDF.

The orders created or changed while the store is connected appear in the Stackin panel with their number, their status and what is missing.

= What you need =

* A company registered at [Stackin](https://app.stackin.io), with an account of your own. The plugin is free; Stackin is a paid service with its own plans.
* An admin address with HTTPS. A site on localhost can connect too, but receives no notices from Stackin.

== Installation ==

1. Install and activate WooCommerce, then install and activate this plugin.
2. Open WooCommerce > Settings > Stackin and click Connect with Stackin.
3. On the page of Stackin, choose one company and the environment, and approve. Choose homologation to try it: it has no fiscal value.
4. Back in the store, the tab shows the company, the environment and what the company still needs to issue an NF-e.
5. In the same tab, choose whether the NF-e is issued when the order is paid, which address it uses, and whether a buyer in Brazil has to give a CPF or CNPJ.
6. At app.stackin.io, fill in the NCM and the CFOP of the products.

To connect with an API key instead of the button, define STACKIN_API_KEY in wp-config.php.

== Frequently Asked Questions ==

= Does it issue the NF-e of my orders? =

Yes, when the order is paid: its status becomes processing or completed. An order on hold waits. Each NF-e counts in your Stackin plan. To issue only by hand, choose it in the settings tab and use Issue NF-e now in the actions of the order or of the list of orders.

= Can it issue the same order twice? =

Each attempt has a key that Stackin keeps for 24 hours, so a repeated request does not issue again. Before every request the plugin also asks Stackin whether the order already has a valid NF-e. When the outcome stays unknown after six tries, it stops and tells you to write to the support.

= An order was not issued. Why? =

The note of the order and the Stackin panel say what is missing, such as the CPF, part of the address or the fiscal codes of a product. After you correct it, the plugin tries again by itself for about two days. To try at once, or later, use Issue NF-e now or Try the NF-e again in the actions of the order, or Tentar de novo in the Stackin panel. Orders with fees, with taxes added by the store, in another currency or for a buyer abroad are never issued by the plugin.

= The NF-e takes long to be issued. =

WordPress works in the background only when someone visits the site. In a store with few visits, set DISABLE_WP_CRON to true in wp-config.php and have the server call wp-cron.php every minute.

= Does it work with the block checkout? =

Yes. The same fields appear in the block and in the classic checkout, and the server checks them in both.

= I use Brazilian Market on WooCommerce. Do the fields appear twice? =

No. While that plugin is active, its fields stay in the classic checkout and this plugin adds none there. The block checkout gets the fields of this plugin.

= How do the images of the products sync? =

Use Sync the images now in the settings tab, or tick Sync automatically there: a product then syncs when it is saved with other images or another main image, and when it enters the catalog. A file replaced in the same image needs the button. Stackin does not tell the store about a change made there, so use the button to bring it. An item takes up to 10 images, in JPEG, PNG or WebP, and the site needs a public address with HTTPS. The tab lists the products that were not synced and why, up to 20 at a time. The plugin never deletes a file of your media library, and at Stackin it removes only images that your store sent. The images of variations and the order of the gallery are not synced.

= Does a change of a product in the store reach its item at Stackin? =

Only if you tick Changes in the store, in the Products section of the settings tab, and only for products that are already in the catalog. When the name, the SKU or the price of such a product changes, the plugin sends that field and no other. Saving a product without changing them, as a sale that lowers the stock does, sends nothing. A price you remove in the store is not cleared at Stackin, and a variable product has no price of its own to send. When the same field changed at Stackin, the store wins. Turning the option on sends nothing by itself.

= Does a new product of the store enter the catalog at Stackin? =

Only when it is first sold, unless you tick New products, in the Products section of the settings tab, or click Send the products now. With the option ticked, a product that is published and has no item gets one. The button does it for every published product without an item, whatever the option says. The item is created without fiscal codes, and you classify it at Stackin.

= Does an inactive item take a product out of the store? =

Only if you tick Inactive items and click Update the products from Stackin, because Stackin does not tell the store when an item changes. The plugin then takes to draft the published products whose item is inactive, and publishes again only the ones it took to draft, once the item is active. A product you put in draft yourself, or in the trash, is never published by the plugin, and never makes an item inactive.

= Where is the access to Stackin kept? =

In the database of your store, encrypted with a key that comes from the security keys of wp-config.php. An API key defined in wp-config.php is not copied to the database.

= How do I end the connection? =

Click Disconnect in the settings tab, or delete the plugin. Both end the access at Stackin. Deleting the plugin also removes its settings. The fiscal data of past orders stays in the orders.

= Does it work with the export and the erasure of personal data of WordPress? =

Yes. In Tools > Export Personal Data, the export of an e-mail lists, for each order, its number, the CPF or CNPJ of the buyer, and the status and the access key of the NF-e. In Tools > Erase Personal Data, the erasure removes the request kept for the NF-e and the fields that the checkout asked for, in the orders and in the account of the buyer. The access key and the status of the NF-e stay, because the merchant has to keep the fiscal record, and the erasure says so. The anonymization of orders of WooCommerce removes the same data. The plugin also suggests a text for the privacy policy of the site, in Settings > Privacy. The erasure does not reach the data that Stackin already holds.

= Can several stores of one multisite network use it? =

A network with several stores is not supported yet.

== External services ==

This plugin connects to Stackin (api.stackin.io and sdk.stackin.io; its panel is at app.stackin.io), the service that issues the invoices of the store.

* When you click Connect, it sends the name of the site and the address of its admin callback, to register the store and ask for your approval.
* Once the store is connected, it sends the title of the site, a random id of the store and the address that receives the notices of Stackin, so that the store appears in the Stackin panel. It sends them again once a day.
* When the title of the site changes, it sends the new one.
* When an order is created or its status changes in a connected store, it sends the id, the number and the status of the order, with the reason when the payment failed or the order was refunded or moved to the trash, so that the order appears in the Stackin panel.
* When an order waits for the NCM or the CFOP of its products, it sends the name and the SKU of those products and the codes that are missing, so that the Stackin panel shows them.
* When an order is paid, or when you choose Issue NF-e now, it sends what the NF-e needs: the name, CPF or CNPJ, state registration, address, e-mail and phone of the buyer, and the products, quantities, prices, weight, freight, discount and payment method of the order. It then reads the result, and repeats an unanswered request for a few hours.
* When you click Download DANFE (PDF) in an order, it sends the access key of its NF-e and asks for the PDF, which goes to your browser and is not kept.
* The first time a product is sold, it sends its name, SKU and price to the catalog of the company at Stackin.
* When you click Sync the images now, or, with Sync automatically ticked, when the images of a product change or it enters the catalog, it reads the items of the products in the catalog and sends the public addresses of their images, and Stackin downloads them. It downloads the new images of those items from the storage address that Stackin answers, at amazonaws.com. It also asks Stackin to change the main image of an item, and to remove the images sent by your store that you took out of a product or replaced.
* When Changes in the store is ticked and the name, the SKU or the price of a product in the catalog changes, it sends the new value of that field to the item of the product at Stackin.
* When New products is ticked, or when you click Send the products now, it creates at Stackin an item with the name, SKU and price of each published product that has none.
* When you click Update the products from Stackin with Inactive items ticked, it reads the items of the products from Stackin.
* It asks Stackin to remove the store when you disconnect, deactivate or delete the plugin.
* When you click Open in the Stackin panel, it asks for a code that works once and sends your browser with it to app.stackin.io.
* When you open the settings tab, it reads the company name, CNPJ and environment, and whether the company can issue.

It sends nothing before you click Connect. Data of your customers goes only in the request that issues an NF-e.

Stackin sets the limits of its service: the production environment, for example, can depend on the plan of the company at Stackin. The plugin locks nothing by itself. Its settings tab shows what Stackin answers.

Service of Stackin: [terms of use](https://app.stackin.io/terms), [privacy policy](https://app.stackin.io/privacy).

== Source code ==

The source code and the build tools are public: [stackin-io/stackin-woocommerce](https://github.com/stackin-io/stackin-woocommerce). Its CONTRIBUTING.md explains how to build this package and how to run the checks. Report a problem in its issues.

The folder vendor-prefixed holds the [Stackin PHP SDK](https://github.com/stackin-io/stackin-php-sdk) and the libraries it needs, all under the MIT license, copied by [Strauss](https://github.com/BrianHenryIE/strauss) into the namespace of the plugin.

== Upgrade Notice ==

= 0.5.1 =
A product in the catalog can send its name, SKU and price to its item, a new product of the store can enter the catalog, and the product of an inactive item can go to draft. All three are off at first, in the Products section of the settings tab.

= 0.4.0 =
The images of the products sync with the catalog of Stackin, both ways, with a button in the settings tab or automatically if you choose it.

= 0.3.1 =
The order screen now shows the number, the series and the access key of an authorized NF-e, and downloads its DANFE in PDF.

= 0.2.3 =
The Stackin panel now lists the products that an order waits for, and opens only those to be corrected.

= 0.2.2 =
Tentar de novo and Emitir agora of the Stackin panel now work in the store.

= 0.2.1 =
The texts of the plugin now come in Brazilian Portuguese when the language of the site is Português do Brasil.

= 0.2.0 =
It now issues the NF-e of each order when it is paid. To issue only by hand, choose it in WooCommerce > Settings > Stackin before the next sale.

= 0.1.0 =
First version. It connects the store and does not issue invoices.

== Changelog ==

= 0.5.1 =
* Changes in the store, a setting that is off at first, sends the name, the SKU or the price of a product in the catalog to its item when it changes, and only the field that changed.
* New products, a setting that is off at first, and Send the products now give an item to the published products that have none.
* Inactive items, a setting that is off at first, and Update the products from Stackin take to draft the products whose item is inactive.
* A product is linked to one item for each company and environment.

= 0.4.0 =
* Sync the images now, in the settings tab: the main image and the gallery of the products in the catalog go to Stackin, and the images added there come to the store.
* Sync automatically, a setting that is off at first, syncs a product when its images change in the store and when it enters the catalog.
* A copy of a product no longer shares the item of the original at Stackin.

= 0.2.3 =
* An order that waits for the NCM or the CFOP of its products tells the Stackin panel which products and codes are missing, so that the panel opens only those to be edited or classified.
* An order already on hold tells it the next time the plugin tries the NF-e, or when you choose Tentar de novo in the panel.

= 0.2.2 =
* Tentar de novo and Emitir agora in the orders of the Stackin panel reach the store, which tries the NF-e and answers the panel also when nothing changed.
* A notice of Stackin starts the background work at once, also in a store with few visits.

= 0.2.1 =
* Brazilian Portuguese translation inside the plugin: settings, checkout fields, order actions, notices and the reasons an order waits. It is used when the language of the site is Português do Brasil.
* An order already on hold keeps its old text until the plugin looks at it again.

= 0.2.0 =
* Issues the NF-e when the order is paid, without issuing the same order twice.
* Issue NF-e now and Try the NF-e again, in the order and in the list of orders.
* Orders that wait say what is missing, and are tried again for about two days.
* New products enter the catalog of the company at Stackin.

= 0.1.0 =
* Development version: plugin foundation, connection to Stackin, the fiscal fields of the checkout and the orders in the Stackin panel.

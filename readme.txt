=== Wareferry for Huboo ===
Contributors: davefx
Tags: woocommerce, fulfillment, huboo, warehouse, tracking
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 10.0
WC tested up to: 11.3
Stable tag: 0.1.3
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Send WooCommerce orders to Huboo, keep your stock in sync and track every parcel, without giving Huboo access to your store.

== Description ==

Wareferry connects your WooCommerce store with Huboo, using your own Huboo account. Your stock sits in Huboo's warehouses; the plugin sends each order there, and Huboo picks, packs and ships it.

I built it because most fulfilment connectors work the other way round: they ask for your WooCommerce API keys and then read your whole store. Wareferry pushes each order to Huboo with only the fields needed to ship it. Huboo never gets credentials to your store.

**Heads-up:** the plugin is written against Huboo's official API documentation and tested against scripted API answers, but it has not been run against a Huboo account yet. On development sites it uses a simulated warehouse automatically.

= Free version =

No order limits, no trial period.

* Your own Huboo API token, sandbox or production, with a connection test.
* Your Huboo account's default shipping service, or another one by name.
* A "Fulfilled by" selector on products and variations, and an optional SKU override for Huboo. Products are matched by their Item SKU in Huboo, by bundle SKU or by identifier.
* Send an order from the order screen; Huboo's answer is checked in the background.
* Huboo order number, carrier and tracking number on the order (one per parcel), and cancellation until Huboo starts picking the order.
* Tracking number and link in the customer emails and in My Account, and for Advanced Shipment Tracking or WooCommerce Shipment Tracking if you use them.
* A "Fulfilled by" column and filter on the products list, and "Fulfilled by" in bulk edit.
* Masked request log (no personal data or secrets) for troubleshooting, and a section in WooCommerce → Status.

= Several fulfillers in one store =

Wareferry is a family of plugins, one per fulfiller (Huboo, ShipBob, JD Logistics, WINIT and more to come). With more than one active, they work as one: a single fulfilment panel on each order, a single orders column, a warning if products are left assigned to a fulfiller whose plugin is gone, and Tools → "Wareferry: switch fulfiller" to move products from one fulfiller to another with a preview.

= Pro =

For stores that ship in volume:

* Automatic sending when an order reaches a status, bulk actions and tracking updates every two hours.
* Stock sync every hour from Huboo's available quantities (across every Huboo site, or in one country), minus orders Huboo has not received yet, with a minimum shelf life to sell for batch-tracked products.
* Batches and best-before dates: per-product panel, a batch report with CSV export, a weekly "batches expiring" email, an optional "Best before" date on product pages, and traceability (which batch each order received, with a recall search).
* Routing rules when a product is stocked at more than one fulfiller (by country, by stock, by priority), a "partially shipped" email, scheduled switches and re-sending of unpicked orders.
* Product registration at Huboo from WooCommerce (title, weight, image, barcodes, customs data, batch tracking).

= What Huboo's API does not offer =

So the plugin cannot offer it either: a list of shipping services to choose from, cost estimates before sending, choosing which Huboo site ships an order, tracking history and delivery confirmation (Huboo reports when a parcel is dispatched, with its carrier and tracking number).

= Compatibility =

* WooCommerce High-Performance Order Storage (HPOS) and the legacy order storage.
* WooCommerce Cart and Checkout blocks.
* Translations: Spanish.

= Disclaimer =

Wareferry for Huboo is an independent project. It is not affiliated with, endorsed by or sponsored by Huboo. "Huboo" is used only to describe what the plugin connects to.

== External services ==

The "More plugins" link at the bottom of this plugin's settings (WooCommerce > Settings > Integration) lists the author's other plugins from a list included in this plugin; nothing is downloaded. When an administrator opens it, the browser shows those plugins' icons from WordPress.org (ps.w.org), as WordPress's own plugin installer does.

== Frequently Asked Questions ==

= What do I need from Huboo? =

A Huboo account with stock in its warehouses, and an API token. In your Huboo dashboard, click your account name, open Account details and create a key under API keys. Huboo shows the token only once, and it expires one year after you create it, so set yourself a reminder to replace it.

= How do I try it without a Huboo account? =

Huboo offers self-serve sandbox accounts (client-portal.sandbox.huboo.io) with their own tokens; Huboo support adds test stock on request. Without any account, sites whose environment type is `local` or `development` use a simulated warehouse; you can turn it on elsewhere with `define( 'WFHUBOO_MOCK_API', true );` in `wp-config.php`. Never use it on a live store: simulated orders are not shipped.

= Does it work with HPOS? =

Yes. The plugin declares compatibility with High-Performance Order Storage and only reads and writes order data through the WooCommerce order API.

= Does Huboo get access to my store? =

No. Huboo's own WooCommerce channel asks for read/write API keys to your store, which lets it read all your orders and customers. This plugin works the other way round: your store sends each order to Huboo, and Huboo never gets credentials to your store.

= What data is sent to Huboo? =

Only what is needed to ship an order that goes to Huboo: the recipient's name and address, the email and the phone only if you turn each on, and the SKUs, quantities and unit prices (Huboo requires a sales value per line). Customer notes, other orders, other customers and your order history are never sent.

= My products are not found in Huboo. =

The plugin looks each SKU up as the product's Item SKU in Huboo, then as a bundle SKU, and otherwise sends it as the product identifier. Make the WooCommerce SKU match one of those in Huboo, or set the Huboo SKU override on the product.

== Changelog ==

= 0.1.3 =
* Pro: fixed a fatal error ("Class WC_Email not found") that could stop the Pro version from loading.
* On local and development sites, the settings screen and the connection test say when the simulated warehouse is in use and how to turn it off, and its warehouse and service lists are no longer kept after switching to the real API.
* The "More plugins" list is included in the plugin: nothing is downloaded from davefx.com any more.
* An order check that finds the same state again no longer adds an order note.
* The fulfiller assigned to each order line is no longer shown as item meta on the order screen.
* Pro: the batches panel shows only on products this plugin handles, with a Warehouse column when the batches are in more than one warehouse.
* Pro: the batch report names variations in plain text.

= 0.1.2 =
* When the store cancels or fully refunds an order already sent, the plugin asks Huboo to cancel it too.
* The site administrator gets an email when Huboo rejects an order (filter `wfhuboo_failure_notice_recipient` to change or turn off the recipient).
* An unexpected error while sending an order no longer leaves it stuck: it is checked again like a connection error.
* Pro: one order that fails during the scheduled tracking sync no longer stops the others.
* Pro stock sync: an incomplete or malformed stock answer from Huboo stops the sync and changes nothing, instead of setting products to 0.
* Pro stock sync: orders cancelled at the warehouse while still open in the store count as pending; refunded units do not.
* Pro stock sync: the stock is moved by the difference, so a sale made while the sync runs is not given back; products are saved only when their batches change; only one run at a time, and a run that reads too slowly writes nothing.
* The styles of the "More plugins" list are loaded with wp_add_inline_style() instead of a <style> tag.

= 0.1.1 =
* Optional "Order reference prefix" setting: goes before the order number in the reference sent to the warehouse, so stores that share one warehouse account, or a reinstalled store numbering again, do not have orders rejected as duplicates.

= 0.1.0 =
* First release: Huboo API client (orders, status, tracking, cancellation, sites, stock by country and batch, shipped batches, product registration), privacy text, Spanish translation.

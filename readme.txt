=== Wareferry for 4PX ===
Contributors: davefx
Tags: woocommerce, fulfillment, 4px, overseas warehouse, tracking
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 10.0
WC tested up to: 11.3
Stable tag: 0.1.3
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Send WooCommerce orders to your 4PX overseas warehouse, keep your stock in sync and track every parcel, without giving 4PX access to your store.

== Description ==

Wareferry connects your WooCommerce store with your 4PX (递四方) overseas warehouse, using the app you create on 4PX's open platform. Your stock sits in the 4PX warehouse; the plugin sends each order there as an outbound order, and 4PX picks, packs and ships it.

I built it because most fulfilment connectors work the other way round: they ask for your WooCommerce API keys and then read your whole store. Wareferry pushes each order to the warehouse with only the fields needed to ship it. 4PX never gets credentials to your store, and your 4PX keys never leave it.

**Heads-up:** the plugin is written against 4PX's official API documentation and tested against scripted API answers, but it has not been run against a 4PX account yet. On development sites it uses a simulated warehouse automatically.

= Free version =

No order limits, no trial period.

* Your own 4PX AppKey and AppSecret, test or production, with a connection test.
* Your warehouse and delivery method, chosen from the lists 4PX gives.
* A "Fulfilled by" selector on products and variations, and an optional SKU override for 4PX.
* Send an order from the order screen; 4PX's answer is checked in the background.
* 4PX order number, carrier and tracking numbers on the order, tracking history on demand, and cancellation until 4PX picks the order.
* Tracking number and link in the customer emails and in My Account, and for Advanced Shipment Tracking or WooCommerce Shipment Tracking if you use them.
* A "Fulfilled by" column and filter on the products list, and "Fulfilled by" in bulk edit.
* Masked request log (no personal data or secrets) for troubleshooting, and a section in WooCommerce → Status.

= Several fulfillers in one store =

Wareferry is a family of plugins, one per fulfiller (4PX, JD Logistics, WINIT, ShipBob and more to come). With more than one active, they work as one: a single fulfilment panel on each order, a single orders column, a warning if products are left assigned to a fulfiller whose plugin is gone, and Tools → "Wareferry: switch fulfiller" to move products from one fulfiller to another with a preview.

= Pro =

For stores that ship in volume:

* Automatic sending when an order reaches a status, bulk actions, tracking updates every two hours and, optionally, order completion on delivery.
* Stock sync every hour from 4PX's available stock per batch, minus orders 4PX has not received yet, with a minimum shelf life to sell.
* Batches and expiry dates: per-product panel, a batch report with CSV export, a weekly "batches expiring" email, an optional "Best before" date on product pages, and traceability (which batch each order received, with a recall search).
* Several 4PX warehouses chosen by destination country.
* Routing rules when a product is stocked at more than one fulfiller (by country, by stock, by priority), a "partially shipped" email, scheduled switches and re-sending of unpicked orders.
* Cost estimate before sending, from 4PX's own price calculator, and SKU registration at 4PX from WooCommerce.

= Compatibility =

* WooCommerce High-Performance Order Storage (HPOS) and the legacy order storage.
* WooCommerce Cart and Checkout blocks.
* Translations: Spanish; Chinese (draft).

= Disclaimer =

Wareferry for 4PX is an independent project. It is not affiliated with, endorsed by or sponsored by 4PX. "4PX" is used only to describe what the plugin connects to.

== External services ==

The "More plugins" link at the bottom of this plugin's settings (WooCommerce > Settings > Integration) lists the author's other plugins from a list included in this plugin; nothing is downloaded. When an administrator opens it, the browser shows those plugins' icons from WordPress.org (ps.w.org), as WordPress's own plugin installer does.

== Frequently Asked Questions ==

= What do I need from 4PX? =

A 4PX account with stock in a 4PX overseas warehouse, and an app on 4PX's open platform (open.4px.com) with the overseas warehouse service. Creating the app needs 4PX's identity check and contract; 4PX support enables the overseas warehouse service for it. The plugin uses your own contract and keys.

= How do I try it without a 4PX account? =

Sites whose environment type is `local` or `development` use a simulated warehouse; you can turn it on elsewhere with `define( 'WF4PX_MOCK_API', true );` in `wp-config.php`. Never use it on a live store: simulated orders are not shipped.

= Does it work with HPOS? =

Yes. The plugin declares compatibility with High-Performance Order Storage and only reads and writes order data through the WooCommerce order API.

= What data is sent to 4PX? =

Only what is needed to ship an order that goes to the warehouse: the recipient's name and address, the phone (4PX's terms ask for it; you can turn it off), the email only if you turn it on, and the SKUs and quantities. No prices. Other orders, other customers and your order history are never sent.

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
* When the store cancels or fully refunds an order already sent, the plugin asks 4PX to cancel it too.
* The site administrator gets an email when 4PX rejects an order (filter `wf4px_failure_notice_recipient` to change or turn off the recipient).
* An unexpected error while sending an order no longer leaves it stuck: it is checked again like a connection error.
* Pro: one order that fails during the scheduled tracking sync no longer stops the others.
* Pro stock sync: an incomplete or malformed stock answer from 4PX stops the sync and changes nothing, instead of setting products to 0.
* Pro stock sync: orders cancelled at the warehouse while still open in the store count as pending; refunded units do not.
* Pro stock sync: the stock is moved by the difference, so a sale made while the sync runs is not given back; products are saved only when their batches change; only one run at a time, and a run that reads too slowly writes nothing.
* Stock checks by SKU read every page of the answer, not only the first.
* The styles of the "More plugins" list are loaded with wp_add_inline_style() instead of a <style> tag.

= 0.1.1 =
* Optional "Order reference prefix" setting: goes before the order number in the reference sent to the warehouse, so stores that share one warehouse account, or a reinstalled store numbering again, do not have orders rejected as duplicates.

= 0.1.0 =
* First release: 4PX API client (outbound orders, status, tracking, cancellation, warehouses, delivery methods, stock by batch with expiry, shipped batches, cost estimate, SKU registration), privacy text, Spanish and Chinese (draft) translations.

=== Wareferry for Quivo ===
Contributors: davefx
Tags: woocommerce, fulfillment, quivo, warehouse, tracking
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 10.0
WC tested up to: 11.3
Stable tag: 0.1.3
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Send WooCommerce orders to Quivo, keep your stock and lots in sync and track every parcel, without giving Quivo access to your store.

== Description ==

Wareferry connects your WooCommerce store with Quivo, using your own Quivo account. Your stock sits in Quivo's warehouses; the plugin sends each order there, and Quivo picks, packs and ships it.

I built it because most fulfilment connectors work the other way round: they connect to your store and read its orders from there. Wareferry pushes each order to Quivo with only the fields needed to ship it, through Quivo's own API and with an API credential you create yourself. Quivo never gets credentials to your store.

**Heads-up:** the plugin is written against Quivo's official API documentation (its public OpenAPI file and developer guides) and tested against scripted API answers, but it has not been run against a Quivo account yet. On development sites it uses a simulated warehouse automatically.

= Free version =

No order limits, no trial period.

* Your own Quivo API credential (client ID and secret), sandbox or production, with a connection test.
* Let Quivo choose the warehouse, or pick one of yours; shipping follows the rules Quivo has for your account.
* A "Fulfilled by" selector on products and variations, and an optional SKU override for Quivo.
* Send an order from the order screen; Quivo's answer is checked in the background, and orders Quivo cannot start (for example, out of stock) are flagged with Quivo's reason.
* Quivo order number and carrier tracking on the order (also when Quivo splits it across warehouses or parcels), tracking history on demand, and cancellation until Quivo hands the order to the carrier.
* Tracking number and link in the customer emails and in My Account, and for Advanced Shipment Tracking or WooCommerce Shipment Tracking if you use them.
* A "Fulfilled by" column and filter on the products list, and "Fulfilled by" in bulk edit.
* Masked request log (no personal data or secrets) for troubleshooting, and a section in WooCommerce → Status.

= Several fulfillers in one store =

Wareferry is a family of plugins, one per fulfiller (Quivo, ShipBob, JD Logistics, WINIT and more to come). With more than one active, they work as one: a single fulfilment panel on each order, a single orders column, a warning if products are left assigned to a fulfiller whose plugin is gone, and Tools → "Wareferry: switch fulfiller" to move products from one fulfiller to another with a preview.

= Pro =

For stores that ship in volume:

* Automatic sending when an order reaches a status, bulk actions, tracking updates every two hours and, optionally, order completion on delivery.
* Stock sync every hour from Quivo's available quantities, minus orders Quivo has not received yet, with a minimum shelf life to sell for products with expiry dates.
* Lots and expiry dates: per-product panel, a lot report with CSV export, a weekly "lots expiring" email, an optional "Best before" date on product pages, and traceability (which lot each order received, with a recall search).
* Several Quivo warehouses chosen by destination country.
* Routing rules when a product is stocked at more than one fulfiller (by country, by stock, by priority), a "partially shipped" email, scheduled switches and re-sending of unpicked orders.
* Product registration at Quivo from WooCommerce (weight, size, barcodes, customs data, lot and expiry tracking).

= Compatibility =

* WooCommerce High-Performance Order Storage (HPOS) and the legacy order storage.
* WooCommerce Cart and Checkout blocks.
* Translations: Spanish.

= Disclaimer =

Wareferry for Quivo is an independent project. It is not affiliated with, endorsed by or sponsored by Quivo or ANCLA & LOGSTA. "Quivo" is used only to describe what the plugin connects to.

== External services ==

The "More plugins" link at the bottom of this plugin's settings (WooCommerce > Settings > Integration) lists the author's other plugins from a list included in this plugin; nothing is downloaded. When an administrator opens it, the browser shows those plugins' icons from WordPress.org (ps.w.org), as WordPress's own plugin installer does.

== Frequently Asked Questions ==

= What do I need from Quivo? =

A Quivo merchant account with stock in its warehouses, and an API credential. An Account Admin creates it in The Connector, under Admin → API Credentials, without asking Quivo for approval. The plugin uses your own contract and credential.

= My credential stopped working. Why? =

Quivo credentials expire one year after they are created, and Quivo reminds you before that. Rotate the credential in The Connector and paste the new client ID and secret into the plugin settings. A credential also works only in the environment (sandbox or production) where it was created.

= How do I try it without a Quivo account? =

Quivo has a sandbox with its own accounts and credentials; ask Quivo for access. Without any account, sites whose environment type is `local` or `development` use a simulated warehouse; you can turn it on elsewhere with `define( 'WFQUIVO_MOCK_API', true );` in `wp-config.php`. Never use it on a live store: simulated orders are not shipped.

= Does it work with HPOS? =

Yes. The plugin declares compatibility with High-Performance Order Storage and only reads and writes order data through the WooCommerce order API.

= Does Quivo get access to my store? =

No. With this plugin your store sends each order to Quivo through Quivo's API, using a credential that only lets the plugin talk to your Quivo account. Quivo never receives a key, password or connection to your store.

= What data is sent to Quivo? =

Only what is needed to ship an order that goes to Quivo: the recipient's name, company and address, the email and the phone only if you turn each of them on, the customer's note for the warehouse, and the SKUs, quantities and product names. No prices are sent with orders. Other orders, other customers and your order history are never sent.

= Can I get a shipping cost estimate before sending? =

Not with Quivo. Quivo's API only estimates the price of a shipping label for a parcel, not the cost of fulfilling an order, so the plugin does not offer an estimate.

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
* When the store cancels or fully refunds an order already sent, the plugin asks Quivo to cancel it too.
* The site administrator gets an email when Quivo rejects an order (filter `wfquivo_failure_notice_recipient` to change or turn off the recipient).
* An unexpected error while sending an order no longer leaves it stuck: it is checked again like a connection error.
* Pro: one order that fails during the scheduled tracking sync no longer stops the others.
* Pro stock sync: an incomplete or malformed stock answer from Quivo stops the sync and changes nothing, instead of setting products to 0.
* Pro stock sync: orders cancelled at the warehouse while still open in the store count as pending; refunded units do not.
* Pro stock sync: the stock is moved by the difference, so a sale made while the sync runs is not given back; products are saved only when their batches change; only one run at a time, and a run that reads too slowly writes nothing.
* The styles of the "More plugins" list are loaded with wp_add_inline_style() instead of a <style> tag.

= 0.1.1 =
* Optional "Order reference prefix" setting: goes before the order number in the reference sent to the warehouse, so stores that share one warehouse account, or a reinstalled store numbering again, do not have orders rejected as duplicates.

= 0.1.0 =
* First release: Quivo API client (OAuth 2.0 API credentials, orders, status, tracking, cancellation, warehouses, stock by lot, shipped lots, product registration), privacy text, Spanish translation.

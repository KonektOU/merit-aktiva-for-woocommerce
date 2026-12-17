=== Merit Aktiva for WooCommerce ===
Contributors: konekt
Tags: woocommerce, merit aktiva, accounting, invoices, stock
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
WC requires at least: 8.0
WC tested up to: 11.3
Stable tag: 1.6.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Connects WooCommerce with Merit Aktiva: orders go to Merit as invoices, and stock and products come back.

== Description ==

Merit Aktiva for WooCommerce keeps a WooCommerce shop and a Merit Aktiva company in step.

* **Invoices** – orders are sent to Merit Aktiva as sales invoices when they reach the chosen order status, with the payment and the shipping cost included. Cancelled orders can be deleted from Merit as well.
* **Stock** – stock levels are read from one or more Merit warehouses on a schedule, optionally shown per warehouse on the product page, and checked against Merit at checkout (classic and block checkout).
* **Products** – WooCommerce products that Merit does not know yet can be created there as items.
* **Taxes and payment methods** – WooCommerce tax rates and payment gateways are mapped to their Merit counterparts.
* **Setup wizard** – a guided first-run setup for the API keys and the most important settings.

The plugin supports WooCommerce's High-Performance Order Storage (HPOS) and the cart and checkout blocks.

= Requirements =

* WordPress 6.5 or newer
* WooCommerce 8.0 or newer
* PHP 7.4 – 8.4
* A Merit Aktiva company with API access (API ID and API key)

== Installation ==

1. Upload the plugin to `wp-content/plugins/` and activate it.
2. Follow the setup wizard, or open WooCommerce → Settings → Integration → Merit Aktiva.
3. Enter the API ID and API key from Merit Aktiva and choose the order status that sends an invoice.

== Changelog ==

= 1.6.0 =
* Compatible with PHP 8.4.
* Requires WordPress 6.5, WooCommerce 8.0 and PHP 7.4; declares the WooCommerce versions it is tested with.
* SkyVerge plugin framework 6.2.5.
* Estonian translation brought up to date with the settings and the setup wizard.
* Warehouse names and stock counts on the product page are no longer passed through translation.
* The setup wizard is built at init.
* Fix: the plugin built a second copy of its integration on every request, so admin notices, the coupon gift card option and settings saves ran twice, and invoices or credit notes could be sent to Merit twice.
* Fix: a rate not matched up on the settings screen fell back to a fixed Merit tax id of 20% VAT. The Merit tax is now found by the row's own rate, from the account's own list, and the settings screen offers that tax for every rate not yet matched.
* Fix: credit notes for refunds that carried tax went to Merit with no tax on their rows, and Merit refused them.

= 1.5.3 =
* The setup wizard's dropdowns sit under their labels.

= 1.5.2 =
* Setup wizard tidied.

= 1.5.1 =
* API requests are signed exactly as Merit receives them.

= 1.5.0 =
* Onboarding wizard.

= 1.4.0 =
* Settings split into tabs; the payment and tax mappings survive being saved.

= 1.3.2 =
* The cart is checked against Merit stock on the block checkout too.

= 1.3.1 =
* Works on the HPOS orders screen.
* SkyVerge plugin framework 6.2.4.
* Clear notice when Merit refuses the connection.
* PHP 8 compatibility fixes.

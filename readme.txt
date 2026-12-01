=== Bisket Partners for WooCommerce ===
Contributors: bisket
Tags: affiliate, influencer, creators, commission, gifting
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Credit creators for the sales they bring to your WooCommerce store, and turn their approved gift picks into free orders.

== Description ==

Bisket Partners lets your store pay creators a commission on the sales they bring in, and send them free product for campaigns. This plugin connects your WooCommerce store to your Bisket Partners account.

**Credit for sales**

* When a shopper arrives from a creator's link, the plugin keeps the link's code in a first-party cookie for 90 days.
* At checkout (classic or block checkout) the code is saved on the order.
* When an order is placed, paid, changes status or is refunded, the plugin sends the order's totals, coupon codes and link code to Bisket in the background, so checkout is never slowed down.
* Bisket keeps only the orders a creator brought in: orders that used their coupon code, or that came from their link within your program's credit window.
* Your customers' names, email addresses, phone numbers and addresses are never sent.

**Gifting**

* Your published products are sent to Bisket once a day, so you can choose which ones creators may pick for a campaign.
* Every 15 minutes the plugin asks Bisket for gifts you approved and makes each one as a free order marked "Bisket gift", shipped to the address the creator agreed to share with your store for that order.
* The gift order's status, and tracking from WooCommerce Shipment Tracking or Advanced Shipment Tracking if you use either, go back to Bisket as you ship it. Marking the order Completed counts as shipped.
* Gift orders are never sent as sales and never earn a commission.

You need a Bisket Partners brand account to use this plugin.

== External services ==

This plugin connects to Bisket (https://bisket.io), the service that runs Bisket Partners. All requests go to partners.bisket.io. Nothing is sent until you save a key ID and secret on the settings page.

**Orders (sent when an order is placed, paid, changes status or is refunded)**

For each order the plugin sends:

* the WooCommerce order ID and order number
* the date the order was placed
* the currency
* the subtotal after discounts (before tax and shipping) and the order total
* the refunded amount (refunded items, not counting tax and shipping)
* the coupon codes used
* the creator link code saved on the order, if there is one
* whether the order is cancelled (a cancelled or failed order counts as cancelled)
* whether this was the shopper's first order (yes, no, or unknown)

To work out "first order", the plugin looks at the store's own past orders for the same customer account or billing email. That lookup stays in your store: the shopper's account, email, name and addresses are never sent. Orders that are still unpaid or in checkout draft are not sent until their status changes. Gift orders are never sent as orders. If Bisket can't be reached, the plugin tries again up to 5 times.

**Products (sent once a day, and when you click "Send products now")**

Up to 500 published simple and variable products: each product's ID, name, image link, price and whether it's in stock, plus up to 50 variations per product (ID, name, price, in stock), and your store currency.

**Gifts (checked every 15 minutes, and when you click "Check for gift orders now")**

The plugin asks Bisket for gifts you approved. For each gift it receives the products and quantities, the campaign name, and the creator's name and shipping address, which the creator agreed to share with your store for that order. The plugin uses these to make the free gift order.

For each gift order it sends back the gift ID, the WooCommerce order ID and number, the order status, and tracking (carrier, tracking number and tracking link) if a shipment tracking plugin added it. If a gift order can't be made (for example, a product is out of stock), it sends the gift ID and a short reason instead.

**Connection check**

"Check connection" sends an empty list of orders, so Bisket can confirm your key. Nothing is saved.

**With every request**

Every request carries your key ID, a signature made with your secret and the current time, and the plugin version. Your secret itself is never sent.

**Cookie**

When a shopper arrives from a creator's link (a link with `?bsk=`), the plugin sets a first-party cookie named `_bisket_click` that holds only the link's code, for 90 days. On pages served from a cache, a small script on the page sets the same cookie. The cookie is set only after a key is saved. The code is saved on the order at checkout and sent with it, as above.

Bisket terms of service: https://bisket.io/terms
Bisket privacy policy: https://bisket.io/privacy

The plugin also adds suggested text for your store's privacy policy under Settings > Privacy.

== Installation ==

1. In your WordPress admin, go to Plugins > Add New Plugin, search for "Bisket Partners", then click Install Now and Activate. WooCommerce must be installed and active.
2. On your Bisket Partners Store page, create a WooCommerce key.
3. Go to WooCommerce > Bisket Partners, paste the key ID and secret, and click Save Changes.
4. Click Check connection. You should see "Connected. Bisket accepted your key."
5. For each creator, create a coupon in Marketing > Coupons with the same code you gave them in Bisket.

== Frequently Asked Questions ==

= Do I need a Bisket account? =

Yes. You need a Bisket Partners brand account to create the key the plugin uses.

= Does Bisket get my customers' details? =

No. The plugin never sends your customers' names, email addresses, phone numbers or addresses. It sends order totals, coupon codes and the creator link code. See "External services" above for the full list.

= Does it slow down checkout? =

No. Orders are sent in the background after checkout, using WooCommerce's Action Scheduler.

= Does it work with block checkout and High-Performance Order Storage? =

Yes, it works with both the classic and block checkout, and with High-Performance Order Storage.

= Does it work with page caching? =

Yes. On pages served from a cache, a small script keeps the creator's link code.

= Do gift orders cost me anything or count as sales? =

Gift orders are made at no charge and are never sent to Bisket as sales, so they never earn a commission.

= Who can change the settings? =

Anyone who can manage WooCommerce (store owners and shop managers).

= What happens when I delete the plugin? =

Its settings and scheduled jobs are removed. Your orders keep the creator link code and gift ID saved on them.

== Screenshots ==

1. The settings page, where you paste your key ID and secret and check the connection.
2. The Gifting section, with buttons to send products and check for gift orders now.
3. A free gift order marked "Bisket gift" in WooCommerce > Orders.

== Changelog ==

= 1.1.2 =
* Works with cookie consent plugins that use the WP Consent API: the link cookie waits for the shopper's marketing consent.

= 1.1.1 =
* The link cookie is set only once a key is saved.
* Shop managers can now save the settings page.
* Adds suggested privacy policy text.
* Deleting the plugin removes its settings and scheduled jobs.
* Declares support for block checkout.
* The settings page can be translated.

= 1.1.0 =
* Gifting: sends your products to Bisket, makes free "Bisket gift" orders for creators, and reports their status and tracking.
* Gift orders are never sent as sales.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.1.2 =
The link cookie now waits for the shopper's marketing consent when your store uses a WP Consent API consent plugin.

= 1.1.1 =
Shop managers can save the settings, the link cookie waits for a saved key, and deleting the plugin cleans up after itself.

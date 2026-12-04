=== TrueTracked: Ad Attribution & Server-Side Tracking ===
Contributors: truetracked
Tags: woocommerce, attribution, conversion tracking, server-side tracking, conversions api
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.3.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Ad attribution and server-side conversion tracking for WordPress and WooCommerce. See which ads really drive revenue.

== Description ==

TrueTracked shows which ads, campaigns and channels bring in your orders and leads, using first-party tracking, so far less data is lost to ad blockers and browser privacy limits. See ROAS, profit and the full customer journey per campaign and ad, in one dashboard. It also sends your conversions server-side, directly to your ad platforms (Meta Ads, Google Ads, TikTok Ads and more), so their algorithms get better data.

This plugin connects your site to your TrueTracked account:

* Loads the TrueTracked script on every page and records page views, ad click ids and UTMs.
* Picks up the email visitors type into any form (contact, newsletter, checkout) and the email of customers who log in, to connect their visits across devices.
* With WooCommerce: records product views, add to cart, checkout and purchases, and sends every paid (or on-hold) order to TrueTracked from your server, so orders are counted even when the browser blocks tracking.
* Sends your product catalog (names, images, prices, costs) for product and profit reports.
* If the tracking domain can't be reached, events are sent through your own site instead.

Works with the WooCommerce Cart and Checkout blocks and the classic checkout, and with High-Performance Order Storage.

A TrueTracked account is required (paid plans with a 14-day free trial). You can create one when you connect.

== Installation ==

1. Install and activate the plugin.
2. Go to Settings > TrueTracked and click "Connect to TrueTracked".
3. Sign in (or create an account), pick your workspace, and you are sent back to WordPress. Tracking starts right away.

Your site must use https.

== Frequently Asked Questions ==

= Does it work without WooCommerce? =

Yes. On a site without WooCommerce it records page views and ad clicks, and picks up emails typed into forms. Store tracking turns on by itself when WooCommerce is active.

= Are my own visits tracked? =

Not by default: logged-in administrators and shop managers are skipped. You can change the list on the settings page.

= Will it slow down my site? =

The script loads asynchronously. Orders and products are sent in the background with WooCommerce's Action Scheduler, so checkout never waits on TrueTracked.

== Screenshots ==

1. TrueTracked's purchases, ROAS and profit per campaign, built from your WooCommerce orders, next to what Meta reports (sample data).
2. Click any number to see the orders behind it, then follow each customer's journey from the first ad to the purchase (sample data).
3. Every order is sent from your server, matched to its ad, and with TrueSignal on, sent to your ad platforms once (sample data).
4. One click to connect: the plugin's settings page in WordPress.
5. Your WooCommerce sales, matched to every ad. 14-day free trial, no credit card.

== External services ==

This plugin connects your site to TrueTracked (https://truetracked.com), an ad attribution and server-side conversion tracking service. It sends nothing until you click Connect on the settings page.

After you connect:

* Every page loads the TrueTracked script from t.ttrkd.com (or from your own tracking domain, if you set one up in TrueTracked). The script sends page views, product views, cart and checkout events, and email addresses visitors type into forms, together with the visitor's IP address, browser details, the page address and referrer, and advertising cookies such as _fbp and _ga, to TrueTracked.
* When an order is paid (or placed on hold for bank transfer, cheque or cash on delivery), the plugin sends the order to t.ttrkd.com from your server: items, totals, customer email, phone, name and address, IP address and user agent, the payment method, and the TrueTracked visitor id.
* When such an order is later refunded, cancelled, edited or marked paid, the plugin sends its new state to t.ttrkd.com.
* When a customer logs in or creates an account, their email address and user id are sent to TrueTracked with their page events, to connect their visits across devices.
* When the plugin is deactivated, activated or deleted, it tells app.truetracked.com.
* After connecting, and whenever a product changes, the plugin sends product data (names, prices, costs, stock, image addresses) to app.truetracked.com.
* Connecting, disconnecting and a daily status check (plugin, WordPress and WooCommerce versions) talk to app.truetracked.com.
* If you turn on Meta, Google, TikTok or other conversion destinations in your TrueTracked account, TrueTracked forwards these events to those platforms for you.
* When a visitor's browser blocks t.ttrkd.com, their events are sent through a path on your own site, and your server forwards them to t.ttrkd.com.

TrueTracked terms of service: https://truetracked.com/terms-of-service
TrueTracked privacy policy: https://truetracked.com/privacy-policy

== Changelog ==

= 0.3.3 =
* Security: the ad blocker fallback forwards only the known event fields, each one sanitized for its type (text, addresses, email, numbers, cookie ids, event properties).

= 0.3.2 =
* Security: the connect return link is checked with a WordPress nonce, on the TrueTracked settings page only.
* Security: Connect uses wp_safe_redirect() with only the TrueTracked app host allowed.
* Security: the login email lookup (admin-ajax) requires a nonce.
* Security: the ad blocker fallback forwards only valid events for this site's own workspace.
* Change: the plugin no longer defines DONOTCACHEPAGE on thank-you pages.
* Change: settings page notices no longer use URL parameters.

= 0.3.1 =
* Security: the ad blocker fallback no longer passes the tracker's answer through as received; it is decoded and re-encoded as JSON, and anything that is not JSON becomes a plain error.

= 0.3.0 =
* New: suggested privacy policy text in Settings > Privacy > Policy Guide.
* New: the TrueTracked visitor id and advertising cookie ids kept on orders are included in Tools > Export Personal Data and removed by Tools > Erase Personal Data (WooCommerce).

= 0.2.7 =
* Fix: adding to cart from a product page (which reloads the page) no longer counts a second page view and product view.
* Fix: on themes where the checkout page also reports as the cart page, only checkout started is sent.
* A custom thank-you page that shows the purchase is kept out of page caches.

= 0.2.6 =
* Fix: the TrueTracked dashboard now shows the new plugin version (and whether WooCommerce is on) right after an update, not a day later.

= 0.2.5 =
* Products sync automatically; the manual resend moved to the TrueTracked dashboard (Settings > Cost settings > Products > Sync Now).

= 0.2.4 =
* Simpler settings page: connection and "Do not track" only. Problems with sending orders or products show as a notice.

= 0.2.3 =
* Removed the per-plugin form tracking. Emails typed into forms are still picked up automatically by the TrueTracked script.

= 0.2.2 =
* Fix: the login / sign-up email event is now sent.

= 0.2.1 =
* Fix: an order emptying the cart no longer sends "removed from cart" events.

= 0.2.0 =
* Refunds, cancellations, edits and later payments of WooCommerce orders now update TrueTracked (never sent to ad platforms twice).
* Customers who log in or sign up are linked to their visit.
* TrueTracked is told when the plugin is deactivated or deleted.

= 0.1.0 =
* First release: connect, page views, forms, WooCommerce product, cart, checkout and order tracking, product sync, ad blocker fallback.

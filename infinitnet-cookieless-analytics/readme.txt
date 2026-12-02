=== Infinitnet Cookieless Analytics for WooCommerce ===
Contributors: infinitnet
Tags: analytics, cookieless, privacy, woocommerce, ecommerce
Requires at least: 7.0
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects WordPress and WooCommerce to a Cookieless Analytics install: page script, opt-out control, store funnel and revenue.

== Description ==

This plugin connects a WordPress site to a [Cookieless Analytics](https://infinitnet.io/cookieless-analytics/) install that you run (the engine). It keeps no reports and no analytics data in WordPress: everything it counts is stored by the engine.

* Prints the engine's page script on block themes and classic themes, loaded from the engine, from the site's own host through an edge rule that you set up, or through WordPress itself as a proxy (engine 1.4.0 or newer, root installs only).
* Offers the engine's opt-out control as the shortcode `[cookieless_analytics_optout]` and as the block "Visit counting opt-out".
* With WooCommerce 11.2 or newer: product and list views, cart changes, coupons and checkout start are sent by the visitor's page; checkout steps, purchases with their line items, full and partial refunds and cancellations are sent by the WordPress server through the engine's keyed endpoint, from a queue run by Action Scheduler.
* Works with both WooCommerce order storages (HPOS and posts), with the Cart and Checkout blocks and with the shortcode cart and checkout.
* Settings, secrets and the order queue are per site on a network.

The settings page offers only what the engine exposes. Outbound links, downloads, forms, screen width, link rules and privacy signals are engine settings and apply to every site that loads its script.

= Requirements =

* WordPress 7.0 or newer.
* PHP 8.1 or newer. PHP 8.3 or newer is recommended.
* A Cookieless Analytics install, version 1.3.2 or newer; 1.4.0 or newer for the WordPress proxy. Set it up first: see the [product page](https://infinitnet.io/cookieless-analytics/), the [source and install guide on GitHub](https://github.com/infinitnet/cookieless-analytics) and the [npm package](https://www.npmjs.com/package/@infinitnet/cookieless-analytics).
* The site served over https.
* WooCommerce 11.2 or newer for the store events and orders (optional).

= Privacy =

* The plugin sets no cookies and writes nothing to the visitor's browser storage. On engines older than 1.4.0 it reads one key in local storage, the engine's opt-out flag.
* Page views and page events go from the visitor's browser to the engine, under the engine's own bot rules, privacy signals, opt-out and rate limits.
* For an order the WordPress server sends the order total and currency, the order time, an order reference made of the internal order id (which can differ from the order number a numbering plugin shows) and a keyed hash, tax, shipping and discount totals, coupon codes (or only whether a coupon was used), payment and shipping method, and the order lines with quantity and price. No name, email address, postal address or payment detail is ever sent.
* The session id of a visit waits with an order report and is used for at most 24 hours; a scheduled job then deletes it. Cart events wait next to the visitor's WooCommerce session for at most 30 minutes, and the session id kept there is used for at most 24 hours.
* Orders of visitors who opted out (or whose Global Privacy Control signal the plugin honors) are reported with the amount, currency, order time and order reference only, without a session, order details or line items; or not at all, by setting. The objection is stored on the order, so a payment weeks later and the renewals of a subscription bought that way follow it too. Refunds of such an order are still sent with their amount, and a cancellation with the order reference only.
* An objection is known only for orders placed in a visit while the opt-out state reached the plugin, or with the Global Privacy Control header on the request that placed the order. Orders created in the admin, by other code or before the connection was set up carry no objection and are reported in full when they count.
* The plugin adds a suggested section to WordPress's privacy policy guide.
* The API key and the proxy secret are stored encrypted, or as constants in wp-config.php. They are never shown, never logged and never sent anywhere but to the engine.
* With the WordPress proxy, the visitor's address goes to the engine in a header of the forwarded post and is never stored in WordPress. Per visitor rate limits are keyed by a hash of the address under a daily key.

== Installation ==

1. Upload the plugin ZIP under Plugins, Add New Plugin, Upload Plugin, and activate it (on a network: per site or for the whole network).
2. In the engine admin: register the site with every host name it answers on, create an API key with the scope write:events limited to that site, and turn "Accept revenue from browsers" off for that site.
3. In WordPress, open Settings, Cookieless Analytics. Enter the engine URL, the client site key, the site id (empty for a linked host) and the API key, save, and run Test connection.
4. With WooCommerce: run Send test on the Status tab.

Each setting has a help text on the settings page, and the Status tab shows the state of the order queue.

== External services ==

This plugin connects the site to one external service: the Cookieless Analytics install (the engine) whose address the site owner enters on the settings page. The engine is software that the site owner runs, for example on their own Cloudflare account; it is not operated by the plugin author, and the plugin calls no other host. Nothing is sent before the engine URL and the site key are saved.

* Page script: on every front end page that prints the tag, the visitor's browser loads the engine's page script and sends page views and page events to the engine (directly, through an edge rule on the site's own host, or through WordPress as a proxy). Each request carries the page address and the referrer, the browser's user agent and language (from which the engine derives browser, system and device class), time on page and scroll depth, and the events the script records. With the WordPress proxy, WordPress fetches the script from the engine, keeps a checked copy, and forwards each post to the engine with the visitor's address in a header.
* Store events (with WooCommerce): when a visitor views a product or a list, changes the cart, applies a coupon or starts the checkout, the visitor's page sends that event with the product id, SKU, name, price, currency, category and quantity, or for a list its name, page and product ids, and for the cart its line and unit counts, value and whether a coupon is used.
* Orders (with WooCommerce): when an order is paid, refunded or cancelled, the WordPress server sends it from a background queue to the engine's keyed endpoint with the API key. The data sent is listed under Privacy above; no name, email address, postal address or payment detail is sent.
* Checks: "Test connection" and "Send test" on the settings page call the engine's discovery, script and key check routes when the administrator clicks them. While the proxy is chosen, WordPress repeats the discovery and the proxy check once a day, and a paused order queue repeats the key check on its own.

The engine's privacy model (what it stores, for how long, and what it never stores) is described at https://github.com/infinitnet/cookieless-analytics/wiki/Privacy-Model. The terms and the privacy policy that apply to the data are those of the site owner who runs the engine; the plugin adds a suggested text for the site's privacy policy.

== Screenshots ==

1. Settings, Connection tab: engine URL, client site key, site id, API key and the Test connection result.
2. Settings, Script tab: where the page script loads from, which signed-in roles and pages get no tag, and the opt-out labels.
3. Settings, Status tab: connection, script and order queue state, with Send test and Retry failed.

== Frequently Asked Questions ==

= Which engine version does the plugin need? =

Cookieless Analytics 1.3.2 or newer for the page script, the opt-out control, the store events and the orders. Version 1.4.0 adds what a WordPress proxy needs, and the read-only opt-out flag `window.__ec.off`, which the plugin reads when it exists.

= Why does the WordPress proxy need engine 1.4.0? =

A proxy sends every visitor's events from the WordPress server's own address. Before 1.4.0 the engine cannot learn the visitor's address from a proxy, so all proxied visitors with the same browser, system and device class would merge into shared sessions. Engine 1.4.0 adds a per-site proxy secret that lets a proxy state the visitor's address, a `proxy: true` field in its discovery answer and a proxy check route that confirms the secret. The plugin offers the choice "This site, through WordPress" only when the discovery answer has that field, puts it in effect only after the proxy check passed, and repeats both checks once a day: a refused secret or a lost capability switches the tag back to the engine.

= How does the WordPress proxy work, and where does it not work? =

WordPress serves the engine's script from its REST route `cawp/v1/s` as a hash checked copy and forwards the script's posts from the event path (by default `/_/e`) at the root of the site to the engine, with the visitor's address. The browser never contacts the engine. It works only for a site at the root of its domain whose web server passes unknown paths to WordPress (pretty permalinks on Apache, `try_files` on nginx); a subdirectory install keeps the direct tag and shows a notice. Behind a CDN or reverse proxy, set the trusted address header and the trusted proxy ranges on the Script tab, or posts are dropped for lack of a visitor address. Security plugins that block the REST API for visitors must allow the script route. Each page view costs at least two uncached PHP requests and one outbound call per event post. While the engine fails repeatedly, a breaker answers posts with 204 for a while and those page views are not counted.

= Why does the proxied tag have no integrity attribute? =

The engine changes its script when its settings change. A page cache holding an old hash would make browsers refuse the new script and silently stop counting. Instead, WordPress serves only the exact bytes it fetched from the configured engine, checked against the stored SHA-256 hash and source URL.

= Which API key scope is needed? =

Only write:events, limited to the site. The plugin never asks for a read scope.

= Does the plugin store analytics data in WordPress? =

No. It stores its settings, an order queue table, the reported state of each order as protected order meta, and, for each shopper with a WooCommerce session, a short-lived record with the page's session id and waiting cart events.

= Why is there no script tag on the order received page? =

The page address holds the order id, and the engine's first page view always uses the page path. The setting "Skip pages whose address holds an order id" (default on) leaves these pages out. The purchase is reported by the server.

= Does the browser send the purchase? =

No. Purchases, refunds and cancellations are sent by the WordPress server, so a reloaded thank-you page, or a visitor who never returns from the payment page, changes nothing.

= Does it work with page caches and script optimizers? =

The tag carries `data-no-optimize="1"`, `data-no-minify="1"` and `data-cfasync="false"`, and the site key is in the script URL, so a tool that rebuilds script tags keeps it. Product and list pages hold no visitor data and can be cached. Pages that carry a visitor's cart events send no-cache headers and define DONOTCACHEPAGE. An optimizer that holds every script until the first interaction, ignoring those attributes, delays counting until that interaction. The store code's call back to WordPress carries a WordPress nonce in its URL, valid for 12 to 24 hours; a cached page older than that gets an empty answer from the plugin until the cache refreshes, and the waiting cart events are sent from the next fresh page.

= What happens on uninstall? =

Deleting the plugin always removes its scheduled actions (including the proxy's daily recheck), locks and transients (including the proxy's state). With "Remove all plugin data on uninstall" on (the default) it also removes its options, the order queue table and its order meta. On a network each site's own setting applies.

= Does it support WooCommerce Subscriptions? =

Renewal, parent, switch and resubscribe orders are reported as purchases with their type when the extension's functions exist. Subscription status changes are not sent.

== Changelog ==

= 1.0.0 =
* First release.
* Prints the engine's page script, loaded from the engine, from an edge rule on the site's own host or through WordPress as a proxy, with a "Test connection" check and a Status tab.
* Offers the opt-out control as a shortcode and as a block, and adds a suggested privacy policy text.
* Sends WooCommerce product, list, cart, coupon and checkout events from the visitor's page, and checkout steps, purchases with line items, refunds and cancellations from the server through a background queue, with both order storages.

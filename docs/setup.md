# Setup guide

Infinitnet Cookieless Analytics for WooCommerce connects a WordPress site, and its WooCommerce shop when one is active, to a Cookieless Analytics install that you run (the engine). The plugin keeps no reports and no analytics data in WordPress. Everything it counts is stored by the engine.

## 1. Requirements

- WordPress 7.0 or newer, PHP 8.1 or newer (8.3 or newer recommended).
- WooCommerce 11.2 or newer, only for the store events and orders. Without it the script tag and the opt-out control work, and the Store settings wait until WooCommerce is active.
- A Cookieless Analytics install, version 1.3.2 or newer. The WordPress proxy (section 5.3) and the read-only opt-out flag `window.__ec.off` need version 1.4.0 or newer.
- The WordPress site served over `https`. The engine drops page events whose `Origin` is not `https`.

## 2. In the engine admin

1. **Register the site.** Under Definitions, Sites, add the WordPress site with every host name it answers on. The apex host and `www` are two names (for example `example.com` and `www.example.com`). The engine creates the site's **client site key**: 20 lowercase letters and digits. It is public and appears in the page source.
2. **Create an API key** under Definitions, API keys, with the scope `write:events` only, limited to this site. The key has the form `<8 characters>.<43 characters>`. The engine shows it once. The plugin never asks for a read scope.
3. **Turn "Accept revenue from browsers" off** for this site. The plugin never sends revenue from the browser; orders come from the server only.
4. **Only for the edge rule or the WordPress proxy (engine 1.4.0):** on the Sites tab, create the site's proxy secret. The engine shows it once.

Note the site's **site id** too. A client site sends its site id with orders. A host that is registered as **Linked to this site** leaves the site id empty, because the engine stores a linked host's data under the main site.

## 3. In WordPress: Settings, Cookieless Analytics

The settings page has five tabs. It needs the `manage_options` capability. On a network each site has its own settings.

### Connection

- **Engine URL**: the `https` origin of the engine, for example `https://www.example.com`, without a path. Addresses on private or loopback networks are refused unless the site's environment type is `local`. A changed engine URL clears the values discovered from the previous engine, so no tag is printed until the next Test connection.
- **Client site key**: the 20 character key from section 2.
- **Site id**: the engine site id, empty for a linked host.
- **API key**: pasted once, then stored encrypted with a key derived from the site's salts. The page shows only its first 8 characters and offers to replace or delete it. When the salts change, the page asks for the key again. A constant `CAWP_API_KEY` in `wp-config.php` takes precedence; the field is then not used.

**Test connection** runs these checks in order and shows each result:

1. Discovery: reads the engine's contract route and stores the script path, the event path, the namespace and whether the engine offers the proxy (`proxy: true`). These values are shown read only. No secret is sent before this step proved that the origin is an engine install.
2. API key: requests the engine's OpenAPI document with the key in `X-Api-Key`.
3. Proxy secret: only when discovery reported the proxy capability and a proxy secret is set. See section 5.3.

A redirect is reported as a result and never followed. The last result (status codes only, never a secret) is kept for 30 days in the transient `cawp_last_check`.

### Script

- **Print the script tag** (default on). Off means another tool, such as a consent tool, adds the tag. The page then shows the tag to copy. The plugin's footer block (section 6) is still printed, and the script processes it when it loads.
- **Tag source**: where the browser loads the script from and posts its events to. See section 5.
- **Proxy secret**: shown with the third tag source. Stored like the API key; the constant is `CAWP_PROXY_KEY`. No part of it is ever shown.
- **Trusted address header**, **Trusted proxy ranges**, **Trusted country header**: shown with the proxy secret, only when discovery reported the proxy capability. They tell the WordPress proxy where the visitor's address comes from. See section 5.3.
- **Roles not counted** (default: administrator, editor, shop manager). Signed-in users with one of these roles get no tag, and their orders are not reported. On a network a super admin counts as an administrator.
- **Skip pages whose address holds an order id** (default on): order received, order pay and view order pages get no tag, so order ids stay out of page paths.
- **Opt-out label** and **Opted-out label**: the texts of the opt-out control.

Outbound links, downloads, forms, screen width, link rules and privacy signals are engine settings. They apply to every site that loads the engine's script, and this page has no controls for them.

### Store (WooCommerce)

- **Product and list views**, **Cart events**, **Checkout steps**, **Orders and revenue**: each group can be switched off.
- **Per line item events**: one `purchase_item` per order line, up to 19 per order.
- **Coupon codes as values**: off sends only whether a coupon was used, for shops with personal codes.
- **More countable order statuses** (default `on-hold`): besides WooCommerce's paid statuses (processing, completed, and any status a shop adds as paid). With on-hold, bank transfer and check orders count when they are placed and are voided when they are cancelled.
- **Orders created outside checkout**: also report orders created in the admin, by the REST API or by imports. The filter `cawp_order_sources` can change the list of order sources.
- **Do not report orders of visitors who objected**: off (default) reports such an order with its amount, currency, order time and order reference only (no session, no properties, no line items, no checkout steps); on leaves it out.

### Privacy

- **Remove all plugin data on uninstall** (default on). See section 10.
- A link to the suggested privacy policy text, which the plugin adds to WordPress's privacy policy guide.

### Status

The connection result, the state of each secret, where the tag loads from and why (with the WordPress proxy chosen: why it is not in effect, for example a subdirectory install, and the last problem the proxy saw), the queue figures (waiting, sent, failed and skipped entries, the age of the oldest waiting entry, whether the queue is paused), the last error, the share of reported purchases without a session, the number of orders left out because the engine does not accept their currency (also an admin notice), the last Send test, and these buttons:

- **Send test**: sends one event with the reserved name `_cawp_test` to the keyed endpoint. The engine rejects it without storing anything, which proves the API key, its scope and the site. A pass resumes a paused queue. Test connection runs it too while the queue is paused and the API key step passed, and a paused queue repeats it on its own (section 7).
- **Retry failed**: puts failed entries back in the queue.
- **Debug log**: writes to the WooCommerce log, source `infinitnet-cookieless-analytics`. Keys, session ids, order references and visitor addresses are never logged.

## 4. Engine settings that matter for a shop

- The keyed endpoint allows 60 calls per minute per key by default (`agentRateLimitPerMinute`). The plugin sends up to 20 events per call and up to 10 calls per run, and waits for `Retry-After` on a 429 answer.
- A bot challenge or firewall rule in front of the engine must let the keyed path `/_emdash/api/plugins/cookieless-analytics/agent/v1/events` through for requests from the WordPress host. A 401, 403, 404 or a redirect pauses the order queue (section 7).

## 5. Tag source

Which one to choose, and how to set each one up, is in [script-loading.md](script-loading.md).

### 5.1 The engine (default)

The tag loads the script from the engine origin, and the script posts its events there. No WordPress request is involved, so page caches do not affect counting. The plugin adds a `preconnect` hint for the engine origin.

A site with a content security policy needs the engine origin in `script-src` and `connect-src`, and `connect-src 'self'` for the store code's sync call to `/?wc-ajax=cawp_sync`. The plugin's own code runs inline through the WordPress script API, so a nonce based policy can decorate it.

### 5.2 This site, through my edge rule

The tag loads from the WordPress site's own origin (`https://example.com/_/e.js?k=<client site key>`) and the script posts to `https://example.com/_/e`; nothing else changes in the plugin. A rule in front of the site, for example a Cloudflare Worker on its zone, must answer both paths by passing them on to the engine. The two paths are shown on the Script tab (by default `/_/e.js` and `/_/e`).

The rule has to send the engine the visitor's address, not the address of the edge: it holds the site's proxy secret (engine 1.4.0 or newer, Sites tab, Proxy secret) and sends it in `X-EC-Proxy-Key` with the address in `X-EC-Client-IP`. Without that, everyone with the same browser, system and device class merges into one visitor. To check: open the site on two devices on different networks (for example a phone on mobile data and a computer on another connection) and confirm in the engine's reports that they show as two visitors. If they merge, switch back to the engine as the tag source.

The step by step setup, a Worker you can copy, the headers the rule must send and a troubleshooting table are in [script-loading.md](script-loading.md#this-site-through-my-edge-rule).

### 5.3 This site, through WordPress (engine 1.4.0)

WordPress serves the engine's script from the site's own origin and forwards the script's posts to the engine. The browser never contacts the engine origin. The engine must be version 1.4.0 or newer: only from that version does it accept a visitor's address from a proxy, which keeps proxied visitors apart.

**When it is in effect.** This choice is offered only after Test connection found an engine whose discovery answer has `proxy: true`. An answer without the field means the engine has no proxy mode, and the tag loads from the engine. The choice takes effect only when all of these hold:

- the last discovery answer has the proxy capability;
- a proxy secret is set;
- Test connection got a 200 from the engine's proxy check (`GET .../proxy/check?k=<client site key>` with the secret in `X-EC-Proxy-Key`) for the current client site key. A new or replaced secret reaches every engine isolate within 60 seconds, so right after it was created the check can answer 403. Test connection repeats the proxy step for about a minute (at most one engine call per 5 seconds), shows the progress, and then reports the result. Without JavaScript the page asks you to test again in a minute;
- the site lives at the root of its domain (see below);
- the engine URL is not the site's own address.

When any condition fails, the tag loads directly from the engine, and the Status tab says why. A subdirectory install and an engine URL equal to the site's address also get an admin notice on the dashboard, the Plugins screen and the settings page.

**Root installs only.** The page script always posts to the event path (`collectPath`, by default `/_/e`) at the root of the origin it was loaded from. WordPress answers that path early in the request (`init`, priority 0) without any rewrite rule and without editing `.htaccess`. This works because the usual front controller rules pass unknown paths to `index.php`: WordPress's own `.htaccess` for pretty permalinks on Apache, or `try_files $uri $uri/ /index.php?$args` on nginx. With plain permalinks on Apache there is no such rule and the path never reaches PHP. A WordPress site in a subdirectory (a home URL with a path), a subdirectory network, or a host whose web server does not pass that root path to PHP cannot use this mode and keeps the direct or edge rule mode.

**The script.** The tag loads the script from the REST route `/wp-json/cawp/v1/s` (or `/?rest_route=/cawp/v1/s` with plain permalinks), with `?k=<client site key>` added. WordPress fetches the engine's script without any key or secret, accepts it only as a 200 with a JavaScript content type and at most 128 KB, and keeps a copy with its SHA-256 hash and its source URL. A copy whose hash or source URL no longer matches is never served. The copy is fresh for an hour and is revalidated with `If-None-Match`; while the engine is down a copy of up to a day is served with `max-age=300`, and WordPress tries at most one refresh per 30 seconds. Answers carry the engine's `ETag`, `Cache-Control: public, max-age=3600` and `X-Content-Type-Options: nosniff`, and 304 on a match. Without any copy the route answers 503. Security plugins that block the REST API for visitors must allow this route, or the page loads no script.

The tag has no `integrity` attribute. The engine changes its script when its settings change, and a page cache holding an old hash would then make browsers refuse the new script, which would stop counting without any visible error. The protection instead is the hash checked copy above: WordPress serves only the exact bytes it fetched from the configured engine origin.

**The events.** WordPress takes only `POST` (and the `OPTIONS` preflight) on the event path; a `GET` is left to WordPress. A post is forwarded only when its `Origin`, when sent, is the site's own origin, `Sec-Fetch-Site`, when sent, is `same-origin`, the body is at most 8,192 bytes of JSON with `v: 1`, a type `t` of `pv`, `en` or `ev`, and the site's own key `k`, and the request has a visitor user agent and a visitor address. Anything else is answered with 204 and not forwarded. The plugin checks every field of the body against the engine's own rules and sends a new body made of the checked fields only (unknown fields and revenue fields are dropped; a post with an invalid field is answered with 204 and not forwarded) to the engine origin plus the event path, with TLS verification, no redirects and a 3 second timeout. The headers are built from scratch: `Content-Type: text/plain`, `Origin: https://<home host>` (with the port when it is not 80 or 443), `X-EC-Proxy-Key` with the proxy secret, `X-EC-Client-IP` with the visitor's address, `X-EC-Country` when a trusted country header is set, and the visitor's `User-Agent`, `Accept-Language`, `Sec-GPC`, `DNT`, `Sec-CH-UA-Mobile` and `Sec-CH-UA-Platform` verbatim. Cookies, `Authorization`, `Referer`, `X-Forwarded-*` and `X-Api-Key` are never forwarded, and no answer of the proxy sets a cookie. Page views and events are forwarded before the answer; engagement updates are answered first and forwarded after the response is sent.

The `Origin` host must be registered for the site in the engine (Definitions, Sites). The engine drops a post from an unregistered host with the same 204 as a stored one (`origin_rejected` on its Data page), so the plugin cannot see this.

**The visitor's address.** By default the address is the connection address (`REMOTE_ADDR`). Behind a CDN or a reverse proxy, set on the Script tab:

- **Trusted address header**: the header the CDN or proxy sets with the visitor's address, for example `cf-connecting-ip`, or `x-forwarded-for` for a local reverse proxy.
- **Trusted proxy ranges**: the address ranges of that CDN or proxy, for example the CDN's published ranges, or `127.0.0.1/32` for a local reverse proxy. The header is read only when the connection comes from one of these ranges. A list header such as `X-Forwarded-For` (or `Forwarded`) is read from the right, skipping trusted hops.
- **Trusted country header** (optional): the header with the visitor's country as two letters, for example `cf-ipcountry`. Read only from a trusted connection; `XX` is dropped.

The plugin forwards exactly one plain address. Ports, brackets and quotes are removed, IPv4-mapped IPv6 addresses become IPv4, and a list, a zone id, a loopback or an unspecified address is refused. There is no fallback: when no address can be determined (for example behind a local reverse proxy without the settings above, where every connection comes from a loopback address), the post is dropped with 204, and the admin sees a notice. The address is never stored.

**Answers and limits.**

- Each visitor has a token bucket of 20 posts that refills at 1 post per 2 seconds. A visitor over it is dropped with 204.
- The site has a token bucket of 300 posts that refills at 20 per second. Over it, posts get 503 with `Retry-After`.
- The filter `cawp_proxy_limits` adjusts both buckets within bounds. Without a persistent object cache the buckets are transients, so the limits are approximate under concurrent requests.
- The engine's answers: 2xx gives 204; a 503 passes through with its `Retry-After` (capped at an hour), or without one when the engine sent none; 403 and other 4xx and 3xx answers give 204, and a 403 shows an admin notice. A timeout, a network failure or a 5xx answer gives 503 with `Retry-After: 5`.
- Five failures in a row, each less than a minute after the last, open a breaker for 60 seconds, doubling up to 15 minutes. While it is open, posts get 204 and are not counted; after the open time one post probes the engine, and a success closes the breaker.

**Daily recheck.** A wrong or revoked proxy secret is answered with 204 on the event path like a good one. So while the proxy is chosen, a daily WP-Cron event (`cawp_proxy_daily_check`) repeats discovery and the proxy check. A refused secret or a lost proxy capability switches the tag back to the engine. A network failure keeps the last result.

**Content security policy.** In this mode `script-src 'self'` and `connect-src 'self'` are enough; the browser does not contact the engine origin.

**Cost.** Every page view becomes at least two uncached PHP requests (browsers and CDNs cache the script for an hour; every event post reaches PHP), each event post with one outbound call to the engine. Direct mode has no such cost.

## 6. What is sent

### From the visitor's browser

The engine's own script sends page views and engagement as on any client site. The plugin adds one inline block at the end of the page that pushes events to the script's queue (`window.__ecq` for the default namespace `__ec`). The script sends them after its first page view. Events are skipped on a reload and on back or forward navigation.

| Event | When | Properties |
|---|---|---|
| `view_item` | Product page | `id` (parent product id), `sku`, `name`, `price`, `cur`, `cat`, `type` |
| `view_item_list` | Shop, product category, tag, attribute, brand, other product taxonomy, product search | `list`, `list_id` (term slug, `<attribute>:<slug>` or `<taxonomy>:<slug>`), `count`, `page`, `ids`. Search terms are not sent |
| `view_cart` | Cart page | `lines`, `units`, `value`, `cur`, `coupon` (true or false) |
| `begin_checkout` | Checkout page with a cart, not order received or order pay | `lines`, `units`, `value`, `cur`, `coupon` |
| `add_to_cart`, `remove_from_cart` | A change of the cart, from any cart path (form, AJAX, Store API, Mini-Cart, quantity, undo) | `id`, `variant`, `sku`, `name`, `qty` (the change), `price`, `cur`, `cat` |
| `apply_coupon`, `remove_coupon` | A coupon applied or removed | `coupon` (the code, when "Coupon codes as values" is on), `type` |

The cart events are derived on the server from the difference between the cart at the start and at the end of a request. They wait next to the shopper's WooCommerce session (section 8) until the next page render or the plugin's sync call delivers them to the page. `value` on `view_cart` and `begin_checkout` is a property, never revenue.

### From the WordPress server, with the API key

| Event | When | Properties |
|---|---|---|
| `add_shipping_info` | Order placed, when it ships | `method`, `shipping`, `cur` |
| `add_payment_info` | Order placed | `method` (gateway id) |
| `purchase` | Order reaches a countable status | value (`val`: the order total with tax and shipping), currency, order reference, and `tax`, `shipping`, `discount`, `coupon`, `lines`, `units`, `payment`, `ship_method`, `item_ids`, `type` (checkout, renewal, subscription, switch, resubscribe, other) |
| `purchase_item` | With its purchase, one per order line, up to 19 | `id`, `variant`, `sku`, `name`, `qty`, `price`, `total`, `cur`, `cat` |
| Refund | A full or partial refund of a reported order | refund id, amount, currency, time |
| Void | A reported order is cancelled, failed, trashed or deleted (with the legacy order storage also from the wp-admin posts screens: Move to Trash, Delete Permanently) | order reference |

- The order reference is `<order id>.<10 hex characters>`: the plain internal order id (not the order number a sequential numbering plugin shows) followed by a keyed hash of it under a per site secret. Anyone who can read the engine's data sees the order id; the hash part cannot be guessed from outside, so a browser cannot claim an order first, and it differs between sites.
- Strings are cut to 128 characters; at most 10 properties per event. No name, email, address or payment detail is ever sent.
- The session id of the visit is attached to the order's events when the page reported it within the last 24 hours. A shopper who opted out, or whose browser sent `Sec-GPC: 1` while no opt-out state was reported, is treated as objecting: the order is reported as a `purchase` with `val`, `cur`, `oid` and `ts` only, without session, properties, `purchase_item` events or checkout steps (or skipped, with "Do not report orders of visitors who objected"). Refunds of such an order are still sent (refund id, amount, currency, time), and so is a void (the order reference only); with the setting on, the order was never reported, so neither is sent.
- The objection is stored on the order when it is placed (protected order meta `_cawp_objected`), and also when the engine refuses the session id of a shopper whose browser sent a privacy signal. Every later report of the order follows it, also after its queue entry is gone (an order paid more than a week after it was placed), and so do renewal, switch and resubscribe orders of a subscription bought that way: the plugin follows WooCommerce Subscriptions' link meta (`_subscription_renewal`, `_subscription_switch`, `_subscription_resubscribe`) to the subscription and its parent order.
- An objection can be known only for an order placed in a shopper's visit while the page's opt-out state reached the plugin, or with `Sec-GPC: 1` on the request that placed it. Orders created in the admin, through the REST API, by imports or by other code outside such a visit, orders placed while the engine URL or the API key was missing, and renewals of subscriptions bought that way carry no objection and are reported in full when they count.
- Orders are counted from the statuses in section 3. Draft, pending and failed orders are never reported. Orders of excluded roles and from excluded sources are not reported, nor are their refunds.
- Restoring a voided order from the trash, or setting it to a countable status again within 6 days of its first report, reports the purchase again. Refunds sent before the void are not sent again: the engine set them to zero with the void and does not restore them, so the net revenue of such an order in the engine is higher by those refunds.
- A deleted refund is not corrected in the engine: the engine has no call that undoes a refund, so a refund that was already sent stays subtracted there.
- An order in a currency the engine does not accept is not reported (the engine's list of ISO 4217 codes; for example ANG, BGN, BTC, HRK or VEF are not on it). The Status tab counts such orders and an admin notice appears.
- Prices: page events (`view_item`, cart events) carry the price as the shop displays it, with or without tax by the shop's tax display setting; `purchase_item` always carries the price with tax.
- Sending runs in the background through Action Scheduler (`cawp_flush`, group `cookieless-analytics`), never inside a shopper's request. The filter `cawp_report_order` can remove an order; `cawp_event_name` can rename events.

## 7. The order queue

Server events wait in the table `{prefix}cawp_outbox` and are sent in batches. Retries use growing delays from 1 minute to 24 hours and give up after 7 days. A 429 waits for `Retry-After`. A 401, 403, 404, a redirect, or the engine answer `unknown_site` or `site_not_allowed` is treated as a configuration problem: the queue pauses, an admin notice appears and the entries are kept. A passing Send test resumes it, and so does Test connection when its API key step and the Send test check that follows both pass. A paused queue also repeats the Send test check on its own, one hour after the pause and then at doubling intervals up to once a day (from its scheduled run and from the daily cleanup), and resumes when that check passes. If the queue pauses again less than an hour after such a resume (a rule that passes the check but refuses order data), the doubling continues instead of starting at one hour again; a passing Send test or Test connection starts it over. A firewall challenge or a maintenance window in front of the engine therefore stops order reporting only until the next passing check. Sent entries are deleted after 30 days and failed entries after 90 days; the reported state of each order stays in its order meta. A daily action `cawp_cleanup` does this cleanup; it is scheduled on activation, on admin requests and with the first queue entry.

A session id waits in the queue only with a held or waiting entry. Every queue run first deletes session ids reported 24 hours ago or earlier, also while the queue is paused or not configured, and a run is always scheduled for the moment the next session id expires, so the scheduler deletes each id after 24 hours (as soon as WP-Cron or Action Scheduler run on the site). A session id is never sent after 24 hours.

When the database user cannot create the outbox table, the plugin tries again after five minutes (transient `cawp_outbox_retry`), not on every request.

No order is queued while the engine URL or the API key is missing. An order placed during that time is reported only when it changes after the connection is set up (it is paid, edited or refunded), and then in full: no objection could be recorded for it. A queue run without the connection records the error `not_configured` only when an entry waits for sending, so a fresh install shows no error.

## 8. What WordPress stores

The plugin sets no cookies and writes nothing to the visitor's `localStorage` or `sessionStorage`. It reads one `localStorage` key, the engine's opt-out flag (`data-ec-optout` for the default namespace), on engines older than 1.4.0. Per site it stores:

- Options: `cawp_settings`, `cawp_contract` (the discovery answer), `cawp_proxy_check`, `cawp_api_key` and `cawp_proxy_secret` (encrypted), `cawp_ref_secret` (the order reference secret, created on activation or first use), and with WooCommerce `cawp_queue` (pause state, last error, last Send test, purchase counts) and `cawp_outbox_version`.
- Lock rows `cawp_lock_*` while a queue run or cleanup holds them.
- The transient `cawp_last_check` (the last Test connection, status codes only, 30 days), and `cawp_outbox_retry` for five minutes after a failed create of the outbox table.
- With the WordPress proxy: without a persistent object cache every forwarded post reads and writes the visitor bucket and the site bucket as transients (two to three option writes per event, the breaker included), and both limits are approximate under concurrent requests. The transients `cawp_px_script` (the engine's script, its `ETag`, SHA-256 and source URL, at most a day) and `cawp_px_script_lock`, `cawp_px_brk` (breaker), `cawp_px_site` (site bucket), `cawp_px_note` (the last proxy problem for the admin notice), and one `cawp_px_v_<24 hex>` per visitor (a token bucket named by a keyed hash of the address under a daily key; no address is stored). With a persistent object cache the same keys live in the cache group `cawp_proxy` instead. The proxy adds no option, table or meta.
- Per shopper with a WooCommerce session: the transient `cawp_v_<32 hex>` (named after a salted hash of the session's customer id). It holds the page's session id, used for at most 24 hours (the transient expires with it; without a persistent object cache WordPress removes the expired row on the next read or in its daily cleanup of expired transients), the opt-out and privacy signal flags, cart events waiting for delivery (each for at most 30 minutes, at most 20) and a call counter. It exists only while a WooCommerce session exists; the plugin never starts one.
- The outbox table: order id, operation, refund id, event time, the session id (deleted when the purchase is acknowledged, in any case after 24 hours), state, attempts and the last error code.
- The protected order meta `_cawp_reported`: event name, order reference, value, currency, time and the reported refund ids. Orders are read and written through the WooCommerce CRUD API, so this works with both order storages. The plugin removes the key from WooCommerce REST order answers (`woocommerce_rest_prepare_shop_order_object`), which order webhooks use too, so the order reference with its keyed suffix does not reach REST clients.
- The protected order meta `_cawp_objected` (`1`) on the orders of shoppers who objected (section 6), written through the same CRUD API and removed from REST order answers in the same way. A later placement of the same order without an objection removes it.

## 9. Opt-out control

- Shortcode: `[cookieless_analytics_optout]`, with optional `label` (text while visits are counted), `label_out` (text after opting out) and `class` (extra CSS classes).
- Block: "Visit counting opt-out" (`cawp/opt-out`), with the two labels in the block settings and the color, typography, spacing and alignment supports.

Both print a button with the engine's opt-out attribute (`data-ec-optout` for the default namespace). The engine's script toggles its opt-out flag in the visitor's browser when the button is clicked; while the flag is set, the script sends nothing, and the plugin's sync call tells the server, so orders follow the objection setting of section 3 ("Do not report orders of visitors who objected"). The control works only on pages where the script runs. When the tag is not printed for the current viewer, a user who can manage options sees a short note under the control; visitors see nothing extra.

The suggested privacy policy text names the engine host, says that no cookie is set, points to the control with its configured label, lists what is sent for an order and what an objection means for it under the current setting, and in proxy mode says that the visitor address passes through WordPress.

## 10. Uninstall

Deleting the plugin on the Plugins screen runs `uninstall.php`. It reads "Remove all plugin data on uninstall" on each site of a network separately (default on).

Always removed, whatever the setting:

- the scheduled actions `cawp_flush` and `cawp_cleanup`: through the Action Scheduler API when it is loaded, and directly from the site's Action Scheduler table when one exists (pending actions), plus their WP-Cron events;
- the lock rows `cawp_lock_*`;
- the transients `cawp_*`, among them `cawp_last_check`, `cawp_outbox_retry`, the visitor records `cawp_v_*` and the proxy's state `cawp_px_*`;
- the proxy's daily WP-Cron event `cawp_proxy_daily_check`.

Removed only while the setting is on:

- every option of section 8;
- the outbox table;
- the order meta `_cawp_reported` and `_cawp_objected`, in the HPOS meta table and in post meta;
- the queue's past actions (complete, failed, canceled), their logs and the Action Scheduler group `cookieless-analytics`.

With the setting off, a reinstall finds the settings, the secrets, the order reference secret, the outbox table and the reported state of every order.

With a persistent object cache, transients live in the cache and cannot be listed: `cawp_last_check` and `cawp_outbox_retry` are deleted by name, and so are the proxy's fixed keys (script copy, its lock, breaker, site bucket, last problem) in the cache group `cawp_proxy`. The visitor records and the proxy's per visitor buckets expire on their own within a day.

Deactivating the plugin removes its scheduled jobs (`cawp_flush`, `cawp_cleanup`, `cawp_proxy_daily_check`) and no data; a network deactivation does so on every site of the network. Activating it again schedules the cleanup and one queue run, which picks up entries left from before.

## 11. Networks

The plugin can be activated per site or for the whole network. Settings, secrets, the order reference secret, the outbox table and the queue are per site. A site that never ran the plugin gets its order reference secret and its outbox table on first use. Translations come from translate.wordpress.org into `wp-content/languages/plugins/`, which WordPress loads on demand for site and network activations alike; the plugin makes no `load_plugin_textdomain()` call and ships only the `.pot` file in `languages/`.

## 12. Hooks

| Hook | Type | Use |
|---|---|---|
| `cawp_print_tag` | filter, `bool $print = true` | Only `true` keeps the tag; asked only when no built-in exclusion applies, so it can remove the tag but never add it |
| `cawp_event_name` | filter, `string $name, string $default_name` | Renames page and order events; an invalid name keeps the default. The purchase name is stored with the order, so refunds and voids match |
| `cawp_order_sources` | filter, `array|null $sources` | Order sources (`created_via`) that are reported; null for all |
| `cawp_report_order` | filter, `bool $report, int $order_id, string $type` | Only `false` removes an order |
| `cawp_proxy_script_url` | filter, `string $url = '', string $site_key` | Script URL in the WordPress proxy mode, without `k`, on the site's own origin. The proxy answers it with its script route while the proxy is in effect; any other answer, or none, keeps the tag on the engine |
| `cawp_proxy_limits` | filter, `array $limits` | Rate limits of the WordPress proxy: `visitor_burst`, `visitor_rate` (posts per second), `site_burst`, `site_rate`. Values outside the bounds are clamped |

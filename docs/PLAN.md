# Infinitnet Cookieless Analytics for WooCommerce: implementation plan

**Goal:** A WordPress plugin that connects a WordPress site, and its WooCommerce shop when present, to an existing Cookieless Analytics install (`@infinitnet/cookieless-analytics` on EmDash). It prints the engine's page script, offers the engine's opt-out control as a shortcode and a block, and reports the whole WooCommerce funnel and its revenue. It stores no analytics data: all data lives in the owner's engine install.

**Architecture:** The WordPress site is a client site (or a linked host) of the engine. Events that belong to a browsing session are prepared on the server from WooCommerce data and sent by the visitor's page through the engine's window API. Events that belong to an order (purchase, refund, cancellation, checkout steps) are sent by the server through the engine's keyed endpoint `agent/v1/events`, from a durable queue run by Action Scheduler. Every event has exactly one sender.

**Tech stack:** PHP 8.1 or newer with strict types and a PSR-4 namespace, WordPress 7.0 or newer, WooCommerce 11.2 or newer (optional), Action Scheduler (bundled with WooCommerce), no runtime Composer dependencies, no JavaScript build step. Tests: PHPUnit for pure logic, WordPress Playground for integration and browser flows. No Docker anywhere.

**Repository:** `infinitnet/cookieless-analytics-wp`, private. Engine version this plan was checked against: 1.3.2 for everything the plugin needs by default, 1.4.0 for the WordPress proxy and the opt-out flag on the window API. File references such as `src/client/boot.ts:59` point into the engine repository at 1.3.2 unless they name 1.4.0.

---

## 1. Scope

In scope:

1. Page script injection for block themes and classic themes.
2. A settings page whose controls map only to what the engine exposes.
3. Opt-out control: shortcode and dynamic block.
4. WooCommerce: product and list views, cart changes, cart view, checkout start, shipping and payment info, purchase, refunds (full and partial), cancellation, coupons, subscription orders.
5. Server ingest through the existing keyed endpoint, with queue, retry, dedupe and session attach.
6. Three ways to load the script: direct from the engine (default), from the site's own host through an edge rule the operator sets up, and through a WordPress proxy that can only be switched on when the engine's discovery answer reports the proxy capability (engine 1.4.0 or newer).

Not in scope:

- Any report, dashboard or data store inside WordPress.
- Sending a purchase from the browser, on the thank-you page or anywhere else.
- Import of orders placed before the plugin was set up.
- Changes to the engine. Engine gaps are listed in section 2.4 as separate proposals.

## 2. Engine facts the design rests on

### 2.1 Checked in the engine source

| Fact | Evidence | Consequence |
|---|---|---|
| The script reads one thing from its own tag: the client site key, as `data-<prefix>key` or as `?k=` on `src`. With a key it posts to the script's origin plus `collectPath`. | `src/client/boot.ts:50-65` | The tag must be an external classic script. The plugin passes the key as `?k=`, which survives tools that rebuild script tags. |
| Outbound links, downloads, forms, screen width, link rules, privacy signals, ignored prefixes and the engaged time cap are install settings baked into the served script. | `src/client/serve.ts:11-27` | No WordPress checkbox can switch them. The settings page says so and offers none. |
| Discovery returns `collectPath`, `scriptPath` and `namespace`, public, cacheable for 60 seconds. From 1.4.0 it also returns `proxy: true`. | `src/routes/contract.ts:5-19` | "Test connection" reads these values. A missing `proxy` field means the install has no proxy mode, and the plugin falls back to the plain script. |
| Attribute prefix and queue name derive from the namespace: `__ec` gives `data-ec-`, `window.__ecq`, `__ec:ready`. | `src/names.ts` (`publicNames`) | A PHP port of this one function builds every attribute and queue name. |
| The script does nothing for automated browsers: `navigator.webdriver`, bot-like user agents, no languages, desktop Chrome without plugins. | `src/client/boot.ts:36,67-69` | Bots never send page events. Browser tests must run a browser that passes these checks. |
| Calls to `event()` before the first page view are ignored; calls pushed to `window.<ns>q` are replayed after it. | `src/client/boot.ts:187-188,305-308` | The plugin only ever pushes to the queue. |
| Opt-out: a click on any element with `data-<prefix>optout` toggles a `localStorage` flag of the same name; while set the script sends nothing. The window API and its `sid` still exist. | `src/client/boot.ts:72-77,231-238,298-306` | The plugin reads the flag itself before it hands a session id to the server. |
| Keyed endpoint: `POST /_emdash/api/plugins/cookieless-analytics/agent/v1/events`, header `X-Api-Key` (`<8 chars>.<43 chars>`), scope `write:events`, 1 to 20 events, optional top level `site`. Wrong key, scope or site answers 404 with no detail. | `src/agent/routes.ts:273-283,329-343`, `src/keys/token.ts:4`, `src/agent/schemas.ts:97` | Orders, refunds and cancellations need no engine change. A client site must send its site id; a linked host must leave it out. |
| Orders are idempotent by `site|name|oid`; a repeat through the keyed endpoint replaces amount and currency. Refunds are idempotent by `rid`, partial refunds add up, and a refund needs its order stored by an earlier call. A void is `{ name, oid, void: true }`. | `src/core/agent-events.ts:150,196-279`, `docs/revenue.md:88-117` | One order is one row whatever is retried. A purchase and its refund never share a call. |
| Events without an order id get a random row id. | `src/core/agent-events.ts:251` | Only orders, refunds and voids can be retried safely. Other server events are sent at most once. |
| Properties: at most 10, keys `[A-Za-z0-9_]{1,32}`, values a string up to 128 characters, a finite number or a boolean. A longer string is dropped, not cut. No fields for line items, tax or shipping. | `src/core/ids.ts:41-60` | The plugin cuts strings to 128 itself. Tax, shipping, discount and items travel as properties and as per line events. |
| A server event without `sid` is stored unattributed and appears, as `(not set)`, in the revenue and links reports only. | `docs/revenue.md:80,137`, `docs/wiki/Events.md` (Gotchas) | Server events without revenue are only worth sending with a valid session id. |
| Keyed requests skip bot rules, privacy signals and browser rate caps; limit is `agentRateLimitPerMinute`, default 60 per key and isolate, answered with 429 and `Retry-After`. | `src/agent/routes.ts:333-334`, `docs/revenue.md:82` | The plugin batches, paces itself and honors `Retry-After`. It applies bot and opt-out rules itself for everything it sends. |
| A repost of an order older than the engine's detailed data window stores a new order today. | `docs/revenue.md:117` | The plugin keeps a durable record of what it reported and never reposts an old order. |
| `key` on the order received URL is removed by the engine's default query allowlist (`utm_*,gclid,msclkid,fbclid`). The order id in the path is not, and the script offers no way to change the path of its first page view. | `src/settings.ts:50`, `src/client/boot.ts:165-185,295` | By default the tag is not printed on pages whose address holds an order id. |

### 2.2 Two points where the engine behaves differently from a first reading

- **Session attach is good for about one day, not seven.** The keyed endpoint accepts a `sid` of a session started at most 7 days ago (`src/core/agent-events.ts:125-145`). That holds for the id of the visit's first document. Every later full page load gets a new id that is only an alias of the visit, and an alias expires after one day and is then deleted (`src/core/session.ts:10-12`, `src/query/retention.ts:145`). A checkout page is almost never the first document of a visit, so the plugin treats a captured session id as valid for 24 hours and reports an order as early as it counts.
- **A guessable order id can be claimed from a browser.** With "Accept revenue from browsers" on, anyone can post an event with the next WooCommerce order id before the server does. The server post then replaces the amount but the row keeps the first poster's session (`docs/revenue.md:92`). The plugin therefore never sends the bare order id. See 4.6.

### 2.3 Engine setup the plugin's guide asks for

- Register the WordPress site under Definitions, Sites with every host name it answers on (apex and `www` are two names). The site must be served over `https`: the engine drops keyed posts whose `Origin` is not `https` (`src/routes/in.ts:40-41`).
- Create an API key with the scope `write:events` only, limited to that site.
- Turn "Accept revenue from browsers" off for that site. The plugin sends no revenue from the browser.
- Only for the WordPress proxy: create the site's proxy secret in the engine admin (Sites tab). The engine shows it once; the operator pastes it into the plugin's settings. No API route creates, rotates or revokes it.

### 2.4 Engine gaps and engine 1.4.0

Engine 1.4.0 closes gaps A, A1, A2 and B. The proxy milestone (11) depends on that version. The other gaps stay optional proposals for the engine repository.

| Id | Gap | Needed for | Status in this plan |
|---|---|---|---|
| A | Before 1.4.0 the browser route cannot learn the visitor's address from a server proxy. All proxied visitors with the same browser, OS and device class would share one visitor key and merge into shared sessions (`src/core/recorder.ts:51-63`, `src/core/crypto.ts:107-110`). | WordPress proxy mode | Engine 1.4.0: a per-site proxy secret on the site record, sent in `X-EC-Proxy-Key`. Only with a valid secret does the event route read `X-EC-Client-IP` (required, one IPv4 or IPv6 address, never a fallback to the connection address) and `X-EC-Country` (optional). `Origin` stays required. A missing or wrong secret is answered 204 and the post is dropped (`src/keys/proxy-secret.ts`, `src/routes/in.ts` at 1.4.0). |
| A1 | Discovery does not say whether proxy ingest is supported. | Enabling the proxy toggle only where it works | Engine 1.4.0: `proxy: true` in the discovery answer. A missing field means no proxy mode. |
| A2 | A proxy secret cannot be checked on the event route, because a bad secret is answered with the same 204 as a good one. | "Test connection" for the proxy | Engine 1.4.0: `GET .../proxy/check?k=<site key>` with `X-EC-Proxy-Key` answers 200 `{"v":1,"ok":true}` when the secret belongs to that site and one 403 `{"v":1,"ok":false}` for everything else. It writes and counts nothing (`src/routes/proxy-check.ts` at 1.4.0). |
| A3 | The script always posts to its own origin plus `collectPath`. WordPress can only answer that path when the web server routes the origin root path to it. | Proxy on subdirectory installs, on subdirectory networks and on hosts that cannot route that path to PHP | Open: the event path stays at the origin root in 1.4.0. The script itself may come from any URL of the site; only its origin decides where it posts. Such sites keep the direct or edge rule mode; the guide says so. |
| B | The window API does not expose the opt-out state. | Simpler opt-out check | Engine 1.4.0: `window.<ns>.off`, a read-only boolean that is true while the page sends nothing because of the opt-out flag or an honored privacy signal. `window.<ns>` exists under a privacy signal too. The flag lives in the browser only: the server learns it through the plugin's own browser to server call (4.5). The plugin reads the flag when present and the documented `localStorage` key otherwise. |
| C | The first page view always uses the address bar path. | Counting order received pages without the order id | Optional: a script tag attribute that sets the first path. Until then the tag is skipped on those pages. |
| D | A correction cannot say "only if the order is stored". | Corrections of orders older than a few days | Optional: an update only flag on the item. Until then corrections are limited to 6 days after the first report. |

## 3. Architecture overview

```
Visitor's browser                         WordPress                              Engine install
-----------------                         ---------                              --------------
page script (from the engine)  <-- tag printed by ScriptTag
window.<ns>q pushes            <-- inline block printed at wp_footer
   | page views, engagement, events --------------------------------------> POST collectPath (public)
   | sid, pending cart events  <-> wc-ajax sync endpoint (record next to the WooCommerce session)
   | proxy mode only: page views, events --> collectPath at the site's origin root
                                          Proxy router -----------------------------> POST collectPath (X-EC-Proxy-Key,
                                                                                      X-EC-Client-IP, Origin)
                                          order hooks -> outbox table
                                          Action Scheduler -> AgentClient -----> POST agent/v1/events (keyed)
```

### 3.1 One sender per event

| Event | Trigger on the server | Sender | Dedupe |
|---|---|---|---|
| `view_item` | Product page render (`is_product()`) | Page | Skipped on reload and back or forward navigation |
| `view_item_list` | Product archive, taxonomy or product search render (main query) | Page | Same |
| `view_cart` | Cart page render (`is_cart()`), setting "Cart events" | Page | Same |
| `begin_checkout` | Checkout page render with a cart that is not empty, not order received, not order pay | Page | Same |
| `add_to_cart`, `remove_from_cart` | Difference between the cart at the start and at the end of a request | Page, from the session queue | Each queued event carries an id; it is handed out until the page acknowledges it, and the page sends each id once |
| `apply_coupon`, `remove_coupon` | Same difference, on applied coupons | Page, from the session queue | Same |
| `add_shipping_info`, `add_payment_info` | Order placed: `woocommerce_checkout_order_created`, `woocommerce_store_api_checkout_order_processed` | Server | Outbox unique key; sent at most once |
| `purchase` | Order reaches a countable status | Server | Outbox unique key, reported state on the order, engine `oid` |
| `purchase_item` (one per order line) | Rides with its purchase | Server | Sent at most once |
| Refund (item on `purchase`) | `woocommerce_order_refunded` | Server | Outbox unique key, engine `rid` |
| Void (item on `purchase`) | Order cancelled, failed, trashed or deleted after it was reported (in legacy storage also from the wp-admin posts screens) | Server | Outbox unique key; a void is idempotent |

The rule behind the table: an event bound to an order goes through the keyed endpoint, because the order exists on the server and the visitor may be gone (redirect to a payment page, webhook, admin action). An event bound only to a browsing session goes through the page, because the engine credits events to sessions, a session id is only valid when the page script has run, and the page path applies the engine's own bot rules, privacy signals, opt-out and rate caps without the plugin copying them. Sending cart events from the server would add nothing: without a working page script there is no valid session id, and an event without one is not shown in any report.

### 3.2 Event names and properties

Names follow the common ecommerce vocabulary so goals and funnels read naturally. The engine has no built-in ecommerce names. The filter `cawp_event_name` (`string $name`, `string $default_name`) renames page and order events alike; an answer that is not a valid event name keeps the default. The purchase name used for an order is stored with the order so refunds and voids always match.

| Event | Properties (all optional, strings cut to 128) |
|---|---|
| `view_item` | `id` (parent product id), `sku`, `name`, `price`, `cur`, `cat`, `type` |
| `view_item_list` | `list` (shop, category, tag, attribute, brand for `product_brand`, taxonomy for any other product taxonomy, search), `list_id` (term slug; `<attribute>:<slug>` such as `color:red` for an attribute, `<taxonomy>:<slug>` for another taxonomy), `count` (products on the page), `page`, `ids` (leading product ids that fit 128 characters). No search terms are sent |
| `add_to_cart`, `remove_from_cart` | `id`, `variant` (variation id), `sku`, `name`, `qty` (the change), `price`, `cur`, `cat` |
| `view_cart`, `begin_checkout` | `lines`, `units`, `value`, `cur`, `coupon` (boolean) |
| `apply_coupon`, `remove_coupon` | `coupon` (code, when the setting allows it), `type` |
| `add_shipping_info` | `method`, `shipping`, `cur` |
| `add_payment_info` | `method` (gateway id) |
| `purchase` | `tax`, `shipping`, `discount`, `coupon`, `lines`, `units`, `payment`, `ship_method`, `item_ids`, `type` (checkout, renewal, subscription, switch, resubscribe, other) plus `val`, `cur`, `oid` |
| `purchase_item` | `id`, `variant`, `sku`, `name`, `qty`, `price`, `total`, `cur`, `cat` |

No event other than `purchase` ever carries a value, so nothing else can count as revenue. No name, email, address or payment detail is ever sent.

## 4. Components

### 4.1 Script injection

- One callback on `wp_enqueue_scripts` registers and enqueues the engine script: `src` is the tag source (4.10) plus `scriptPath` plus `?k=<key>`, version `null`, `array( 'strategy' => 'defer', 'in_footer' => false )`. Block themes render the template before `wp_head()` and classic themes after it; a script enqueued here is printed by both.
- The handle and every other name that reaches the HTML avoid the engine's list of words that content blockers match (`FORBIDDEN_PUBLIC_WORDS` in `src/contract.ts`). The plugin directory name contains one of those words, so the front end never requests a file from the plugin directory: the small front end code is printed inline.
- A `wp_resource_hints` filter adds a `preconnect` to the engine origin in direct mode.
- A `wp_script_attributes` filter, matched on the tag id `<handle>-js`, adds the attributes that keep page optimizers from combining or delaying the tag: `data-no-optimize="1"`, `data-no-minify="1"`, `data-cfasync="false"`. The filter reaches the enqueued external tag in block themes and classic themes, and `script_loader_tag` already sees the added attributes, so no `script_loader_tag` filter is used. The tag is printed once, in the head, with `defer` and `data-wp-strategy="defer"`.
- The tag is not printed when, checked in this order: the plugin is not configured; the request is admin, feed, REST, preview, customizer or embed; the page address holds an order id (order received, order pay, view order) and that setting is on; the current user has an excluded role (on a multisite network a super admin counts as `administrator`, because a network admin often has no role on the site itself); the filter `cawp_print_tag` does not return `true`; or "Print the script tag" is off.
- The filter `cawp_print_tag` (`bool $print = true`) is only asked when none of the built-in exclusions before it applies, so it can remove the tag but never add it back, and only the value `true` keeps the tag (a truthy non-boolean does not).
- With "Print the script tag" off the footer queue (below) is still printed: a consent tool adds the tag, and the script replays the queue when it loads. Every other exclusion drops the queue too.
- Everything the plugin tells the page goes through one inline block printed at `wp_footer` (priority 15, `Frontend\FooterQueue::PRIORITY`) by `wp_add_inline_script()` on a handle without `src`. It only pushes to `window.<ns>q`. The queue is replayed when the deferred script starts, so the order of the two does not matter and no template hook is needed. Inline output goes through the WordPress script API so a nonce based content security policy can decorate it.
- Sites with a content security policy need the engine origin in `script-src` and `connect-src` in direct mode, and `connect-src 'self'` for the store code's sync call to `/?wc-ajax=cawp_sync` (the store code itself runs inside the footer block, which is already inline). The guide says so.

### 4.2 Settings page

One page under Settings, capability `manage_options`, per site on a network. Tabs: Connection, Script, Store, Privacy, Status.

| Control | Maps to | Engine evidence |
|---|---|---|
| Engine URL (origin, `https`) | The host that serves the script and takes events | `docs/client-sites.md` section 2 |
| Client site key (20 characters, public) | `?k=` on the tag | `src/client/boot.ts:59-63` |
| Test connection (one button for every check) | (1) discovery: reads `scriptPath`, `collectPath`, `namespace` and the `proxy` capability, stored and shown read only; (2) the API key, through `GET .../agent/v1/openapi.json` with `X-Api-Key`; (3) only when discovery reported `proxy: true`, the proxy check below. No secret is sent before discovery proved the origin is an engine install, redirects are reported and never followed, and the result (status codes only, never a secret) is kept in the transient `cawp_last_check` for 30 days | `src/routes/contract.ts` |
| Print the script tag | The client site snippet. Off means a consent tool adds the tag; the page shows the snippet to copy | `docs/privacy.md` ("Where consent or an objection link applies") |
| Tag source: engine / this site through my edge rule / this site through WordPress | Where `src` points. The third choice is only offered when the last discovery answer had `proxy: true` | `docs/client-sites.md` sections 4 and 4a (1.4.0) |
| Proxy secret (only with the third tag source) | `X-EC-Proxy-Key` on proxied posts and on the proxy check | `src/keys/proxy-secret.ts` (1.4.0) |
| Test connection, proxy step | `GET .../proxy/check?k=<client site key>` with `X-EC-Proxy-Key`: 200 means the secret belongs to the site key; 403 means it does not, without saying why. A new or rotated secret applies on every engine isolate within 60 seconds, so a 403 or no answer right after creation is not final: the page repeats the step for about a minute (window 75 seconds from the first try, at most one engine call per 5 seconds, enforced on the server) and shows the progress in an `aria-live` line, then reports the refusal. Any other answer is final at once. Without JavaScript the page says to test again in a minute; no request blocks for a minute | `src/routes/proxy-check.ts` (1.4.0) |
| Site id (empty for a linked host) and API key | `site` and `X-Api-Key` of the keyed endpoint | `src/agent/routes.ts:329-343`, `docs/client-sites.md` section 3a |
| Send test (button) | A keyed call that stores nothing and proves key, scope and site | One item with a reserved name is rejected per item and writes no row (`src/core/agent-events.ts:73-74`) |
| Opt-out labels | `data-<prefix>optout-off` and `-on` | `src/client/boot.ts:312-320` |

The Script tab states in plain text that outbound links, downloads, forms, screen width, link rules and privacy signals are set in the engine's Settings and apply to every site that loads its script. There are no controls for them.

Controls that are the plugin's own behavior, labeled as such:

- Roles that are not counted (default: administrator, editor, shop manager). The engine's `excludeEditors` does not cover client sites (`docs/client-sites.md` section 4).
- Skip pages whose address holds an order id (default on).
- Store: event groups (product and list views, cart events, checkout steps, orders), per line item events, countable order statuses, coupon codes as values, orders created outside checkout, orders of visitors who objected.
- Privacy: "Remove all plugin data on uninstall" (checkbox, default on). It controls whether uninstalling removes the options, the plugin's order meta and the outbox table.
- Status: connection result, queue counts, age of the oldest waiting entry, last error, the last "Send test" result, a "Send test" and a "Retry failed" button, a debug log switch (WooCommerce logger, key and session ids never logged).

Options are registered with `register_setting()` and sanitize callbacks, stored per site, not autoloaded where large. The API key and the proxy secret are never part of any REST or form output. A changed engine URL clears the stored discovery answer and proxy check through `Options::clear_contract()`, because both belong to the old engine; every option write goes through `Support\Options`.

The page's own JavaScript and CSS (`assets/admin/settings.js`, `settings.css`) are read by PHP and printed inline on the settings page only, for the same content blocker reason as the front end (4.1): the admin requests no file from the plugin directory.

"Send test", "Retry failed" and the queue resume after a successful "Send test" use the write side next to the read only `QueueFigures`: the interface `Support\QueueControl` (`retry_failed(): int`, `resume(): void`, `probe(): bool`, `last_test(): ?array`; `probe()` runs the "Send test" key check only while the queue is paused and resumes on a pass, and "Test connection" calls it after a passing API key step), implemented by `Woo\Queue\Control` and registered by the order module with `Plugin::provide_queue_control()`; the page reads it through `Plugin::queue_control()` and shows no queue buttons while it is null (no WooCommerce). The two buttons are forms posting to `admin-post.php` with the actions `cawp_send_test` and `cawp_retry_failed` (nonce action equal to the action, capability `manage_options`). The order module answers them and redirects to the Status tab with `cawp_queue` set to `test_ok`, `test_failed`, `not_ready` or `retried_<n>`, which the tab shows as a notice. "Send test" sends one item named `_cawp_test`, which the engine rejects as `reserved_name` without storing anything.

### 4.3 Opt-out: shortcode and block

- Shortcode `[cookieless_analytics_optout label="" label_out="" class=""]` and a dynamic block (API version 3, `block.json`, server rendered through `render_callback`). Both call one renderer.
- Output: `<button type="button" class="wp-element-button" data-<prefix>optout data-<prefix>optout-off="..." data-<prefix>optout-on="...">`. Default label: "Stop counting my visits"; opted out label: "Count my visits again". The prefix comes from the discovered namespace. The script paints `aria-pressed` and the state attribute itself.
- The block name and its CSS class avoid the blocked words. Block supports: color, typography, spacing, alignment. The editor script is plain JavaScript on `wp.blocks`, `wp.blockEditor`, `wp.element` and `wp.components`, read from `editor.js` and printed inline on the handle `cawp-optout-editor` (the `editorScript` in `block.json` is that handle, not a `file:` path), so the repository needs no build tool and nothing is requested from the plugin directory.
- The control only works where the script runs. When the tag is not printed for the current viewer, a user who can manage options sees a short note under the control; visitors see nothing extra.
- The server side honors the same flag: see 4.5 and 4.6.

### 4.4 WooCommerce module: loading and declarations

- Loads only when WooCommerce is active and at least the minimum version; otherwise the rest of the plugin keeps working.
- `before_woocommerce_init` in the main file declares `custom_order_tables` and `cart_checkout_blocks` compatible through `FeaturesUtil::declare_compatibility()`.
- Headers `WC requires at least` and `WC tested up to` are set. `Requires Plugins` is not, because WooCommerce is optional.
- Orders are read and written through the CRUD API only (`wc_get_order()`, `get_meta()`, `update_meta_data()`, `save_meta_data()`), never post meta.

### 4.5 WooCommerce events sent by the page

**Page context events.** At `wp_footer` the plugin looks at the query, not at template hooks: `is_product()`, product archive or taxonomy or product search (ids from the main query), `is_cart()`, `is_checkout()` without the order received and order pay endpoints. It pushes one event with static data, at `wp_footer` before the footer block is printed (for example priority 10; the block prints at 15), and adds its inline store code to the same block through `Plugin::module( Frontend\Boot::class )->footer_queue()->add_code( 'shop', $js )`. Product and list pages hold no visitor data, so page caches can store them. The inline code skips these events when the navigation type is reload or back or forward, so a reloaded checkout does not count twice.

**Cart and coupon events.** They come from a cart difference, not from single cart hooks:

1. `woocommerce_cart_loaded_from_session` takes a snapshot: quantity per cart item key, and the applied coupon codes.
2. At `wp_footer` and at `shutdown` (before WooCommerce saves the session) the current cart is compared with the snapshot. A higher quantity or a new line is `add_to_cart` with the change, a lower quantity or a missing line is `remove_from_cart`, and coupon changes become `apply_coupon` and `remove_coupon`. The snapshot then moves forward.
3. Nothing is derived when `woocommerce_cart_emptied` fired in the request (the cart is cleared after an order), when the request is not a visitor's front end, AJAX or Store API request, when no WooCommerce session exists at the end of the request, or when the tag would not be printed for this user.

This covers the classic form post, the classic AJAX button, the Store API (blocks), quantity changes, the undo link and removals with one mechanism. It cannot count twice when two hooks fire for one change, and a plugin that fills and empties the cart inside one request produces no event.

**Session queue.** Derived events go into a small record next to the visitor's existing WooCommerce session (a transient `cawp_v_<32 hex>`, named after a salted hash of the session's customer id), not into the session row: WooCommerce 11.3 refuses a Store API checkout (409 "Your cart changed during checkout") when another request saved the session row after the checkout request loaded it, and the sync call runs while the shopper is on the checkout page. The record holds at most 20 entries, each dropped after 30 minutes, with a random 8 hex character id each. It exists only while a WooCommerce session exists; the plugin never starts a session and never sets a cookie. Writes are merged per key on a fresh read, so concurrent requests do not bring back entries that were handed out.

**Delivery.** Two paths, both ending in a push to `window.<ns>q`:

- Next page render: when the record holds entries at `template_redirect`, the plugin sends no-cache headers, defines `DONOTCACHEPAGE` and prints the entries in the footer block, then removes them. WooCommerce prints its own "added to your cart" notice into the same response, so this adds no new caching requirement. A page a script fetched is not a render the browser runs: the classic cart script (`cart.js`) fetches the cart page with jQuery AJAX for "Update cart", remove and undo and keeps only the cart form of the answer. A request with `X-Requested-With: XMLHttpRequest` or a `Sec-Fetch-Dest` other than a document or a frame therefore leaves the entries, and its own changes, in the record for the sync call that its `updated_wc_div` signal starts.
- Without a page load: the inline code calls the sync endpoint after any of these signals, debounced into one call:
  - jQuery events of the classic WooCommerce scripts on `document.body`: `added_to_cart`, `removed_from_cart`, `updated_wc_div`, `updated_cart_totals`, `wc_cart_emptied`, `applied_coupon`, `removed_coupon`, `updated_checkout`.
  - The DOM events `wc-blocks_added_to_cart` and `wc-blocks_removed_from_cart` on `document.body`. Current blocks dispatch the first after an add from a product list and after a quantity increase in the Mini-Cart.
  - A change of the `wc/store/cart` data store (`wp.data.subscribe`, comparing item keys, quantities and coupon codes). The store only exists on pages with the Cart or Checkout block; there it reports quantity changes and removals, which fire no DOM event. The code looks the store up by its name through `wp.data.select( 'wc/store/cart' )` and never reads the global `wc.wcBlocksData`: WooCommerce logs a console warning when inline code without the `wc-blocks-data-store` dependency reads it.
  - A `PerformanceObserver` on resource entries (`fetch` and `xmlhttprequest`) whose path is a cart writing Store API route (`/wc/store/v1/batch`, `/wc/store/v1/cart/<action>`) or whose query is a cart writing `wc-ajax` action (`add_to_cart`, `remove_from_cart`, `apply_coupon`, `remove_coupon`, `update_order_review`). It is the only signal for a removal in the Mini-Cart, which runs on the Interactivity API, has no `wp.data` store and fires no event on removal. Reads (`GET /wc/store/v1/cart`, `get_refreshed_fragments`) and the plugin's own `cawp_sync` call are ignored.

  An add from the classic product form reloads the page and is delivered on that render. A cart change the page does not notice is delivered on the next page render.

**Sync endpoint.** `POST /?wc-ajax=cawp_sync`, `text/plain`, body `{"s":"<sid>"}`, `{"o":1}`, `{}` (the page script was not ready: only the request's signals are recorded) or `{"a":["<id>",...]}` (acknowledgment, up to 20 entry ids). The answer is `{"e":[["<id>","<name>",{props}],...]}` or `{}`.

- Answers only when a WooCommerce session already exists; otherwise an empty object and no write.
- Stores the session id (pattern `^[a-z0-9]{20}$`, `Engine\Limits::SID_RE`) and the time in the visitor record, or the objection flag, plus the `Sec-GPC` and `DNT` signals of the request. It returns the waiting entries and keeps each one until the page acknowledges it: the inline code sends each id once per page, then acknowledges with a keepalive `fetch`, so a page that navigates away while the answer is on its way loses nothing. `Cache-Control: no-store`.
- After `{"o":1}` the waiting cart events are dropped and no new ones are queued for that visitor until a later sync call reports a session id again.
- The sync URL the page prints carries a nonce of the action `cawp_sync` (`_wpnonce`), and a call without a valid one is answered `{}` and writes nothing. The nonce is the same for every logged out visitor, so it only proves that the call comes from a page this site printed. A page that a page cache kept for longer than the nonce lifetime (12 to 24 hours) gets `{}` until the cache refreshes; the waiting cart events stay queued and are handed out by the next fresh page. `Origin` or `Sec-Fetch-Site` must be present: `Origin`, when present, must be the site's own origin and `Sec-Fetch-Site`, when present, must be `same-origin`. That stops another site from binding its own session id to a shopper. The call changes only the caller's own session, so it needs no capability.
- Bot user agents and an empty user agent get an empty answer. At most 30 calls per minute per session, counted in the visitor record.
- Called on every cart and checkout page load, so the server knows a fresh session id before an order can be placed.

**Opt-out and privacy signals on this path.** Before it reads `window.<ns>.sid` the inline code checks the read-only off flag `window.<ns>.off` (engine 1.4.0) and, on older engines, `localStorage["data-<prefix>optout"]`. When set it sends `{"o":1}` and no session id. The sync call is the browser to server transport of that state: the flag exists only in the browser, and orders are reported by the server, so without this call the server could not know that the shopper objected. The flag is authoritative when the page reported it, because it already applies the engine's privacy signal setting. The server cannot read that setting (`signals`), so it also records whether the sync request or the request that placed the order carried `Sec-GPC: 1` (and `DNT: 1`), and treats `Sec-GPC: 1` as an objection whenever no flag was reported for the session (older engine, or no sync call before the order).

### 4.6 WooCommerce events sent by the server

**Session attach.** At `woocommerce_checkout_order_created` (classic checkout) and `woocommerce_store_api_checkout_order_processed` (Checkout block), and as a fallback at `woocommerce_new_order` for orders created in a visitor request by other code (express buttons), the plugin copies the session id, its time and the objection and signal flags from the visitor record next to the WooCommerce session (`Woo\Page\Attribution::current()`, the one record the sync endpoint writes) into its own outbox rows for that order, together with the `Sec-GPC` and `DNT` headers of the request that places the order. Nothing in the order path writes the WooCommerce session row (the Store API checkout would refuse the order). In a checkout request the record is read once before WooCommerce creates a customer account (`woocommerce_checkout_process`, `woocommerce_store_api_checkout_update_customer_from_request`), because signing the new customer in changes the session's customer id, which names the record. Every placed order gets a held `sale` row that carries the session id until the order counts. The session id is never written to order meta, so it cannot leave through the REST API, webhooks or exports. It is deleted when the purchase is acknowledged, and in any case after 24 hours.

Nothing is queued while no engine URL and API key are set; an order placed in that time is reported only when it changes after the connection is set up (paid, edited or refunded), and then in full, because no objection could be recorded for it.

**Which orders count.**

- Created through `checkout`, `store-api` or `subscription` (renewals). Orders created in the admin, by the REST API or by imports are left out unless the setting or the filter `cawp_order_sources` includes them.
- Not placed by a user with an excluded role.
- The filter `cawp_report_order` (`bool $report`, `int $order_id`, `string $type`) can only remove an order: only `false` changes the answer.
- Countable statuses: `wc_get_is_paid_statuses()` (processing, completed, and whatever a shop adds through the WooCommerce filter) plus on-hold. On-hold is included because bank transfer and check orders would otherwise be reported days later, after the session id has expired; a later cancellation voids them.
- Draft, pending and failed orders are never reported.

**Lifecycle.** One function, `Reconciler::evaluate( $order )`, compares what the order should look like in the engine with what the plugin recorded as reported, and queues the difference. It runs from `woocommerce_new_order`, `woocommerce_order_status_changed`, `woocommerce_order_refunded`, `woocommerce_update_order`, `woocommerce_trash_order`, `woocommerce_untrash_order` and `woocommerce_before_delete_order`, and is safe to run any number of times. With the legacy posts storage authoritative it also runs from `trashed_post`, `untrashed_post` and `before_delete_post` for `shop_order` posts: the orders list and the order edit screen are then the WordPress posts screens, whose Trash, Restore and Delete Permanently actions call `wp_trash_post()`, `wp_untrash_post()` and `wp_delete_post()` and fire no WooCommerce order hook. A data store delete that fires both hooks is evaluated once. The store suite drives those wp-admin requests in legacy storage.

| Situation | Queued operation |
|---|---|
| Order placed at checkout, session id present | `placed`: `add_shipping_info` (when the order ships) and `add_payment_info` |
| Order countable, nothing reported | `sale`: `purchase` with value, currency, order reference, session id when valid, plus `purchase_item` events |
| Refund created (admin, gateway, or the automatic one WooCommerce creates when the status becomes refunded) | `refund`: `{ name, oid, rid, refund, cur, ts }`, amount from `$refund->get_amount()`, time from the refund |
| Reported order becomes cancelled or failed, or is trashed or deleted | `void` |
| Reported order's total or currency changed, first report at most 6 days old | `sale` again (the engine replaces the amount) |
| Order was never reported (older than the plugin, wrong source, excluded role) | Nothing, also for its refunds |
| A skipped `sale` whose order counts again (a failed payment paid later) | The `sale` is reopened |

**Order reference.** `oid` is `<order id>.<10 hex characters of HMAC-SHA256(order id, per site secret)>`. It is stable, cannot be guessed from outside, and differs between sites that share one engine site, so no prefix setting is needed. It is not a one-way value: the order id stays readable for anyone who reads the engine's data, and the texts say "an order reference made of the internal order id and a keyed hash" (the internal id can differ from the order number a sequential numbering plugin shows). `rid` is the WooCommerce refund id. The reference and the event name used are stored with the reported state, so a refund years later still matches even if a filter renamed the event meanwhile.

**Values.** `val` is `$order->get_total()`: what the customer was charged, tax and shipping included. Refund amounts use the same basis, so the sum of refunds never passes the order value. `cur` is the order's currency; the engine keeps currencies apart, so no conversion happens. Tax, shipping and discount totals travel as properties. A currency code the engine does not list is reported in the status panel and not sent.

**Coupons.** Applied and removed coupons are cart events (4.5). The purchase carries the coupon codes, joined and cut to 128 characters, and the discount total. With "coupon codes as values" off the purchase carries a boolean instead, for shops with personal codes.

**Subscriptions** (when the extension's functions exist). A renewal order passes the same status path and is reported once as a `purchase` with `type` renewal, without a session. Parent, switch and resubscribe orders get their `type` the same way. There is no second hook on renewal payment, so a renewal cannot be sent twice. Status events of a subscription (cancelled, expired, on hold) are not sent: they carry no revenue and no session, and the engine shows such events nowhere.

**Objection policy.** An order whose shopper opted out, or whose session id the engine rejects after a privacy signal was seen, is reported without session and without path, as a `purchase` with `val`, `cur`, `oid` and `ts` only: no properties, no `purchase_item` events and no checkout steps, nothing about the visitor. Its refunds and voids are sent as usual (refund amount, currency and time; the void with the reference only), and the privacy texts say so. The setting "Do not report orders of visitors who objected" skips such orders completely.

**Objection on the order.** The objection is also written to the order as protected meta `_cawp_objected` (`ReportedState::OBJECTED_KEY`) at placement, and when an `invalid_sid` answer follows a privacy signal. `OrderSnapshot::$objected` reads it from the order, or for a renewal, switch or resubscribe order from the subscription named in `_subscription_renewal`, `_subscription_switch` or `_subscription_resubscribe` and from that subscription's parent order. `Reconciler::decide()`, `need()` and `PayloadBuilder::sale()` treat the order flag like the row flag, and a sale row created later (the held row skipped after 7 days and deleted 30 days later, a renewal) gets `FLAG_OBJECTED` from it. Orders without a recorded objection (created outside a visit, placed while the connection was missing, renewals of such orders) are reported in full; the privacy texts say so. The key is hidden from REST answers and removed on uninstall with the data setting, like `_cawp_reported`.

**Dedupe, including a reloaded thank-you page.** Four layers:

1. The browser never sends a purchase, so a reload has nothing to repeat.
2. The outbox has a unique key on order, operation and reference, so two requests that fire the same hook queue one row.
3. The reported state on the order (protected meta: event name, reference, value, currency, time, reported refund ids) decides whether anything is left to send.
4. The engine stores one row per order reference and one per refund id.

### 4.7 Keyed client, queue and retry

**Outbox table** `{prefix}cawp_outbox`, one per site, created with `dbDelta` on first use (version option `cawp_outbox_version`): id, order id, operation (`placed`, `sale`, `refund`, `void`), reference (refund id or empty), event time, session id (nullable), the time the page reported it (`sid_at`, for the 24 hour rule), flags, state (held, due, sent, failed, skipped), attempts, next attempt time, last error code, `meta` (`<event name>|<order reference>` for the void of a deleted order, whose meta is gone at send time), created time, updated time (purge age). `held` is a `sale` row created at placement that keeps the session id until the order counts, or a refund that waits until its purchase is acknowledged. Unique key on (order id, operation, reference); index on (state, next attempt time). Payloads are built from the live order at send time, so a retry always sends current data. Sent rows are deleted after 30 days, failed rows after 90; the durable record is the reported state on the order.

**Runner.** One Action Scheduler action, `cawp_flush`, group `cookieless-analytics`, queued when a row becomes due and no flush is pending, and scheduled again for the next due time while rows wait. Nothing is sent inside a shopper's request. A single flight lock keeps two runners apart. Action Scheduler ships with WooCommerce, and the server path only exists with WooCommerce, so there is no second scheduler to maintain. A daily action `cawp_cleanup` purges old rows, expired session ids and stale locks; it is scheduled on activation, on admin requests and with the first queue write, and it runs a paused queue's key check too. Every run deletes session ids reported 24 hours ago or earlier before any early return (pause, missing configuration, a 429 wait, another runner) and keeps a flush scheduled for the next session id expiry, so an id is deleted after 24 hours also on a quiet store or with a paused queue. Deactivation unschedules `cawp_flush`, `cawp_cleanup` and `cawp_proxy_daily_check`; activation schedules the cleanup and one flush.

**Batching.** Up to 20 events per call and up to 10 calls per run; a run that used its 10 calls schedules the next run 10 seconds later. A purchase, its `purchase_item` events (the first 19 lines) and the `placed` events of the same order may share a call. A refund or void is only sent when its order is recorded as reported, which puts it in a later call than its purchase. A session id older than 24 hours is left out.

**Answers.**

| Answer | Action |
|---|---|
| 200, item not in `rejected` (accepted or duplicate) | Row sent; reported state updated; session id deleted |
| `invalid_sid` | Remove the session id and send again in the same run. With a recorded privacy signal the objection policy applies |
| `invalid_ts` | Send once more without `ts` (clock difference), then fail |
| `unknown_order` on a refund or void | Final: the order is outside the engine's detailed data window. Shown in the status panel |
| Any other per item reason | Final, shown with its reason |
| 429 | Wait `Retry-After`; not counted as an attempt |
| 404, 401, 403, any 3xx redirect, 400 `unknown_site`, 400 `site_not_allowed` | Configuration problem (a firewall or a moved engine is not fixed by retrying): pause the queue, show an admin notice, keep the rows; resume after a successful "Send test", after "Test connection" with a passing API key step and a passing key check, or on its own: a paused run repeats the "Send test" key check one hour after the pause, then at doubling intervals up to a day, and resumes on a pass. A resume by that check stores its time (`probe_resumed_at` in `cawp_queue`) and keeps the count of checks, so a pause less than an hour later (an engine rule that passes the key check and refuses order payloads) continues the doubling instead of starting at one hour again; a resume by "Send test" or "Test connection" clears both |
| 400 `invalid_body` or another 400 | The rows of that call fail; repeating the call gives the same answer |
| Network error, timeout, 5xx, a 200 that is not the engine's answer, any other status | Retry with growing delays (1 minute up to 24 hours), give up after 7 days. Events without an order reference (`placed`, `purchase_item`) are dropped from the retry, because the first attempt may have been stored |

**HTTP.** `wp_remote_post()` with a fixed URL built from the stored origin and a constant path, `redirection => 0` so the key never follows a redirect, TLS verification on, short timeouts, a response size limit, and a user agent that names the plugin and its version.

### 4.8 Key storage and security

- **Three kinds of key.** The client site key is public and is printed in the page. The API key (`<8 characters>.<43 characters>`, scope `write:events`) and the per-site proxy secret (43 base64url characters, only for the WordPress proxy) are secrets and never leave the server except in their own request header to the engine origin.
- **Secrets at rest.** Each secret is either a constant in `wp-config.php` (`CAWP_API_KEY`, `CAWP_PROXY_KEY`; preferred, the field is then hidden), or an option encrypted with `sodium_crypto_secretbox` under a key derived from the site's salts. That protects a database dump; it does not protect against someone who can read `wp-config.php`. The settings page shows only the 8 character prefix of the API key, never any part of the proxy secret, and offers "Replace". When the salts change, the page asks for the secret again. Neither secret is ever logged, printed, or put in an error message.
- **Least privilege.** The guide asks for a key with `write:events` only and one site. The plugin never asks for a read scope.
- **Fixed target.** The engine origin is validated on save: `https`, a host name, no user info, no path. Requests go only to that origin and to constant paths. Private and loopback addresses are refused outside a local environment type.
- **Input.** Every visitor supplied value is checked against the engine's own patterns before use. Settings writes need `manage_options` and a nonce; the buttons use nonce checked admin requests.
- **Order reference secret.** A random per site value created on activation and stored as an option that is not autoloaded.
- **Logs.** Off by default. Keys, the proxy secret, session ids, order references and visitor addresses are never written.
- **No cookies, no browser storage.** The plugin sets none and writes nothing to `localStorage` or `sessionStorage`. It reads one `localStorage` key, the engine's opt-out flag. The visitor record next to the WooCommerce session holds the page session id for at most 24 hours (the transient expires with it and every write drops an expired id), the opt-out and signal flags, waiting cart events (30 minutes) and a call counter.

### 4.9 Rate limiting

| Where | Limit | Why |
|---|---|---|
| Outbound, keyed endpoint | 20 events per call, 10 calls per run, one runner at a time, `Retry-After` honored | Engine default of 60 calls per minute per key |
| Inbound, sync endpoint | Existing WooCommerce session required, 30 calls per minute per session (counted in the visitor record), origin check, bot check, body up to 1 KB | Cheap for real shoppers, useless for anyone else |
| Inbound, WordPress proxy (gated) | Token bucket per visitor (20 burst, 1 per 2 seconds), keyed by an HMAC of the address with a daily key from `wp_salt( 'nonce' )` (the address itself is never stored), refused with a silent 204; token bucket per site (300 burst, 20 per second), refused with 503 and `Retry-After`; filter `cawp_proxy_limits` adjusts both within bounds; body up to 8,192 bytes; a circuit breaker toward the engine | No open relay, bounded PHP load |
| Admin buttons | One call per click, capability and nonce. The only repeat is the proxy step of "Test connection": at most one engine call per 5 seconds inside a 75 second window, bounded on the server | No loop can be built on them |

### 4.10 Tag source modes and the proxy

**Direct (default).** The tag loads from the engine origin and the script posts there. The engine answers the event path with `access-control-allow-origin: *` and the script's posts need no preflight (`src/middleware-core.ts:47-59`, `docs/integration.md`). No WordPress request is involved, which matters on cached sites.

**This site through my edge rule.** The operator routes the script path and the event path on the WordPress site's own zone to the engine (`docs/client-sites.md` section 4). The plugin only changes the tag's origin to the site's own. No engine change is needed. The guide warns that the visitor's address must survive the hop and gives a two device check to confirm that visits stay apart.

**This site through WordPress (needs engine 1.4.0).** Offered only when the discovery answer has `proxy: true`; an answer without the field means the install has no proxy mode, and the plugin keeps the plain script. Switched on only after "Test connection" got a 200 from `proxy/check` for the configured client site key and proxy secret (gaps A1 and A2). A new or rotated secret applies on every engine isolate within 60 seconds, so `proxy/check` can answer 403 right after creation; "Test connection" repeats the check for about a minute before it reports a failure (4.2). When a later discovery answer lacks the capability, the tag falls back to direct mode and the status panel says why.

- Tag URL: the front end asks the filter `cawp_proxy_script_url` (`string $url = ''`, `string $site_key`) for the script URL in proxy mode. The proxy module answers with its script route URL, without `k`, on the site's own origin (same scheme, host and port as `home_url()`); the front end appends `?k=` or `&k=`. Any other answer, or no answer, keeps the tag on the engine origin.
- Settings: the controls for `proxy_ip_header`, `proxy_trusted_ranges` and `proxy_country_header` are on the Script tab next to the proxy secret, shown only with the proxy capability and toggled with the proxy secret row (`Admin\SettingsSchema::PROXY_FIELDS`). `Admin\SettingsSchema::NOT_SHOWN` is empty; the schema test fails for a setting with neither a control nor that listing.

- Script: served from the REST route `cawp/v1/s` on the site, sent raw through `rest_pre_serve_request`. The engine script is fetched from the engine origin plus `scriptPath` without key or secret and taken only as a 200 with a JavaScript content type, not empty, at most 128 KB. The copy is stored with its SHA-256 and source URL (`Proxy\WpStateStore`, transient `cawp_px_script` or the object cache group `cawp_proxy`); a copy whose hash or source no longer matches is never served. It is fresh for an hour and revalidated with `If-None-Match`; while the engine is down a copy of up to a day is served with `max-age=300`, with at most one refresh attempt per 30 seconds. Answers carry the engine's `ETag`, `Cache-Control: public, max-age=3600`, `nosniff` and 304 on a match; 404 while the proxy is not in effect, 503 while no copy exists. A REST path is used because many nginx setups answer unknown `.js` paths without reaching PHP. The tag has no SRI `integrity` attribute: the engine changes its script with its settings, and a page cache holding an old hash would make browsers refuse the new script and silently stop counting; the hash checked copy is the integrity guarantee.
- Events: the script posts to the site's origin plus `collectPath`, at the origin root, so the plugin answers exactly that path early in the request. The script itself may be served from any URL of the site, but the event path is always the origin root `collectPath`: a subdirectory install, or a host whose web server does not route that root path to PHP, cannot use proxy mode and keeps the direct or edge rule mode (gap A3). The settings page states the limit next to the choice.
- Accepted: `POST` only, body up to 8,192 bytes, valid JSON with `v: 1`, `t` one of `pv`, `en`, `ev`, and `k` equal to the configured key. Anything else gets 204 and is not forwarded. `Origin`, when present, must be the site's own.
- Forwarded: a body rebuilt from the checked fields (`EventBody`: the engine's own types, ranges and lengths; unknown and revenue fields dropped; a post with an invalid field is not forwarded); `User-Agent` from the visitor; `Accept-Language`, `Sec-GPC`, `DNT`, `Sec-CH-UA-Mobile`, `Sec-CH-UA-Platform` only in the form the engine reads; `Content-Type: text/plain`; `Origin` set to the site's registered `https` origin (required: the engine drops a proxied post without it and answers a foreign origin with 403); `X-EC-Proxy-Key` with the site's proxy secret; `X-EC-Client-IP` with the visitor's address (required); `X-EC-Country` only from a trusted edge header and only as two capital letters other than `XX`. Never forwarded: cookies, `Authorization`, `Referer`, any `X-Forwarded-*`, `X-Api-Key`. The WordPress default user agent is on the engine's bot list (`src/data/agents.json`), so a proxy that forgets the visitor's user agent loses every event; a test pins this.
- Client address: `REMOTE_ADDR` by default. A header such as `CF-Connecting-IP` is used only when the operator lists the trusted proxy ranges and `REMOTE_ADDR` is inside them. The engine requires `X-EC-Client-IP` on every proxied post, drops a missing, unparseable, loopback or unspecified address, and never falls back to the connection address; the plugin has no fallback either. The engine (1.4.0) accepts exactly one address of at most 45 characters made of hex digits, colons and dots: a list, brackets, a port or an IPv6 zone id makes it `invalid`, and an IPv4-mapped IPv6 address counts as its IPv4 address, so a mapped loopback address is refused too. The plugin therefore forwards one plain address: it never forwards a list, a bracketed address, a port or a zone id, and it applies the same mapped address rule before it forwards. Behind a local reverse proxy `REMOTE_ADDR` is a loopback address, so the operator must name the trusted header. A request whose client address cannot be determined is answered with 204 and not forwarded.
- Answers: 204 and 503 with `Retry-After` pass through, so the script's own retry schedule works. The engine's per-site ceiling (`proxyRateLimitPerMinute`, default 3000) answers 503 with `Retry-After`. A wrong or revoked proxy secret is answered with 204 like a good one, so `Proxy\Recheck` (WP-Cron `cawp_proxy_daily_check`, daily while the proxy is chosen, scheduled on `admin_init`) repeats discovery and the proxy check and stores both answers: a refused secret or a lost capability switches the tag back to direct mode, a network failure keeps the last result. Page views and events are forwarded before the answer; engagement updates are answered first and forwarded after the response is flushed. A timeout, a network failure or a 5xx toward the engine is answered with 503 and `Retry-After: 5`; an engine 503 without `Retry-After` passes through as such, and an engine `Retry-After` is capped at 3600. A 403 and other 4xx or 3xx answers give 204 and are noted for the admin. Five failures in a row, each within 60 seconds of the last, open the circuit for 60 seconds, doubling up to 900; while it is open posts are answered with 204 and not forwarded (the script does not resend a 204), and after the open time one probe goes through (others are held 10 seconds), whose success closes it.
- Admin: `Proxy\Boot` shows notes to users with `manage_options` on the dashboard, the plugins screen and the settings page for a subdirectory install, an engine origin equal to the site, and the last problem of the event route (no visitor address, engine refused, engine down or breaker open, unexpected answer). The Status tab shows the same notes (`Proxy\Boot::status_notes()`): with a subdirectory install or a self target the tag row names the engine as the source, because `Options::effective_tag_source()` only knows the settings and the engine's answers.
- Cost, stated in the guide: every page view becomes at least two uncached PHP requests plus an outbound call. Direct mode has no such cost.

### 4.11 Privacy, uninstall, translations

- `wp_add_privacy_policy_content()` registers a text that names the engine host, the absence of cookies, the opt-out control, the configured label of the opt-out control, what is sent for an order (amount, currency, time, an order reference made of the order's internal id and a keyed hash, order properties), what an objection means for an order under the current "Do not report orders of visitors who objected" setting (amount, currency, time and reference only, or nothing, also for the renewals of a subscription bought that way; refunds still sent with their amount and a cancellation with the reference), that an objection is known only for orders placed in a visit where it reached the plugin, that a session id waits with an order report and is used for at most 24 hours before a scheduled job deletes it, that the cart events of a visit wait next to the cart session for at most 30 minutes and its session id is used there for at most 24 hours, and in proxy mode that the visitor address passes through WordPress and a keyed hash of it is kept for about 100 seconds.
- The protected order meta `_cawp_reported` and `_cawp_objected` are removed from WooCommerce REST order answers (`Woo\Orders\RestMeta` on `woocommerce_rest_prepare_shop_order_object` and the version 1 `woocommerce_rest_prepare_shop_order`), which order webhooks use too.
- `uninstall.php` honors "Remove all plugin data on uninstall" (default on), read per site of a network through `Support\Options::remove_data_on_uninstall()` (an absent or unreadable value counts as on). It loads the plugin's autoloader itself, because WordPress includes it while the plugin is inactive. When the setting is on it removes all options, the outbox table, scheduled actions, locks, transients, the plugin's order meta from both order storages, and the queue's past actions with their logs and group. When it is off it removes only pending scheduled actions, locks and transients, so a reinstall finds settings, the order reference secret, the outbox table and the reported state intact.
- Data list for `uninstall.php` (milestone 9), per site:
  - Options, `Support\Options::option_names()`: `cawp_settings`, `cawp_contract`, `cawp_proxy_check`, `cawp_api_key`, `cawp_proxy_secret`, `cawp_ref_secret`. Removed only when the setting is on.
  - Queue options `cawp_queue` (`Woo\Queue\QueueState::OPTION`: pause, last error, last test, purchase counts) and `cawp_outbox_version` (`Woo\Queue\Schema::VERSION_OPTION`). Removed only when the setting is on, and always together with the outbox table: a version option left behind would make a reinstall skip creating the table.
  - Lock rows `cawp_lock_*` (`Support\WpdbLockStore::PREFIX`). Always removed; a lock is never worth keeping.
  - Transients, always removed: every option row `_transient_cawp_%` and `_transient_timeout_cawp_%`, which covers `cawp_last_check` (`Admin\ConnectionCheck::TRANSIENT`, the last "Test connection" result, status codes only, kept 30 days), the visitor records `cawp_v_*` (`Woo\Page\TransientStore::PREFIX`) and the proxy state `cawp_px_*` (`Proxy\WpStateStore::PREFIX`: `script`, `script_lock`, `brk`, `site`, `note`, and `v_<24 hex>` per visitor). `cawp_outbox_retry` (`Woo\Queue\Schema::RETRY_TRANSIENT`, five minutes after a failed create of the outbox table, so `dbDelta()` is not repeated on every request) is one of them. With a persistent object cache transients cannot be listed: `cawp_last_check` and `cawp_outbox_retry` are deleted by name, and so are the proxy's fixed keys, as transients and in the cache group `cawp_proxy` (`Proxy\WpStateStore::GROUP`); the visitor records and the per visitor buckets expire on their own within a day. Every later transient with a fixed name must be deleted by name in `uninstall.php`.
  - The proxy's WP-Cron event `cawp_proxy_daily_check` (`Proxy\Recheck::HOOK`). Always removed. The proxy adds no option, table or meta.
  - Action Scheduler actions `cawp_flush` and `cawp_cleanup`, group `cookieless-analytics`, and their WP-Cron fallback. Always removed: through `Woo\Queue\ActionScheduler::unschedule_all()` (which cancels them) when the site has an Action Scheduler table, and the pending rows directly from `{prefix}actionscheduler_actions` (with their logs), because WooCommerce may be inactive in the uninstall request or on that site; an orphaned recurring `cawp_cleanup` would otherwise stay pending and, once WooCommerce runs again, fail on every run (no callback) until Action Scheduler stops rescheduling it after five failures. With the setting on, every row of the two hooks (complete, failed, canceled), their logs and the group row go too.
  - The outbox table `{prefix}cawp_outbox` (`Woo\Queue\Schema::table( $wpdb->prefix )`) and the protected order meta `_cawp_reported` and `_cawp_objected` (`Woo\Orders\ReportedState::META_KEYS`) in both order storages (`wc_orders_meta`, and every `postmeta` row with those keys through `delete_post_meta_by_key()`, which covers `shop_order` posts in legacy storage and the copy kept by compatibility mode). Removed only when the setting is on.
- Text domain equal to the plugin slug, US English source strings, every string through the translation functions, a `.pot` file in `languages/` (`scripts/make-pot.mjs`: `wp i18n make-pot` in Playground, plus the placeholder audit; `--check` compares the committed file with the source).
- No `load_plugin_textdomain()` call. Translations from translate.wordpress.org land in `wp-content/languages/plugins/`, which WordPress loads on demand for a plugin activated on a site and for a network activated one; the plugin ships no translation files, only the `.pot` in `languages/`. `scripts/playground-i18n.mjs` checks both activations, and the plugin's own `languages/` directory for a plugin activated on the site (WordPress registers the `Domain Path` itself, `wp-settings.php`).
- Code rules: `declare( strict_types=1 )` in every file, one namespace, WordPress Coding Standards clean, no deprecated WordPress, WooCommerce or PHP API, no notice or warning at `E_ALL` on PHP 8.6.

## 5. How other plugins do it, condensed

Versions read from their wordpress.org release tags: Site Kit 1.192.0, MonsterInsights Lite 11.3.0, GTM4WP 2.1.1, Conversios 7.2.28, Analytify 9.1.2, WooCommerce Google Analytics Integration 2.4.5, Plausible 2.6.4, Fathom 3.3.1, Matomo 5.13.1, Burst 3.7.5, Independent Analytics 2.16.4, against WooCommerce 11.3.1. Paid tiers are judged from vendor documentation.

| Plugin | Purchase | Refunds | Cart events | Attribution and dedupe | HPOS declared |
|---|---|---|---|---|---|
| Site Kit | Browser, thank-you page | No | Add only, browser | Order meta flag, order key check | No |
| MonsterInsights | Server on processing or completed (paid add-on) | Server, full and partial (paid, per docs) | Server hooks | Removes revenue on cancel, fail, trash | No |
| GTM4WP | Browser, flagged after print | Server, on `woocommerce_order_refunded` | Browser, cart store difference on blocks | Captured at both checkout hooks | Yes |
| Conversios | Browser, thank-you page | No | Browser | Order flag, also written as post meta | Yes |
| Official GA integration | Browser, thank-you page | No | Browser, Store API data | `_ga_tracked` meta, order key check | Yes |
| Plausible | Browser, thank-you page | No | Server, through its proxy | Order meta flag | No |
| Fathom | Manual snippet | No | No | None | No |
| Matomo | Browser, with a delayed server fallback | No | Whole cart update | Order key check, status list | Yes |
| Burst | Server on paid status | No | Server snapshots | Captured at both checkout hooks, recorded once | No |
| Independent Analytics | Server at order creation, updated on status change | Server, total refunded | No | Configurable statuses | No |

What this plan takes from them:

- Capture attribution at order creation on both checkout types and report on status, as Burst, Independent Analytics and GTM4WP do. Thank-you page triggers are theme dependent and lose guests who never return from the payment page.
- Refunds only work from the server, on `woocommerce_order_refunded`, reported against the parent order.
- Never write order data as post meta.
- One sender per event. The official plugin needed two fixes for duplicate add to cart events; Site Kit suppresses events another plugin already sends.
- Deriving cart events from a cart difference, as GTM4WP does in the browser, is done here on the server where the cart is authoritative.
- Trusting forwarded address headers from any caller, as one proxy does, is not copied.

Decision per event and edge case:

| Item | Decision | Reason |
|---|---|---|
| View item, view list, view cart, begin checkout | Include, page | Product and list pages are cached, so server hooks do not run for most views |
| Add, remove, quantity change, undo | Include, page, from the server side cart difference | 3.1 |
| Coupon applied and removed | Include, page; codes also on the purchase | |
| Shipping and payment info | Include, server, at order placement | WooCommerce checkout is one page and methods are preselected; the shopper submits both when placing the order. The classic checkout and the Checkout block tell the server about method choices through different requests at different moments, and order placement is the one moment both share |
| Purchase, refunds, void on cancel, fail, trash | Include, server | |
| Subscription renewals and parent orders | Include, server, as purchases with a type | |
| Subscription status changes | Exclude | No revenue, no session, no report shows them |
| Failed orders | Exclude | Not revenue |
| Orders created in admin, by REST or import | Exclude by default, setting to include | No visitor; imports would flood |
| Clicks on a product in a list, impressions in related and cross-sell blocks | Defer | Needs impression tracking in the browser |
| Conversion to a base currency | Exclude | The engine reports each currency on its own |
| Guest checkout | Covered | The server reports the order whether or not the thank-you page is shown |
| Thank-you reload | Covered | 4.6 |
| Page caches | Covered | Visitor data is only printed on responses WooCommerce already keeps out of caches |
| Variable products | Covered | Parent id as `id`, variation id as `variant` |
| Currency switchers | Covered | The order's own currency is sent |
| Customer email, name, address for ad matching | Exclude | Against the engine's privacy model |

## 6. Compatibility matrix

| Component | Minimum | Test target | Notes |
|---|---|---|---|
| WordPress | 7.0 | 7.1.5 (latest stable), 7.2-RC3 (release candidate) | 7.0 is what current WooCommerce requires. The readme says "Tested up to: 7.2" (the plugin header leaves that field to the readme): the activation smoke run, the strict harness, the strict store suites (all three order storages), the uninstall and the translation runs passed on 7.2-RC3 (`docs/compatibility.md`). Every Playground suite ran on 7.1.5; the activation smoke run also ran on 7.0 |
| PHP | 8.1 | 8.6.0 natively (lint, PHPCS, PHPUnit); 8.5 in Playground; 8.1 in the minimum version smoke run | 8.1 is the floor WooCommerce enforces from 11.6. The code uses no syntax newer than 8.1; PHPCompatibility checks that statically. Playground CLI 3.1.66 offers PHP 7.4 to 8.5 (and 5.2), not 8.6. 8.3 or newer is the recommendation in the readme |
| WooCommerce | 11.2 (optional) | 11.3.1 | Latest and the release before it, the policy WooCommerce's own extensions follow. Below 11.2 only the store module stays off |
| Order storage | HPOS authoritative, HPOS with compatibility mode, legacy posts | All three | CRUD only; own table for the queue |
| Checkout | Checkout block and Cart block, classic shortcode cart and checkout, Mini-Cart block, AJAX and form add to cart | All | Both checkout hooks; cart difference is checkout agnostic |
| Themes | Block themes and classic themes | Current default block theme (Twenty Twenty-Five), Storefront 4.6.2 as the classic store theme | No template hooks used. Storefront is downloaded once into the ZIP cache (`tools/lib/themes.mjs`) and mounted when the runner gets `--wc`; the minimal test theme declares no WooCommerce support, so WooCommerce would render the shop through a page there and the main query would hold a single page |
| Multisite | Subdomain and subdirectory networks | Activation per site and network wide, uninstall per site, on a subdirectory network in Playground (`scripts/playground-uninstall.mjs`) | Options, table, secret and queue per site; table created on first use for new sites |
| Action Scheduler | Version bundled with the minimum WooCommerce | Bundled | Only used with WooCommerce |
| WooCommerce Subscriptions | Optional | With function stubs unless the extension is provided | Detection by `function_exists` |
| Page caches and optimizers | n/a | A simulated full page cache and simulated optimizer rewrites in the browser suites (test must-use plugin `cawp-test-optimizer.php`); no third-party plugin. Coverage in `docs/compatibility.md` | Tag excluded from combining; no visitor data on cached pages |
| Site protocol | `https` | `https` | Required by the engine for keyed browser posts |

## 7. File and class layout

```
infinitnet-cookieless-analytics/                      repository root
  infinitnet-cookieless-analytics/                    the installable plugin
    infinitnet-cookieless-analytics.php               header, constants, requirement guard, feature declarations, boot
    uninstall.php
    readme.txt
    languages/
    src/
      Plugin.php                              wiring, module registry
      Autoloader.php                          PSR-4, no Composer at runtime
      Support/      Options.php  OptionStore.php  WpOptionStore.php  Crypto.php  Clock.php  SystemClock.php
                    Logger.php  Lock.php  LockStore.php  WpdbLockStore.php  Http.php  HttpResponse.php  Transport.php
                    WpTransport.php  Origin.php
                    Module.php (interface of every module)  PageQueue.php  EventBuffer.php (the footer queue)
                    QueueFigures.php  QueueStats.php (queue figures for the status panel)  QueueControl.php (its write side)
                    OrderPolicy.php  OrderRules.php (the order filter on plain values)
      Engine/       Contract.php  Names.php  Limits.php  AgentClient.php  AgentResult.php
      Frontend/     Boot.php  ScriptTag.php  FooterQueue.php  OptOutRenderer.php  OptOutShortcode.php  OptOutBlock.php
      Admin/        Boot.php  SettingsPage.php  SettingsSchema.php  ConnectionCheck.php  StatusPanel.php  Notices.php  PrivacyText.php
      Woo/
        Module.php  OrderFilter.php
        Page/       Boot.php  PageEvents.php  PageContext.php  ProductData.php  CartSnapshot.php  CartDiff.php  CartEvents.php
                    SessionQueue.php  SessionStore.php  TransientStore.php (the visitor record)  Attribution.php  SyncEndpoint.php
                    SyncRequest.php  FrontCode.php  Shop.php  WcShop.php
        Orders/     Boot.php  OrderHooks.php  CheckoutSession.php  Reconciler.php  ReportedState.php  PayloadBuilder.php  OrderRef.php
                    OrderReader.php  OrderSnapshot.php  OrderStore.php  WcOrderStore.php  Currencies.php  Subscriptions.php
                    RestMeta.php
        Queue/      Schema.php  Outbox.php  OutboxStore.php  Row.php  Runner.php  Backoff.php  Cleanup.php  Control.php  QueueState.php
                    Scheduler.php  ActionScheduler.php
      Proxy/        Boot.php  Router.php  ScriptRoute.php  EventRoute.php  ClientAddress.php  TokenBucket.php  Breaker.php
                    ProxyConfig.php  ProxyRequest.php  ProxyResponse.php  StateStore.php  WpStateStore.php  Recheck.php
    assets/
      front/shop.js                           read by PHP and printed inline, never requested
      admin/settings.js  admin/settings.css       read by PHP and printed inline on the settings page only
      blocks/opt-out/block.json  editor.js        editor.js read by PHP and printed inline on a handle
    tests/
      unit/                                   PHPUnit, no WordPress; unit/Fakes/ holds the shared test doubles
      playground/                             blueprints and PHP assertion scripts
  tools/mock-engine/                          Node server: real page script, event path, keyed endpoint
  tests-e2e/                                  browser flows against Playground
  scripts/                                    zip build and verify, PHP checks, Playground runner and smoke check, scrub check
  docs/PLAN.md
  .github/workflows/release.yml               build and verify the zip on main, publish it on a pushed tag v<version>, nothing else
  composer.json  package.json  phpcs.xml.dist
```

Modules: `Plugin::MODULES` lists one module class per lane (`Frontend\Boot`, `Admin\Boot`, `Woo\Module`, `Proxy\Boot`). Each implements `Support\Module` and registers its own hooks on `plugins_loaded`; a listed class that does not exist yet is skipped, so no lane edits `Plugin.php`. Shared services come from `Plugin`: `options()`, `clock()`, `http()`, `lock()`, `logger()`, `names()`, `page_queue()` (the footer queue every lane pushes to), `order_policy()` (the order filter), and `queue_figures()` and `queue_control()`, which the order lane fills through `provide_queue_figures()` and `provide_queue_control()` and the status panel reads.

Rules: classes in `Engine/`, `Woo/Page/CartDiff.php`, `Woo/Orders/Reconciler.php`, `PayloadBuilder.php`, `OrderRef.php`, `Queue/Backoff.php` and `Proxy/TokenBucket.php` hold pure logic behind small interfaces, so PHPUnit covers them without WordPress. Prefix for options, hooks, table and meta: `cawp`. The zip holds the plugin directory without `tests/`.

## 8. Test plan

No Docker, in tests or in CI. Runtimes: WordPress Playground through `@wp-playground/cli` (or `wp-env start --runtime=playground`), and a native PHP 8.6 binary for static checks and PHPUnit (PHPUnit 13.4 runs on it). `NODE_OPTIONS=--max-old-space-size=512`, npm with one socket, one Playground instance at a time, one Playground worker for servers. `scripts/playground.mjs` gives each run its own temporary directory and deletes it on exit, and installs WooCommerce from a local ZIP cache filled by `curl` with retries (`scripts/lib/zip-cache.mjs`, shared with any suite that needs another ZIP such as a theme), because a download inside Playground has no retry and one broken transfer fails the run. Test servers start with `--no-login`: Playground's auto-login would make every visitor an administrator, an excluded role, so a suite logs in through `wp-login.php` when it needs a user. Constants such as `WP_ENVIRONMENT_TYPE` come from `--define`. Every run reads the WordPress, PHP and WooCommerce versions back from the runtime and reports them. A flaky test gets a longer timeout or a real wait condition, never a blind rerun. Synthetic data only (`example.com`).

**Layer 0, static.** `php -l` on 8.6 for every file; PHPCS with WordPress Coding Standards and PHPCompatibility (`testVersion` 8.1 and up); the Plugin Check ruleset run through its PHPCS; the scrub check before any push.

**Layer 1, PHPUnit without WordPress.** Payload builder (limits: 10 properties, 128 characters, key pattern, value basis), order reference, reconciler decisions as a table of status sequences, cart difference (add, remove, quantity up and down, undo, emptied cart, fill and empty in one request, coupons), answer handling for every status and rejection reason, backoff, token bucket, header allowlist, name derivation from a namespace, settings sanitizing, encryption round trip for the API key and the proxy secret, discovery parsing with and without the `proxy` capability, proxy check answers. Produced payloads are checked against the item schema of the engine's published OpenAPI document. The proxy's unit tests are mutation checked by `tests/unit/Proxy/mutate-proxy.mjs` (`npm run test:proxy:mutations`: deliberate breaks of the address model, the header allowlist, the open relay and SSRF guards, the rate limits and the breaker, each of which must turn a test red), and `tests/unit/Proxy/engine-conformance.mjs` (`npm run test:proxy:engine`, needs `CAWP_ENGINE_DIR` and `PHP_BIN`) compares the plugin's address and country handling with the engine's own validator, bundled read only into a temporary directory.

**Layer 2, Playground integration.** PHP assertion scripts that exit non-zero on failure, run by blueprints with pinned versions. The mock engine runs as a local Node process on `127.0.0.1` and is reached over real HTTP through `wp_remote_get()` and `wp_remote_post()`, so retries are tested through the HTTP layer. A server run waits for an HTTP 200 from the site before its first check, because the first request after the ready message can fail.

- Activation, deactivation, uninstall on a single site and on a network (options, table, actions, meta gone), with the setting on and off: `scripts/playground-uninstall.mjs` (`npm run test:uninstall`), a blueprint per run whose steps are separate requests, so the uninstall request does not have the plugin loaded; `tests/unit/Uninstall/` covers the same rules without WordPress.
- Translations: `scripts/playground-i18n.mjs` (`npm run test:i18n`) loads a de_DE file from the plugin's `languages/` directory and from `wp-content/languages/plugins/`, with and without the plugin's call, on a site and network activated.
- Tag printed once in a block theme and in a classic theme; every exclusion; `?k=` present; nothing requested from the plugin directory.
- Shortcode and block output for the default and a custom namespace; admin note when the tag is not printed.
- Settings: capability, nonce, sanitizing, API key and proxy secret never in output, constant override, proxy choice hidden when discovery lacks `proxy`, "Test connection" against the mock engine's `proxy/check`.
- Proxy (milestone 11, `tests/playground/proxy.test.mjs`, `suites/proxy.php`, `npm run test:proxy`): every forwarded post carries `Origin`, `X-EC-Proxy-Key` and `X-EC-Client-IP`; a request without a determinable client address is not forwarded; the secret never appears in a log, a response or an error.
- Orders: classic checkout through the WooCommerce checkout class, Checkout block through a dispatched Store API request, each with and without a session id; status paths (pending to processing, on-hold to processing, processing to cancelled, to failed, trash and untrash); full refund, two partial refunds, refund by status change; value correction inside and outside the window; excluded source; excluded role; renewal with stubbed Subscriptions functions; zero value order; unlisted currency.
- Dedupe: the same hook fired twice, two flush runs at once, order received page requested twice.
- Queue: 429 with `Retry-After`, 503, timeout, 404 pause and resume (Send test, and on its own an hour later), `invalid_sid` resend, `unknown_order`, events without a reference not retried; session ids deleted after 24 hours while the queue is paused, waiting or not configured (unit tests with a clock).
- Legacy order storage through the real wp-admin requests (Move to Trash on the order edit screen, Restore and Delete Permanently from the orders list), not only `$order->delete()`; the exact payload of an objected order; `_cawp_reported` absent from the REST order answer in all three storages.
- The whole order suite three times: HPOS authoritative, HPOS with compatibility mode, legacy storage. A fresh Playground install of WooCommerce starts on legacy storage, so each run sets its mode explicitly and reads it back.
- Privacy text registered; no `Set-Cookie` header from any plugin response; no notice or warning with `error_reporting( E_ALL )`.

**Layer 3, browser flows on Playground.** A real Chrome started so that the engine script's automation checks pass (`src/client/boot.ts:67-69`): headless with `--disable-blink-features=AutomationControlled` and a desktop Chrome user agent without `HeadlessChrome`. Default headless Chrome reports `navigator.webdriver` and sends nothing. Waits are conditions (a signal or a recorded post), not fixed sleeps. The browser runs against a Playground server with WooCommerce and offline payment methods (cash on delivery, bank transfer, check). The mock engine serves the real page script built from the pinned engine package and records every post.

- Classic theme (Storefront) with shortcode cart and checkout: list view, product view, AJAX add from the list, form add on the product page, quantity change, remove, undo, coupon, checkout as guest, order placed. Assert each page event once with one session, then a keyed call whose `sid` the mock has seen.
- Block theme with Cart, Checkout and Mini-Cart blocks: the same flow.
- Thank-you page reloaded three times: no new call.
- Opt-out clicked through the block: no page post after it; the purchase follows the objection policy in both settings.
- Partial and full refund and a cancellation made in wp-admin: refund items and a void arrive, each once.
- A page cache active (`tests-e2e/store-cache.e2e.mjs`, a simulated naive cache that ignores cart cookies): product pages come from cache and still send their view; a cart holder never receives another shopper's events; cart and checkout are never stored.
- Page optimizers (`tests-e2e/optimizer.e2e.mjs`): defer, async, scripts moved to the footer, a version query, stripped data attributes, and scripts held until the first interaction with and without the exclusion attributes.
- WordPress proxy (`tests-e2e/proxy.e2e.mjs`): the real engine script loads from the site, the page view and an engagement update reach the mock engine through WordPress with the visitor address from a simulated reverse proxy, and the browser never contacts the engine origin.
- Regression tests for dedupe, void and refund are mutation checked: each must fail when the guarded line is removed.

**Layer 4, release gate.** The test site is WordPress Playground with the mock engine; no live engine install is used. Before each release: layers 0 to 3 green, and one activation smoke run on the minimum versions (`npm run playground:min`: PHP 8.1, WordPress 7.0, WooCommerce 11.2.0) that activates the plugin beside WooCommerce and checks the feature declarations.

**CI.** GitHub Actions builds the zip, verifies its file list and publishes a release when the version in the header, the constant and the readme rise together. It runs no tests.

## 9. Milestones

Sizes: S is one focused work session for one lane, M is two to three, L is four or more including review. At most three lanes run at once and no two lanes touch the same file. Each milestone ends with its tests green and a commit.

| No. | Milestone | Size | Lane | Owns | Needs |
|---|---|---|---|---|---|
| 1 | Scaffold and spikes: repository layout, main file, autoloader, coding standard config, zip scripts, release workflow. Spikes: Playground with WooCommerce inside the memory limit and reaching a local HTTP server; the tag in both theme types with the real engine script; a browser that passes the script's checks; cart change signals on current blocks; PHPUnit version that runs on 8.6 | S | single | root files, `scripts/`, `.github/` | Decisions 1 and 2 |
| 2 | Core: options, crypto, clock, lock, HTTP wrapper, engine contract, names, limits, the WooCommerce module gate, and the interfaces the lanes share (queue figures for the status panel, the footer queue, the order filter) | M | single | `src/Support/`, `src/Engine/Contract.php`, `Names.php`, `Limits.php`, `src/Plugin.php`, `src/Woo/Module.php`, `tests/unit/Support/`, `tests/unit/Engine/`, `tests/unit/Fakes/` | 1 |
| 3 | Front end: script tag, exclusions, footer queue, opt-out renderer, shortcode, block | M | A | `src/Frontend/`, `assets/blocks/`, `tests/unit/Frontend/` | 2 |
| 4 | Admin: settings page and schema, connection check, status panel, notices, privacy text | M | B | `src/Admin/`, `assets/admin/`, `tests/unit/Admin/` | 2 |
| 5 | Test harness: mock engine with the real page script and the keyed endpoint rules, Playground runner, browser runner, first suites for 3 and 4 | M | C | `tools/`, `tests-e2e/`, `tests/playground/` | 2 |
| 6 | Store events through the page: page events, product data, cart snapshot and difference, session queue, sync endpoint, inline code | L | A | `src/Woo/Page/`, `assets/front/`, `tests/unit/Page/` | 3, 5 |
| 7 | Orders through the keyed endpoint: keyed client, outbox, runner, backoff, order hooks, reconciler, payloads, order reference, subscriptions, and the "Send test" call | L | B | `src/Engine/AgentClient.php`, `AgentResult.php`, `src/Woo/Orders/`, `src/Woo/Queue/`, `src/Woo/OrderFilter.php`, `tests/unit/Orders/`, `tests/unit/Queue/` | 4, 5 |
| 8 | Store suites: Playground and browser tests for 6 and 7, the three order storage modes, mutation checks | L | C | `tests/playground/`, `tests-e2e/`, `tools/` | runs beside 6 and 7 |
| 9 | Hardening: networks, uninstall with the "Remove all plugin data on uninstall" setting (default on) honored by `uninstall.php`, translations and `.pot`, coding standard pass, `E_ALL` pass on 8.6, page cache and optimizer run, readme and setup guide | M | single | `uninstall.php`, `languages/`, `readme.txt`, `docs/` | 6, 7, 8 |
| 10 | Release: version bump, zip verified, release gate (layer 4) including the minimum version smoke run, private release | S | single | version strings | 9 |
| 11 | WordPress proxy: router, script route, event route, client address, token bucket, breaker, suites | M | single | `src/Proxy/`, its tests | Engine 1.4.0 released |

The edge rule mode is part of milestone 3: it only changes the tag's origin. Each lane writes the unit tests for its own classes; lane C owns the Playground and browser suites and the mock engine. `Woo/Module.php` loads `Page/Boot.php` and `Orders/Boot.php`, so lanes A and B never edit a shared file.

## 10. Risks

| Risk | Effect | Handling |
|---|---|---|
| A session id from the checkout page is valid for about a day | Orders paid later lose their source | On-hold orders count when placed; the status panel shows the share of unattributed orders |
| The queue depends on Action Scheduler and WP-Cron | A stalled scheduler delays reports and loses attribution after a day | Status panel shows the oldest waiting entry; admin notice past a threshold; rows wait up to 7 days |
| A correction outside the engine's detailed window stores a second order | Double revenue | Corrections only within 6 days of the first report; engine gap D lifts the limit |
| Server events without an order reference cannot be retried safely | A rare lost `purchase_item` or checkout step event | At most once delivery; the purchase itself is always safe |
| Default engine limit of 60 keyed calls per minute | Bulk status changes drain slowly | 20 events per call, pacing, `Retry-After`; the guide names the engine setting |
| Page optimizers that delay or combine scripts | No page views | Exclusion attributes, key in the URL, a status check that fetches the home page and looks for the tag |
| A cache that serves cached pages to cart holders | Cart events delayed or shown to the wrong shopper | No-cache headers and `DONOTCACHEPAGE` on responses with queued events; covered in the browser suite; same assumption WooCommerce's own notices make |
| Content blockers match the plugin's directory name | Front end code blocked | Nothing is requested from the plugin directory; public names avoid the blocked words |
| The engine script ignores automated browsers | Browser tests see no events and pass for the wrong reason | The harness asserts that a page view arrived before any other check |
| Memory with Playground, WooCommerce and Chrome together | Runs killed on a busy host | Node heap at 512 MB is enough; resident memory of a server with one worker peaks near 780 MB and a blueprint run (three workers) near 1.1 to 1.35 GB, because WebAssembly memory sits outside the Node heap. One instance at a time, one worker for servers, suites split |
| Playground offers no PHP 8.6; WordPress 7.2 is a release candidate | Gaps in runtime coverage | Native 8.6 binary for lint, PHPCS and PHPUnit; WordPress code paths run on 8.5 in Playground; versions read back and reported; the suites ran on 7.1.5 and 7.2-RC3 |
| Every runtime suite uses SQLite | MySQL only statements could break unnoticed | The outbox and lock SQL tests run on MariaDB with `CAWP_TEST_MYSQL_SOCKET`; `CAWP_TEST_MYSQL_REQUIRED=1` turns their skip into a failure for release checks |
| WooCommerce Subscriptions cannot be installed for tests without the extension | Renewals tested with stubs only | Ask for the extension; otherwise stubs and a note in the readme |
| A deleted refund or a reopened cancelled order that had refunds cannot be mirrored | Engine net revenue differs for that order | Documented limit |
| The tag is skipped on order received pages | Those page views are missing; the purchase event marks the conversion | Engine gap C removes the need |
| A bot challenge on the engine's zone blocks calls from the WordPress host | Queue pauses with errors | Status panel shows the HTTP status; the guide asks to exempt the keyed path |
| Site not on `https` | Engine drops every page event | Check at setup with a clear message |
| Proxy mode cost and limits | Two PHP requests per page view; root installs only; address trust | Off by default, gated, limits stated in the guide |
| Clock difference between WordPress and the engine | `invalid_ts` | One resend without `ts` |

## 11. Decisions

1. **Name and slug.** Display name "Infinitnet Cookieless Analytics for WooCommerce", slug and text domain `infinitnet-cookieless-analytics`, license GPL-2.0-or-later. The wordpress.org trademark rules allow neither "WordPress" nor "WooCommerce" (except a trailing "for WooCommerce") in the name, so the name uses WP and WC. Option names, hook names and the `cawp` prefix follow the slug. The engine's own setup helper keeps its separate name.
2. **Minimums.** WordPress 7.0, PHP 8.1, WooCommerce 11.2, as in section 6. Before each release one activation smoke run on the minimum versions passes (layer 4).
3. **Sender split.** Cart and page events are prepared on the server from WooCommerce data and sent by the page; orders, refunds, voids and checkout steps go through the keyed endpoint (3.1).
4. **On-hold orders** count as purchases when placed and are voided when cancelled.
5. **Orders of visitors who objected** (opt-out or privacy signal) are reported by default with the amount only: `val`, `cur`, `oid` and `ts`, without session, properties, line items or checkout steps. The setting "Do not report orders of visitors who objected" skips them.
6. **Revenue value** is the order total including tax and shipping; tax and shipping also travel as properties.
7. **Coupon codes** are sent as property values by default, with a switch to send only a flag.
8. **Per line item events** (`purchase_item`, up to 19 per order) are on by default.
9. **Order received, order pay and view order pages** do not get the tag, so order ids stay out of paths.
10. **Orders created in the admin, by REST or by import** are left out by default; a setting and the filter `cawp_order_sources` include them.
11. **Proxy and engine 1.4.0.** The WordPress proxy depends on engine 1.4.0. It authenticates with the site's per-site proxy secret in `X-EC-Proxy-Key`, created in the engine admin and stored like the API key (constant or encrypted option, never logged). Every forwarded post carries `Origin` and `X-EC-Client-IP`, with no fallback for either. The proxy choice exists only when discovery reports `proxy: true`; a missing field means no proxy. "Test connection" uses `proxy/check`. The engine's event path stays at the origin root `collectPath`, so subdirectory installs and hosts that cannot route that path to PHP keep the direct or edge rule mode. The opt-out flag `window.__ec.off` lives in the browser, so server-side orders learn it through the plugin's sync call, and `Sec-GPC` counts as an objection when no flag was reported. Milestone 11 waits for engine 1.4.0 on npm.
12. **Test site.** WordPress Playground through Node with the mock engine is the test site; no live engine install is part of the tests. Node runs with `--max-old-space-size=512`; the milestone 1 spike showed that limit is enough (spike results), so no memory exception applies.
13. **Uninstall.** The setting "Remove all plugin data on uninstall" (checkbox, default on) controls whether uninstalling removes the options, the plugin's order meta and the outbox table. `uninstall.php` honors it (4.11, milestone 9).

## 12. Sources

- Engine, version 1.3.2: `src/client/boot.ts`, `src/client/serve.ts`, `src/routes/in.ts`, `src/routes/contract.ts`, `src/agent/routes.ts`, `src/agent/schemas.ts`, `src/core/agent-events.ts`, `src/core/ids.ts`, `src/core/recorder.ts`, `src/core/session.ts`, `src/query/retention.ts`, `src/keys/token.ts`, `src/keys/scopes.ts`, `src/names.ts`, `src/settings.ts`, `src/middleware-core.ts`, `docs/revenue.md`, `docs/client-sites.md`, `docs/privacy.md`, `docs/integration.md`, `docs/sessions.md`, `docs/wiki/Events.md`.
- WooCommerce 11.3.1, `https://plugins.svn.wordpress.org/woocommerce/tags/11.3.1/`: `includes/class-wc-order.php` (status hooks), `includes/wc-order-functions.php` (paid statuses, refund hooks), `includes/class-wc-ajax.php` (`wc_ajax_` actions), `src/StoreApi/Routes/V1/Checkout.php` (Store API checkout hooks), `src/Internal/DataStores/Orders/OrdersTableDataStore.php` and `includes/data-stores/` (new, update, trash, untrash, delete hooks in both storages), `assets/client/blocks/` and `assets/js/frontend/add-to-cart.js` (browser events), `readme.txt` (requirements).
- WooCommerce developer documentation: `https://developer.woocommerce.com/docs/features/orders/high-performance-order-storage/recipe-book`, `https://developer.woocommerce.com/docs/block-development/extensible-blocks/cart-and-checkout-blocks`, `https://developer.woocommerce.com/docs/block-development/reference/hooks/hook-alternatives`, `https://developer.woocommerce.com/docs/contribution/contributing/version-support-policy`.
- Other plugins, release tags under `https://plugins.svn.wordpress.org/`: `google-site-kit/tags/1.192.0`, `google-analytics-for-wordpress/tags/11.3.0`, `duracelltomi-google-tag-manager/tags/2.1.1`, `enhanced-e-commerce-for-woocommerce-store/tags/7.2.28`, `wp-analytify/tags/9.1.2`, `woocommerce-google-analytics-integration/tags/2.4.5`, `plausible-analytics/tags/2.6.4`, `fathom-analytics/tags/3.3.1`, `matomo/tags/5.13.1`, `burst-statistics/tags/3.7.5`, `independent-analytics/tags/2.16.4`.
- WordPress: `https://api.wordpress.org/core/version-check/1.7/` (7.1.5 latest stable), `https://make.wordpress.org/core/2023/07/14/registering-scripts-with-async-and-defer-attributes-in-wordpress-6-3`, `https://make.wordpress.org/core/2026/11/23/wordpress-and-php-8-6`.

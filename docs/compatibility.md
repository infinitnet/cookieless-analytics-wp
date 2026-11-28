# Compatibility and what the tests cover

This page lists what the plugin's test suites exercise and what they leave out. All runtime tests use WordPress Playground through Node (WebAssembly, SQLite) with the repository's mock engine; no live engine install and no third-party plugin other than WooCommerce is used.

## Runtimes

| Component | Minimum | Tested |
|---|---|---|
| WordPress | 7.0 | 7.1.5 in every Playground suite; 7.2-RC3 in the front end, admin, proxy and store suites (strict), the uninstall and translation runs and the activation smoke run; 7.0 in the minimum version smoke run |
| PHP | 8.1 | 8.6.0 natively for `php -l`, PHPCS and PHPUnit; 8.5 in Playground (Playground offers no 8.6); 8.1 in the minimum version smoke run |
| WooCommerce | 11.2 | 11.3.1 in the store suites; 11.2.0 in the minimum version smoke run |
| Order storage | | HPOS, HPOS with compatibility mode, and posts, each in the store order suite |
| Themes | | Twenty Twenty-Five (block theme, default on 7.1.5), Ipsum (block theme, default on 7.2-RC3), Storefront 4.6.2 (classic store theme), a minimal classic test theme |
| Networks | | A subdirectory network with three sites: per site activation, network activation, WooCommerce active on some sites only, uninstall with a different setting per site |

The PHP code uses no syntax newer than 8.1; PHPCompatibility checks this statically. PHPUnit runs on the native 8.6 binary with `error_reporting=-1` and fails on any notice, warning or deprecation. Code that needs WordPress runs on 8.5 in Playground, where every PHP suite checks that the plugin's files raised no notice or warning.

## Page caches

`tests-e2e/store-cache.e2e.mjs` runs two shoppers in separate browser contexts behind a simulated full page cache (the test must-use plugin `cawp-test-optimizer.php`). The cache serves a stored copy before any plugin runs, stores every GET that is not marked private (`DONOTCACHEPAGE`, or `Cache-Control` with `no-cache`, `no-store` or `private`), and ignores WooCommerce's cart cookies, which is stricter than common page caches.

Covered:

- A product page served from the cache still sends its page view and its `view_item`, each with the session of the shopper who sees it.
- A shopper's cart event that no page of theirs has seen yet waits next to their session and is printed in their next page that runs the plugin's code. That page is marked private, so the cache does not store it, and the other shopper gets the page rendered for them, without the event. Each `add_to_cart` reaches the engine exactly once, with the session of the page that delivered it, and never under the other shopper's session.
- Cart and checkout pages are never stored and send no-cache headers.

Not covered: real page cache plugins (WP Super Cache, W3 Total Cache, WP Rocket, LiteSpeed Cache and others), server caches (nginx FastCGI cache, Varnish) and CDN page caching. Each has its own rules for cookies and query strings. The plugin's part is the same for all of them: product and list pages hold no visitor data, and a response that carries a visitor's events sends no-cache headers and defines `DONOTCACHEPAGE`. A cache that ignores both can delay a cart holder's events until an uncached page, but cannot show them to another shopper, because they are stored next to the shopper's own session and the cached copy never holds them.

The sync call (`POST /?wc-ajax=cawp_sync`) answers with `Cache-Control: no-store`. It is a POST, which page caches do not store.

## Script optimizers

`tests-e2e/optimizer.e2e.mjs` rewrites the finished page the way optimizers do, through the same test must-use plugin, and checks in Chrome that the page view and an event of the plugin's footer block arrive once each, with the page's session:

- `defer` added to every external script and `data-wp-strategy` removed;
- `async` instead of `defer`;
- every script of the head moved to the end of the body, after the footer block;
- a version query (`ver=9.9`) appended to every script URL;
- every `data-*` attribute stripped from every script tag;
- every classic script held until the first interaction, except scripts with `data-no-optimize="1"`: the engine tag and the footer block run at once, another script waits;
- the same with the exclusion attributes ignored: nothing is sent before the first interaction, and the page view and the event arrive once after it.

The engine tag carries `data-no-optimize="1"`, `data-no-minify="1"` and `data-cfasync="false"`; the footer block carries the same attributes. The site key is in the script URL (`?k=`), so a tool that rebuilds the tag or drops its data attributes keeps the key.

Not covered: real optimizer plugins and services (Autoptimize, WP Rocket, LiteSpeed Cache, Perfmatters, Cloudflare Rocket Loader and others), combining scripts into one file, and minifying the engine script. Each optimizer reads exclusion attributes or lists of its own. A tool that combines or delays scripts while ignoring the attributes above needs the engine script path excluded in its own settings; a tool that delays it counts a visit only after the first interaction.

## WordPress proxy

`cookieless-analytics-for-woocommerce/tests/playground/proxy.test.mjs` and `tests/playground/suites/proxy.php` run against the mock engine over real HTTP, and `tests-e2e/proxy.e2e.mjs` loads the engine's real page script in Chrome through the proxy. Covered: the tag on the site's own origin with `?k=` and no engine preconnect; the script route byte for byte, `ETag`, 304, one fetch then the cached copy, no key or secret on the fetch; the forwarded headers and body, the never forwarded headers, the visitor's user agent; the body size limit at 8,192 bytes; foreign origin, cross-site, another site key, invalid bodies, loop headers, loopback, mapped loopback and list addresses not forwarded; the preflight; a simulated trusted reverse proxy (`X-Forwarded-For` read from the right, `cf-ipcountry`), the header ignored from an untrusted connection; both rate limits; engine 503 with and without `Retry-After`, 403, timeout; the breaker opening, answering 204 without calling the engine and closing after a probe; a proxy not in effect (no `proxy` capability, unconfirmed secret, subdirectory install, engine origin equal to the site); the daily recheck against the mock; no `Set-Cookie` and the secret in no answer. `tests/unit/Proxy/engine-conformance.mjs` compares the plugin's address handling with the engine's own validator (read only, bundled into a temporary directory) on a fixed and a random sample.

Not covered: a real engine install, real CDNs and reverse proxies (the suites simulate one through the test must-use plugin `cawp-test-proxy.php`), a persistent object cache (the state then lives in the cache group `cawp_proxy`), `fastcgi_finish_request()` and `litespeed_finish_request()` (Playground has neither, so engagement updates are forwarded after a flush), and web servers other than Playground's built-in router. The test with the engine's 403 uses a mock fault: the engine answers an unregistered origin with 204.

## Translations

`scripts/playground-i18n.mjs` loads a de_DE translation of the plugin's strings and of the block title. The plugin makes no `load_plugin_textdomain()` call.

| Translation file | Activated on the site | Network activated |
|---|---|---|
| `wp-content/languages/plugins/` (where translate.wordpress.org files land) | Translated | Translated |
| Plugin's `languages/` directory | Translated (WordPress registers the plugin's Domain Path itself) | Reported only: not translated on 7.1.5, translated on 7.2-RC3 |

The plugin ships no translation files; `languages/` holds only `cookieless-analytics-for-woocommerce.pot`, generated by `wp i18n make-pot` (`scripts/make-pot.mjs`).

## Coding standards

- PHPCS with WordPress Coding Standards and PHPCompatibilityWP (`phpcs.xml.dist`): no errors and no warnings.
- Plugin Check 2.2.0 (the wordpress.org plugin, every check of every category including experimental and runtime checks, mode "new") against the contents of the release ZIP in Playground: `tools/plugin-check.mjs` (`npm run test:plugin-check`). Result: no errors, and one warning that the runner allows: the trademarks check names "wp" in the slug `cookieless-analytics-for-woocommerce`. The wordpress.org rules forbid only a leading `wp-`; Plugin Check warns on any `wp` in a slug.

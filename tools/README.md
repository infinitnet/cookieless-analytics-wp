# Test harness

Layer 2 (Playground integration) and layer 3 (browser) of the test plan, against WordPress Playground on Node and the mock engine. No Docker.

## Run

```
export CAWP_ENGINE_DIR=<engine checkout>     # or CAWP_ENGINE_PKG=<installed engine package>
export CAWP_CHROME=<chrome or chromium>      # e2e group only; default: the playwright-core download
npm run test:mock          # mock engine rules, no WordPress (seconds)
npm run test:harness       # one Playground server, all suites (a few minutes)
npm run test:playground    # only cookieless-analytics-for-woocommerce/tests/playground/*.test.mjs
npm run test:e2e           # only tests-e2e/*.e2e.mjs
npm run test:harness:strict  # pending tests fail: use once lanes A and B are merged
npm run test:store         # store suites (milestone 8) with WooCommerce: Playground group and browser group
npm run test:store:playground   # only the HTTP and PHP level store suites
npm run test:store:e2e     # only the store browser suites
npm run test:store:strict  # store suites, pending tests fail
npm run test:mutations     # source level mutation checks (tools/mutations.json), one Playground boot each
npm run test:proxy         # WordPress proxy suites: tests/playground/proxy.test.mjs, suites/proxy.php, tests-e2e/proxy.e2e.mjs
npm run test:proxy:mutations  # proxy unit mutation checks on a scratch copy (PHPUnit, no Playground)
npm run test:proxy:engine  # proxy address handling against the engine's own validator (needs CAWP_ENGINE_DIR, PHP_BIN)
npm run test:uninstall     # uninstall on a single site (setting on and off) and on a network, one blueprint run each
npm run test:i18n          # translations from languages/ and wp-content/languages/plugins/, site and network activated
npm run i18n:pot           # regenerate languages/cookieless-analytics-for-woocommerce.pot (wp i18n make-pot in Playground)
npm run i18n:check         # fail when the committed .pot differs from the source
npm run test:serve         # mock and Playground with WooCommerce kept running for writing suites (Ctrl+C stops)
```

Options of `tools/run-tests.mjs`: `--wc [version]` installs WooCommerce from the local ZIP cache (default none) and mounts Storefront (the classic store theme, from the same cache), `--php`, `--wp`, `--only <file substring>`, `--grep <regex>` (test names, `node --test-name-pattern`), `--keep` keeps the logs in `.playground/test-results/` (kept automatically on a failure), `--serve` starts everything and runs no suite. `CAWP_STORAGE_MODES=hpos` limits the order suite to some of the three storage modes (default `posts,hpos-sync,hpos`).

## Store suites (milestone 8)

| Suite | Covers |
|---|---|
| `store-harness.test.mjs` | The harness alone (WooCommerce only): shop fixture, the three order storage modes set explicitly and read back with the rows found in the right tables, classic and Store API checkout, on-hold gateways, refunds, status changes, trash, admin, REST and renewal orders. |
| `store-page.test.mjs` | Page events in the footer (`view_item`, `view_item_list`, `view_cart`, `begin_checkout`) on the block theme and Storefront, cart difference through the sync endpoint (AJAX add, form add on the next render, Store API add, quantity path, removal, classic remove and undo, coupons with and without codes, variation, emptied cart after an order, excluded role), and the sync endpoint guards (no session, foreign `Origin`, `Sec-Fetch-Site`, bot and empty user agent, body size, session id pattern, 30 calls per minute, `no-store`, no cookie). |
| `store-orders.test.mjs` | Orders through the keyed endpoint, once per order storage mode: session attach on both checkouts, items and checkout steps, the session id never in order meta, on-hold, cancel, fail, partial and full refunds, trash, untrash, delete, value correction inside and outside the 6 day window (clock offset), excluded sources and roles, renewal through Subscriptions stubs, zero value, unlisted currency, dedupe (hooks twice, queue twice, thank-you page three times), 429, 503, lost answer, hang up, `invalid_sid`, `unknown_order`, redirect, malformed session ids, opt-out flag and `Sec-GPC` under both objection settings, 404 pause and Send test. |
| `store-mutations.test.mjs` | Hook level mutation checks; see `cookieless-analytics-for-woocommerce/tests/playground/MUTATIONS.md`. |
| `tests-e2e/store-classic.e2e.mjs` | Storefront with the shortcode cart and checkout in Chrome. |
| `tests-e2e/store-blocks.e2e.mjs` | Block theme with Product Collection, Mini-Cart, Cart and Checkout blocks in Chrome. |
| `tests-e2e/store-admin.e2e.mjs` | Refunds and cancellation in the wp-admin order screen, legacy and HPOS. |
| `tests-e2e/store-privacy.e2e.mjs` | Opt-out through the block and `Sec-GPC` in a real shop visit. |

Each check that needs unmerged code reports as pending with the lane, milestone and branch (`needs(t, part)` in `tools/lib/store-flows.mjs`, decided by the probe of the running plugin). Shared pieces: `tools/lib/shopper.mjs` (HTTP shopper with a cookie jar), `tools/lib/store-flows.mjs` (fixtures, queue runs, what reached the mock), `tools/lib/store-scenarios.mjs` (order scenarios used by the order suite and the mutation checks), `tests-e2e/lib/store-ui.mjs` (Chrome flows). Store fixtures live in `cookieless-analytics-for-woocommerce/tests/playground/lib/store.php` and are reached through the harness `fixture` endpoint.

## Hardening and proxy suites (milestones 9 and 11)

| Suite | Covers |
|---|---|
| `tests-e2e/optimizer.e2e.mjs` | Simulated optimizer rewrites of the finished page (defer, async, scripts moved to the footer, version query, stripped data attributes, scripts held until the first interaction with and without the exclusion attributes): one page view and the footer queue event once each, one script request. Runs in the default group. |
| `tests-e2e/store-cache.e2e.mjs` | A simulated naive full page cache in front of the shop, two shoppers: cached product pages still send their events, a page with a cart holder's waiting event is not stored, cart and checkout are never stored. Runs with the store suites. |
| `cookieless-analytics-for-woocommerce/tests/playground/proxy.test.mjs` | The WordPress proxy over real HTTP against the mock engine: script route, forwarded and never forwarded headers, body limits, origin and address guards, trusted reverse proxy, rate limits, engine answers, breaker, proxy not in effect. |
| `cookieless-analytics-for-woocommerce/tests/playground/suites/proxy.php` | Proxy PHP suite in an admin context: filter answer, encrypted secret, subdirectory install and self target notes, transients, daily recheck against the mock. |
| `tests-e2e/proxy.e2e.mjs` | The real engine script through the proxy in Chrome; the browser never contacts the engine origin. |
| `scripts/playground-uninstall.mjs` | Uninstall in separate blueprint requests: single site with the setting on and off, a network with a different setting per site. |
| `scripts/playground-i18n.mjs` | A de_DE translation loaded from `wp-content/languages/plugins/` (site and network activated) and from the plugin's `languages/` directory (site activated; network activated reported only). |
| `tools/plugin-check.mjs` | The wordpress.org Plugin Check (every category, experimental and runtime checks, mode "new") against the extracted release ZIP in Playground; writes JSON and text reports, fails on any error and on any warning except the allowed trademarks warning for `wp` in the slug. |
| `tools/wporg-assets/render.mjs` | Renders the wordpress.org icons (from `.wordpress-org/icon.svg`) and banners (from `tools/wporg-assets/banner.html`) with headless Chrome. |
| `tools/wporg-assets/check.py` | Checks the file names and exact pixel sizes of the `.wordpress-org/` assets and that each readme screenshot caption has its 1280 px wide `screenshot-<n>.png`. |
| `tools/wporg-readme-check.mjs` | The wordpress.org readme parser and validator (meta repository, pinned commit) in Playground, contributor profiles, and readme fields against the plugin header. |
| `tools/wporg-assets/screenshots.mjs` | Takes the readme screenshots of the settings page on a Playground server with synthetic example.com data. |

The test must-use plugins `cawp-test-optimizer.php` (inert unless a request carries `cawp_test_probe`, `cawp_test_optimizer` or `cawp_test_page_cache`) and `cawp-test-proxy.php` (simulated `REMOTE_ADDR`, proxy state, test limits; token checked) load in every suite.

## What a run does

1. Refuses to start under 1.5 GB free disk.
2. Starts the mock engine (`tools/mock-engine/`) on the first free port from 8787.
3. Starts one Playground server through `scripts/playground.mjs` (one worker, Node heap 512 MB, `TMPDIR` set to the run's own directory, `--no-login`, `--define WP_ENVIRONMENT_TYPE local`) with the harness must-use plugin, the classic test theme and the run directory mounted, and runs `cookieless-analytics-for-woocommerce/tests/playground/setup.php`.
4. Waits for "Ready!" and for an HTTP 200 from the site, then prints the PHP, WordPress and WooCommerce versions read back from the runtime and which plugin parts exist.
5. Runs the suites one at a time (`node --test --test-concurrency=1`, 15 minute test timeout).
6. Stops Playground by its pid, checks that its temporary directory is empty, deletes the run directory.

## Pending, not skipped

A suite whose code is not merged yet reports each check as `todo` with `PENDING: <lane and milestone>`; the reason comes from a probe of the running plugin (class, shortcode, block or setting present), so the same suites run for real as soon as the code is there. `--strict` turns every pending check into a failure.

## Layout

| Path | Content |
|---|---|
| `tools/mock-engine/` | mock engine, its CLI and its own tests |
| `tools/run-tests.mjs` | the runner |
| `tools/lib/` | host checks, Playground server control, site and mock helpers for suites |
| `cookieless-analytics-for-woocommerce/tests/playground/mu/` | test harness must-use plugin (token checked test endpoints, theme switch, outbound HTTP limited to the mock) |
| `cookieless-analytics-for-woocommerce/tests/playground/suites/` | PHP assertion suites, run inside WordPress |
| `cookieless-analytics-for-woocommerce/tests/playground/*.test.mjs` | HTTP level suites and the bridge that reports the PHP suites |
| `cookieless-analytics-for-woocommerce/tests/playground/themes/cawp-classic/` | minimal classic theme |
| `tests-e2e/` | browser suites and their helpers |
| `tools/mutate.mjs`, `tools/mutations.json` | source level mutation checks on a scratch copy |
| `tools/lib/themes.mjs` | Storefront from the ZIP cache, extracted once |

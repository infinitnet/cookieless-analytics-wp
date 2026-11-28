# Cookieless Analytics for WooCommerce

A WordPress plugin that connects a WordPress site, and its WooCommerce shop, to a [Cookieless Analytics](https://infinitnet.io/cookieless-analytics/) install that you run. It keeps no reports and no analytics data in WordPress: everything it counts is stored by the engine.

- Prints the engine's page script on block and classic themes: loaded from the engine, from the site's own host through an edge rule, or through WordPress as a proxy (engine 1.4.0 or newer).
- Offers the visitor opt-out control as the shortcode `[cookieless_analytics_optout]` and as a block.
- With WooCommerce: product and list views, cart changes, coupons and checkout start from the visitor's page; checkout steps, purchases with line items, refunds and cancellations from the server through the engine's keyed endpoint.
- Works with HPOS and posts order storage, the Cart and Checkout blocks and the shortcode cart and checkout.
- Sets no cookies and writes nothing to browser storage. Orders of visitors who opted out report amount, currency, time and order reference only.

## Set up Cookieless Analytics first

This plugin only sends data. The reports live in Cookieless Analytics, a free, open source (Apache-2.0) analytics engine that you run in your own Cloudflare account, so set it up before you install the plugin.

- Product page and overview: [infinitnet.io/cookieless-analytics](https://infinitnet.io/cookieless-analytics/)
- Source code, install guide and issues: [github.com/infinitnet/cookieless-analytics](https://github.com/infinitnet/cookieless-analytics)
- npm package: [@infinitnet/cookieless-analytics](https://www.npmjs.com/package/@infinitnet/cookieless-analytics)

Then register your WordPress site in the engine admin and create an API key as described in [docs/setup.md](docs/setup.md).

## Requirements

- WordPress 7.0 or newer (tested up to 7.2), PHP 8.1 or newer (tested up to 8.6)
- A Cookieless Analytics install, version 1.3.2 or newer (1.4.0 or newer for the WordPress proxy)
- WooCommerce 11.2 or newer for the store events (optional)

## Install

Download `cookieless-analytics-for-woocommerce.zip` from the latest [release](../../releases/latest), then upload it under Plugins, Add New Plugin, Upload Plugin. Setup steps are in [docs/setup.md](docs/setup.md).

## Documentation

- [Cookieless Analytics](https://infinitnet.io/cookieless-analytics/): the analytics engine this plugin connects to
- [Engine repository](https://github.com/infinitnet/cookieless-analytics) and [npm package](https://www.npmjs.com/package/@infinitnet/cookieless-analytics)
- [docs/setup.md](docs/setup.md): setup guide for this plugin
- [docs/compatibility.md](docs/compatibility.md): tested and untested combinations
- [docs/PLAN.md](docs/PLAN.md): design and decisions
- [readme.txt](cookieless-analytics-for-woocommerce/readme.txt): the WordPress.org listing text

## Repository layout

- `cookieless-analytics-for-woocommerce/`: the installable plugin
- `.wordpress-org/`: WordPress.org listing assets (icons, banners, screenshots), not part of the ZIP
- `tests-e2e/`, `tools/`, `scripts/`: test harness, mock engine and build scripts

## Development

```
composer install
npm ci
npm test            # PHPUnit
npm run lint        # PHPCS
npm run zip         # build dist/cookieless-analytics-for-woocommerce.zip
npm run zip:verify
```

Integration suites run on WordPress Playground through Node (`npm run test:harness:strict`, `npm run test:store:strict`).

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).

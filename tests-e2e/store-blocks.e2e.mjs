// Block theme with Product Collection, the single product block template, the Mini-Cart, Cart and Checkout
// blocks in Chrome (plan 4.5 signals, 8 layer 3). The Mini-Cart removal runs on the Interactivity API and fires no
// DOM event, so its event can only come through the plugin's resource observer. The flow needs only WooCommerce;
// plugin checks are pending until lanes A and B are merged.
import assert from "node:assert/strict";
import { after, before, describe, test } from "node:test";
import { requireRunner } from "../tools/lib/site.mjs";
import { configureStore, engineView, fixture, keyedCalls, missing, mock, needs, runQueue, runQueueLater, setStorage } from "../tools/lib/store-flows.mjs";
import { launch, NAV } from "./lib/browser.mjs";
import { assertEventsOnPageViews, byName, pageHits, watchSync } from "./lib/store-e2e.mjs";
import { blocksFlow } from "./lib/store-ui.mjs";

requireRunner();
const noWc = await missing("woocommerce");

describe("block theme store flow in Chrome", { skip: noWc ? `PENDING: ${noWc}` : false }, () => {
	let b;
	let page;
	let s;
	let run = null;
	let syncBodies = [];
	const consoleLines = [];
	before(async () => {
		await fixture("mutation", { ids: [] });
		await setStorage("hpos");
		if (!(await missing("front"))) await configureStore();
		s = await fixture("store_mode", { mode: "blocks" });
		await mock.reset(true);
		b = await launch();
		page = await (await b.context()).newPage();
		syncBodies = watchSync(page);
		// WooCommerce's dependency detection names the reader of a wc.* global from a stack of the default 10 frames,
		// which nested window.wc proxies can use up; it then blames "an inline or unknown script" even for its own
		// files (order-attribution.min.js does this on block cart pages). Each warning therefore gets its real reader:
		// the first frame after the proxy getters, from a full stack.
		await page.addInitScript(() => {
			const warn = console.warn;
			console.warn = function (...a) {
				if (/accessed wc\./.test(String(a[0]))) {
					const limit = Error.stackTraceLimit;
					Error.stackTraceLimit = 300;
					const lines = String(new Error().stack).split("\n");
					Error.stackTraceLimit = limit;
					let last = -1;
					lines.forEach((l, i) => {
						if (/\[as get\]/.test(l)) last = i;
					});
					warn.call(console, `cawp-reader ${last >= 0 ? (lines[last + 1] || "").trim() : "unknown"}`);
				}
				return warn.apply(console, a);
			};
		});
		page.on("console", (m) => consoleLines.push(`${m.type()}: ${m.text()}`));
	});
	after(async () => {
		await fixture("store_mode", { mode: "classic" });
		await b?.close();
	});

	test("harness: the shopper flow completes in Chrome (WooCommerce only)", async () => {
		run = await blocksFlow(page, s);
		assert.ok(run.orderId > 0, "order placed");
		const o = await fixture("order", { id: run.orderId });
		assert.equal(o.created_via, "store-api", "placed through the Checkout block");
		const p = s.products;
		assert.equal(o.items.find((i) => i.product_id === p.mug), undefined, "mug removed in the Mini-Cart");
		assert.equal(o.items.find((i) => i.product_id === p.poster)?.qty, 3, "poster 2, plus one in the Cart block");
		assert.equal(o.items.find((i) => i.variation_id === p.shirt_s)?.qty, 1, "shirt S");
		assert.deepEqual(o.coupons, [], "coupon removed again");
	});

	test("store page events arrive once each with the session of their page", async (t) => {
		if (await needs(t, "front", "page", "cart", "sync")) return;
		assert.ok(run, "flow ran");
		const { pv, ev } = await pageHits();
		assertEventsOnPageViews(pv, ev);
		const p = s.products;
		assert.equal(byName(ev, "view_item_list").length, 1, "list view on the shop");
		const productPaths = [s.urls.product_poster, s.urls.product_shirt].map((u) => new URL(u).pathname);
		const productViews = pv.filter((h) => productPaths.includes(h.u.split("?")[0])).length;
		assert.equal(byName(ev, "view_item").length, productViews, `one view_item per product page load (${productViews} loads)`);
		assert.ok(productViews >= 2, "both product pages counted");
		assert.equal(byName(ev, "view_cart").length, 1, "Cart block page");
		assert.equal(byName(ev, "begin_checkout").length, 1, "Checkout block page");
		const adds = byName(ev, "add_to_cart").map((e) => `${e.p.id}:${e.p.variant ?? ""}:${e.p.qty}`);
		assert.deepEqual(adds.sort(), [`${p.mug}::1`, `${p.poster}::2`, `${p.shirt}:${p.shirt_s}:1`, `${p.poster}::1`].sort(), "Product Collection add, product page add, variation, Cart block plus");
		assert.deepEqual(byName(ev, "remove_from_cart").map((e) => `${e.p.id}:${e.p.qty}`), [`${p.mug}:1`], "Mini-Cart removal (Interactivity API, no DOM event)");
		assert.equal(byName(ev, "apply_coupon").length, 1);
		assert.equal(byName(ev, "remove_coupon").length, 1);
		assert.equal(byName(ev, "purchase").length, 0, "the browser never sends a purchase");
		assert.ok(syncBodies.length > 0, "the page called the sync endpoint");
	});

	test("the inline store code never reads a wc.* global (no WooCommerce dependency warning of its own)", async (t) => {
		if (await needs(t, "front", "page")) return;
		assert.ok(run, "flow ran");
		const readers = consoleLines.filter((l) => l.includes("cawp-reader ")).map((l) => l.slice(l.indexOf("cawp-reader ") + 12));
		for (const r of readers) t.diagnostic(`wc.* read by ${r}`);
		// An inline script's frame names the page address, a file's frame its .js URL.
		assert.deepEqual(readers.filter((r) => !/\.js(\?[^:)]*)?:\d+:\d+\)?$/.test(r)), [], "every wc.* read comes from a script file, none from inline code");
		assert.equal(consoleLines.filter((l) => /accessed wc\./.test(l) && !l.includes("cawp-reader")).length, readers.length, "each warning has its reader");
	});

	test("the purchase reaches the keyed endpoint with a session id the engine saw on a page", async (t) => {
		if (await needs(t, "front", "orders", "sync")) return;
		assert.ok(run, "flow ran");
		await runQueue();
		const v = await engineView(run.orderId);
		assert.equal(v.orders.length, 1);
		const sid = v.purchases.at(-1).sid;
		const { pv } = await pageHits();
		assert.ok(sid && pv.some((h) => h.sid === sid), `purchase session ${sid} is a stored page view session`);
		assert.ok(v.related.some((e) => e.name === "add_shipping_info") && v.related.some((e) => e.name === "add_payment_info"), "checkout steps");
	});

	test("thank-you page reloaded three times: no new keyed call", async (t) => {
		if (await needs(t, "orders")) return;
		assert.ok(run, "flow ran");
		await runQueue();
		const calls = (await keyedCalls()).length;
		await page.goto(run.received, NAV);
		for (let i = 0; i < 3; i++) await page.reload(NAV);
		await runQueue({ force: true });
		await runQueueLater();
		assert.equal((await keyedCalls()).length, calls, "no new keyed call");
	});
});

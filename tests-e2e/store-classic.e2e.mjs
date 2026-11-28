// Classic theme (Storefront) with shortcode cart and checkout in Chrome (plan 8 layer 3): list view, product view, AJAX add
// from the list, form add on the product page, variable product, quantity change, remove, undo, coupon applied and
// removed, guest checkout, thank-you page reloaded. The flow itself needs only WooCommerce and always runs; the
// plugin checks report as pending until lanes A and B are merged (probe of the running plugin).
import assert from "node:assert/strict";
import { after, before, describe, test } from "node:test";
import { requireRunner } from "../tools/lib/site.mjs";
import { configureStore, engineView, fixture, keyedCalls, missing, mock, needs, runQueue, runQueueLater, setStorage, store } from "../tools/lib/store-flows.mjs";
import { launch, NAV } from "./lib/browser.mjs";
import { assertEventsOnPageViews, byName, pageHits, themeCookie, watchSync } from "./lib/store-e2e.mjs";
import { classicFlow } from "./lib/store-ui.mjs";

requireRunner();
const noWc = await missing("woocommerce");

describe("classic theme store flow in Chrome", { skip: noWc ? `PENDING: ${noWc}` : false }, () => {
	let b;
	let ctx;
	let page;
	let s;
	let run = null;
	let syncBodies = [];
	before(async () => {
		await fixture("mutation", { ids: [] });
		await setStorage("hpos-sync");
		if (!(await missing("front"))) await configureStore();
		s = await fixture("store_mode", { mode: "classic" });
		await mock.reset(true);
		b = await launch();
		ctx = await b.context();
		await themeCookie(ctx, "storefront");
		page = await ctx.newPage();
		syncBodies = watchSync(page);
	});
	after(async () => {
		await b?.close();
	});

	test("harness: the shopper flow completes in Chrome (WooCommerce only)", async () => {
		run = await classicFlow(page, s);
		assert.ok(run.orderId > 0, "order placed");
		const o = await fixture("order", { id: run.orderId });
		assert.equal(o.created_via, "checkout");
		assert.equal(o.items.length, 3, "mug, shirt M, poster restored by undo");
		assert.equal(o.items.find((i) => i.product_id === s.products.mug)?.qty, 3, "quantity change kept");
		assert.deepEqual(o.coupons, [], "coupon removed again");
	});

	test("every page is counted by the engine script through the plugin's tag", async (t) => {
		if (await needs(t, "front")) return;
		assert.ok(run, "flow ran");
		const { pv } = await pageHits();
		const paths = new Set(pv.map((h) => h.u.split("?")[0]));
		for (const u of [s.urls.shop, s.urls.product_poster, s.urls.product_shirt, s.urls.classic_cart, s.urls.classic_checkout]) assert.ok(paths.has(new URL(u).pathname), `page view for ${new URL(u).pathname}`);
		assert.ok(![...paths].some((p) => p.includes("order-received")), "no page view on the order received page");
	});

	test("store page events arrive once each with the session of their page", async (t) => {
		if (await needs(t, "front", "page", "cart", "sync")) return;
		assert.ok(run, "flow ran");
		const { pv, ev } = await pageHits();
		assertEventsOnPageViews(pv, ev);
		assert.equal(byName(ev, "view_item_list").length, 1, "list view on the shop");
		// One view_item per product page load: the first view and the render after each form add (a new navigation,
		// not a reload, so the page does not skip it).
		const productPaths = [s.urls.product_poster, s.urls.product_shirt].map((u) => new URL(u).pathname);
		const productViews = pv.filter((h) => productPaths.includes(h.u.split("?")[0])).length;
		assert.equal(byName(ev, "view_item").length, productViews, `one view_item per product page load (${productViews} loads)`);
		assert.ok(productViews >= 2, "both product pages counted");
		assert.equal(byName(ev, "view_cart").length, 1);
		assert.equal(byName(ev, "begin_checkout").length, 1);
		const adds = byName(ev, "add_to_cart").map((e) => `${e.p.id}:${e.p.variant ?? ""}:${e.p.qty}`);
		const p = s.products;
		assert.deepEqual(adds.sort(), [`${p.mug}::1`, `${p.poster}::2`, `${p.shirt}:${p.shirt_m}:1`, `${p.mug}::2`, `${p.poster}::2`].sort(), "AJAX add, form add, variation, quantity 1 to 3, undo");
		assert.deepEqual(byName(ev, "remove_from_cart").map((e) => `${e.p.id}:${e.p.qty}`), [`${p.poster}:2`]);
		assert.equal(byName(ev, "apply_coupon").length, 1);
		assert.equal(byName(ev, "apply_coupon")[0].p.coupon, "save5");
		assert.equal(byName(ev, "remove_coupon").length, 1);
		assert.equal(byName(ev, "purchase").length, 0, "the browser never sends a purchase");
		assert.ok(syncBodies.length > 0, "the page called the sync endpoint");
		const calls = syncBodies.filter((body) => !body.startsWith('{"a":'));
		assert.ok(calls.every((body) => /^\{"s":"[a-z0-9]{20}"\}$/.test(body)), `sync calls carry only the session id: ${calls.slice(0, 3).join(" ")}`);
		assert.ok(syncBodies.some((body) => body.startsWith('{"a":')), "the page acknowledged the events it sent");
	});

	test("the purchase reaches the keyed endpoint with a session id the engine saw on a page", async (t) => {
		if (await needs(t, "front", "orders", "sync")) return;
		assert.ok(run, "flow ran");
		await runQueue();
		const v = await engineView(run.orderId);
		assert.equal(v.orders.length, 1);
		const { pv } = await pageHits();
		const sid = v.purchases.at(-1).sid;
		assert.ok(sid && pv.some((h) => h.sid === sid), `purchase session ${sid} is a stored page view session`);
		assert.equal(v.orders[0].sid, sid, "engine attached the session");
	});

	test("thank-you page reloaded three times: no new keyed call, no page post", async (t) => {
		if (await needs(t, "orders")) return;
		assert.ok(run, "flow ran");
		await runQueue();
		const calls = (await keyedCalls()).length;
		const hits = (await mock.state()).hits.length;
		await page.goto(run.received, NAV);
		for (let i = 0; i < 3; i++) await page.reload(NAV);
		await runQueue({ force: true });
		await runQueueLater();
		assert.equal((await keyedCalls()).length, calls, "no new keyed call");
		await page.waitForTimeout(3000);
		assert.equal((await mock.state()).hits.length, hits, "no page post from the order received page");
	});
});

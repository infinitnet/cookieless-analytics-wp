// Opt-out and privacy signals through a real shop visit in Chrome (plan 4.5 "Opt-out and privacy signals", 4.6
// objection policy, 8 layer 3):
// - opt-out clicked through the block: no page post after it, the sync call carries {"o":1} and no session id, and
//   the purchase follows the objection policy in both settings;
// - Sec-GPC with the engine's privacy signal setting: the page sends nothing, window.__ec.off is true, and the
//   order is reported without a session (or skipped with "Do not report orders of visitors who objected").
import assert from "node:assert/strict";
import { after, before, describe, test } from "node:test";
import { requireRunner } from "../tools/lib/site.mjs";
import { configureStore, engineView, fixture, missing, mock, needs, runQueue, runQueueLater, setStorage } from "../tools/lib/store-flows.mjs";
import { launch, NAV, scriptView } from "./lib/browser.mjs";
import { gpcContext, themeCookie, watchSync } from "./lib/store-e2e.mjs";
import { classicCheckout, clickFor, step } from "./lib/store-ui.mjs";

requireRunner();
const noWc = await missing("woocommerce");

/** Shop visit with an AJAX add and the classic checkout; returns the order. */
async function shopAndBuy(page, s) {
	await step(page, "privacy shop add", async () => {
		await page.goto(s.urls.shop, NAV);
		await clickFor(page, `a.add_to_cart_button[data-product_id="${s.products.mug}"]`, /wc-ajax=add_to_cart/);
		await page.goto(s.urls.classic_cart, NAV);
	});
	return classicCheckout(page, s);
}

describe("opt-out and privacy signals in Chrome", { skip: noWc ? `PENDING: ${noWc}` : false }, () => {
	let b;
	let s;
	let pages;
	before(async () => {
		await fixture("mutation", { ids: [] });
		await setStorage("hpos");
		if (!(await missing("front"))) await configureStore();
		s = await fixture("store_mode", { mode: "classic" });
		pages = await fixture("pages");
		b = await launch();
	});
	after(async () => {
		await fixture("settings", { settings: { skip_objected: false } }).catch(() => {});
		await b?.close();
	});

	for (const skip of [false, true]) {
		test(`opt-out through the block, then a purchase (${skip ? "objected orders skipped" : "default policy"})`, async (t) => {
			if (await needs(t, "front", "orders", "sync")) return;
			assert.ok(pages["optout-block"], "opt-out block page");
			await fixture("settings", { settings: { skip_objected: skip } });
			await mock.reset(true);
			const ctx = await b.context();
			await themeCookie(ctx, "storefront");
			const page = await ctx.newPage();
			const sync = watchSync(page);
			try {
				await page.goto(pages["optout-block"], NAV);
				await mock.waitFor((st) => st.hits.some((h) => h.t === "pv"));
				await page.locator("[data-ec-optout]").first().click();
				await page.waitForFunction(() => document.querySelector("[data-ec-optout]")?.getAttribute("aria-pressed") === "true", null, { timeout: 30_000 });
				const hitsAfterClick = (await mock.state()).hits.length;
				await page.goto(s.urls.shop, NAV);
				await page.waitForFunction(() => !!window.__ec, null, { timeout: 60_000 });
				assert.equal((await scriptView(page)).off, true, "window API reports off on the next page");
				const placed = await shopAndBuy(page, s);
				await page.waitForTimeout(5000);
				assert.equal((await mock.state()).hits.length, hitsAfterClick, "no page post after the opt-out");
				assert.ok(sync.length > 0, "sync called");
				assert.ok(sync.filter((body) => !body.startsWith('{"a":')).every((body) => body === '{"o":1}'), `only the objection travels: ${sync.join(" ")}`);
				await runQueue();
				await runQueueLater();
				const v = await engineView(placed.orderId);
				if (skip) assert.equal(v.purchases.length, 0, "not reported");
				else {
					assert.equal(v.purchases.length, 1, "reported once");
					assert.equal(v.purchases[0].sid, undefined, "without session id");
					assert.deepEqual(Object.keys(v.purchases[0]).filter((k) => !["call", "status", "fault"].includes(k)).sort(), ["cur", "name", "oid", "ts", "val"], "the amount only");
					assert.equal(v.related.length, 0, "no line items, no checkout steps");
				}
			} finally {
				await ctx.close();
			}
		});
	}

	test("harness: a Sec-GPC browser makes the engine script stay silent on a shop page (front end only)", async (t) => {
		if (await needs(t, "front")) return;
		await mock.reset(true);
		const ctx = await gpcContext(b);
		const page = await ctx.newPage();
		try {
			await page.goto(s.urls.shop, NAV);
			await page.waitForFunction(() => !!window.__ec, null, { timeout: 60_000 });
			const view = await scriptView(page);
			assert.equal(view.webdriver, false);
			assert.equal(view.off, true, "window.__ec.off under the privacy signal");
			await page.waitForTimeout(5000);
			assert.equal((await mock.state()).hits.length, 0, "no page post");
			// Control: the same browser without the signal is counted.
			const plain = await (await b.context()).newPage();
			await plain.goto(s.urls.shop, NAV);
			assert.ok(await mock.waitFor((st) => st.hits.some((h) => h.t === "pv")), "a browser without the signal is counted");
			await plain.context().close();
		} finally {
			await ctx.close();
		}
	});

	for (const skip of [false, true]) {
		test(`Sec-GPC with the engine's privacy signal setting (${skip ? "objected orders skipped" : "default policy"})`, async (t) => {
			if (await needs(t, "front", "orders", "sync")) return;
			await fixture("settings", { settings: { skip_objected: skip } });
			await mock.reset(true);
			const ctx = await gpcContext(b);
			await themeCookie(ctx, "storefront");
			const page = await ctx.newPage();
			const sync = watchSync(page);
			try {
				await page.goto(s.urls.shop, NAV);
				const view = await scriptView(page);
				assert.equal(view.webdriver, false);
				assert.equal(view.api, true, "window API exists under a privacy signal");
				assert.equal(view.off, true, "the page sends nothing under the privacy signal");
				const placed = await shopAndBuy(page, s);
				await page.waitForTimeout(3000);
				assert.equal((await mock.state()).hits.length, 0, "no page post at all");
				assert.ok(sync.every((body) => !/"s"/.test(body)), "no session id handed to the server");
				await runQueue();
				await runQueueLater();
				const v = await engineView(placed.orderId);
				if (skip) assert.equal(v.purchases.length, 0, "objection: skipped");
				else {
					assert.equal(v.purchases.length, 1);
					assert.equal(v.purchases[0].sid, undefined, "without session id");
					assert.deepEqual(Object.keys(v.purchases[0]).filter((k) => !["call", "status", "fault"].includes(k)).sort(), ["cur", "name", "oid", "ts", "val"], "the amount only");
					assert.equal(v.related.length, 0, "no line items, no checkout steps");
				}
			} finally {
				await ctx.close();
			}
		});
	}
});

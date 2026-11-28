// A full page cache in front of the shop, in a real browser (plan 6 "Page caches and optimizers", 8 layer 3 "A page
// cache plugin active", 10 "A cache that serves cached pages to cart holders"). The test must-use plugin
// cawp-test-optimizer.php acts as a naive page cache: it serves a stored copy before any plugin runs, stores every
// GET that is not marked private, and ignores WooCommerce's cart cookies, so a cart holder can be served a cached
// page. Two shoppers in separate browser contexts share it. Checked: a cached product page still sends its page
// view and its view_item with the session of the shopper who sees it; one shopper's cart events reach the engine
// once, with that shopper's session, and never appear in a page another shopper is served; cart and checkout are
// never stored. Storefront as the theme, shortcode cart and checkout.
import assert from "node:assert/strict";
import { after, before, describe, test } from "node:test";
import { requireRunner, TOKEN, WP } from "../tools/lib/site.mjs";
import { configureStore, fixture, missing, mock, needs } from "../tools/lib/store-flows.mjs";
import { launch, NAV, scriptView } from "./lib/browser.mjs";
import { byName, pageHits } from "./lib/store-e2e.mjs";
import { clickFor, settle } from "./lib/store-ui.mjs";

requireRunner();
const noWc = await missing("woocommerce");
const T = 120_000;

async function flushCache() {
	const r = await fetch(`${WP}/?cawp_test_page_cache=flush`, { headers: { "x-cawp-test": TOKEN }, signal: AbortSignal.timeout(300_000) });
	const out = await r.json();
	assert.equal(typeof out.flushed, "number", "page cache flushed");
}

const cacheOf = (res) => res?.headers()["x-cawp-test-cache"] ?? "";
const path = (u) => new URL(u).pathname;
const pageViews = (st, p, sid) => st.hits.filter((h) => h.t === "pv" && h.u.split("?")[0] === p && (!sid || h.sid === sid));

describe("full page cache with a WooCommerce shop", { skip: noWc ? `PENDING: ${noWc}` : false }, () => {
	let b;
	let s;
	const contexts = [];
	before(async () => {
		await fixture("mutation", { ids: [] });
		if (!(await missing("front"))) await configureStore();
		s = await fixture("store_mode", { mode: "classic" });
		await flushCache();
		b = await launch();
	});
	after(async () => {
		for (const c of contexts) await c.close().catch(() => {});
		await b?.close();
		await flushCache();
	});

	/** A shopper behind the page cache, on Storefront. */
	async function shopper() {
		const ctx = await b.context();
		contexts.push(ctx);
		await ctx.addCookies([
			{ name: "cawp_test_page_cache", value: "1", url: WP },
			{ name: "cawp_test_theme", value: "storefront", url: WP },
		]);
		return ctx.newPage();
	}

	/** Loads a page, waits for its page view at the mock, and returns the cache state and the page's session. */
	async function visit(page, url) {
		const res = await page.goto(url, NAV);
		await settle(page);
		const view = await scriptView(page);
		assert.ok(view.sid, `the engine script ran on ${path(url)}`);
		const st = await mock.waitFor((x) => pageViews(x, path(url), view.sid).length > 0 && x);
		assert.ok(st, `page view for ${path(url)} with the shopper's session`);
		return { cache: cacheOf(res), sid: view.sid, cacheControl: res.headers()["cache-control"] ?? "" };
	}

	let a;
	let bShopper;
	let aSid = "";
	let bSid = "";

	test("a product page served from the cache still sends its page view and view_item, with each shopper's session", async (t) => {
		if (await needs(t, "front", "page")) return;
		await flushCache();
		await mock.reset(true);
		a = await shopper();
		bShopper = await shopper();
		const first = await visit(a, s.urls.product_poster);
		assert.equal(first.cache, "MISS", "first view renders the page");
		const second = await visit(bShopper, s.urls.product_poster);
		assert.equal(second.cache, "HIT", "second view comes from the cache");
		aSid = first.sid;
		bSid = second.sid;
		assert.notEqual(aSid, bSid, "two sessions");
		const st = await mock.waitFor((x) => byName(x.hits.filter((h) => h.t === "ev"), "view_item").length >= 2 && x);
		assert.ok(st, "two view_item events");
		const views = byName(st.hits.filter((h) => h.t === "ev"), "view_item");
		assert.deepEqual(views.map((e) => e.sid).sort(), [aSid, bSid].sort(), "one view_item per shopper, each with its own session");
		for (const e of views) assert.equal(Number(e.p.id), s.products.poster, "the cached page names its product");
	});

	test("a page that carries a cart holder's events is not stored, and the other shopper never gets them", async (t) => {
		if (await needs(t, "front", "page", "cart", "sync")) return;
		assert.ok(a && aSid, "first test ran");
		await mock.reset(true);
		// A adds the poster from the shop list in the browser: this starts A's WooCommerce session, and the store
		// code's sync call delivers the event on that page.
		const shopRes = await a.goto(s.urls.shop, NAV);
		await settle(a);
		const shopSid = (await scriptView(a)).sid;
		await clickFor(a, `a.add_to_cart_button[data-product_id="${s.products.poster}"]`, /wc-ajax=add_to_cart/);
		await settle(a);
		// A second add in A's session that no page of A's sees (sent from outside the browser, with A's cookies):
		// its event waits next to A's session for the next page of A's that runs the plugin's code.
		const cookie = (await a.context().cookies(WP)).map((c) => `${c.name}=${c.value}`).join("; ");
		assert.match(cookie, /wp_woocommerce_session_/, "A has a WooCommerce session");
		const add = await fetch(`${WP}/?wc-ajax=add_to_cart`, {
			method: "POST",
			headers: { cookie, "content-type": "application/x-www-form-urlencoded", "user-agent": b.userAgent, "x-requested-with": "XMLHttpRequest" },
			body: new URLSearchParams({ product_id: String(s.products.mug), quantity: "1" }),
			signal: AbortSignal.timeout(300_000),
		});
		assert.equal(add.status, 200, "second add accepted");
		await add.arrayBuffer();
		// A opens the mug's page, which no one has requested yet: it carries A's waiting event, so it is not stored.
		const mugA = await visit(a, s.urls.product_mug);
		assert.equal(mugA.cache, "MISS");
		assert.match(mugA.cacheControl, /no-cache|no-store|private/, "the page with A's event is marked private");
		assert.ok((await a.content()).includes('"add_to_cart"'), "A's page carries A's event");
		// B opens the same page: rendered again for B, without A's event.
		const mugB = await visit(bShopper, s.urls.product_mug);
		assert.equal(mugB.cache, "MISS", "the copy with A's event was not stored");
		assert.ok(!(await bShopper.content()).includes('"add_to_cart"'), "no cart event in the page B is served");
		const bSids = new Set([bSid, mugB.sid]);
		const st = await mock.waitFor((x) => byName(x.hits.filter((h) => h.t === "ev"), "add_to_cart").length >= 2 && x, 60_000);
		assert.ok(st, "both of A's add_to_cart events reached the engine");
		await new Promise((r) => setTimeout(r, 2000));
		const { pv, ev } = await pageHits();
		const adds = byName(ev, "add_to_cart");
		assert.deepEqual(adds.map((e) => Number(e.p.id)).sort(), [s.products.mug, s.products.poster].sort(), "each add once");
		assert.equal(adds.find((e) => Number(e.p.id) === s.products.poster).sid, shopSid, "the list add with the shop page's session");
		assert.equal(adds.find((e) => Number(e.p.id) === s.products.mug).sid, mugA.sid, "the waiting add with the session of A's mug page");
		for (const e of adds) assert.ok(!bSids.has(e.sid), "nothing under one of B's sessions");
		assert.ok(pv.some((h) => h.sid === mugA.sid), "A's mug page is a stored page view");
		assert.ok(["HIT", "MISS"].includes(cacheOf(shopRes)), "the shop page went through the cache");
	});

	test("cart and checkout are never stored, and say so in their headers", async (t) => {
		if (await needs(t, "front", "page")) return;
		assert.ok(a, "first test ran");
		for (const url of [s.urls.classic_cart, s.urls.classic_checkout]) {
			for (let i = 0; i < 2; i++) {
				const res = await a.goto(url, NAV);
				await settle(a);
				assert.equal(path(a.url()), path(url), `${path(url)} answered without a redirect (A has a cart)`);
				assert.equal(cacheOf(res), "MISS", `${path(url)} request ${i + 1} rendered, not served from the cache`);
				assert.match(res.headers()["cache-control"] ?? "", /no-cache|no-store|private/, `${path(url)} sends no-cache headers`);
			}
		}
		const res = await bShopper.goto(s.urls.classic_cart, NAV);
		assert.equal(cacheOf(res), "MISS", "an empty cart is not stored either");
	});
});

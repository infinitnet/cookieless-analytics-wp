// Store events sent by the page (plan 4.5, 8 layer 2): page context events in the footer block, the server side
// cart difference delivered on the next page render or through the sync endpoint, and the sync endpoint's guards.
// Driven over plain HTTP with a cookie jar; tests-e2e/store-*.e2e.mjs repeat the flows in Chrome with the real
// engine script.
import assert from "node:assert/strict";
import { before, describe, test } from "node:test";
import { login, mock, requireRunner } from "../../../tools/lib/site.mjs";
import { footerEvents, Shopper, syncEvents } from "../../../tools/lib/shopper.mjs";
import { configureStore, fixture, missing, needs, placeOrder, store } from "../../../tools/lib/store-flows.mjs";

requireRunner();
const noWc = await missing("woocommerce");

const only = (events, name) => events.filter((e) => e.name === name);
const THEMES = [
	["block theme", ""],
	["classic theme, Storefront", "storefront"],
];

describe("store page events", { skip: noWc ? `PENDING: ${noWc}` : false }, () => {
	let s;
	before(async () => {
		s = await store(true);
		if (!(await missing("front"))) await configureStore();
		await fixture("store_mode", { mode: "classic" });
	});

	for (const [label, theme] of THEMES) {
		test(`view_item on a product page, static data, skipped on reload (${label})`, async (t) => {
			if (await needs(t, "front", "page")) return;
			const r = await new Shopper({ theme }).req(s.urls.product_mug);
			assert.equal(r.status, 200);
			const ev = only(footerEvents(r.text), "view_item");
			assert.equal(ev.length, 1, `one view_item: ${JSON.stringify(footerEvents(r.text))}`);
			const p = ev[0].props;
			assert.equal(Number(p.id), s.products.mug);
			assert.equal(p.sku, "EX-MUG");
			assert.equal(p.name, "Example Mug");
			assert.equal(Number(p.price), 12);
			assert.equal(p.cur, "USD");
			assert.ok(String(p.cat).includes("Kitchen") || String(p.cat).includes("kitchen"), `category: ${p.cat}`);
			assert.equal(ev[0].first, true, "first navigation only: skipped on reload, back and forward");
			assert.equal(r.setCookies.length, 0, "no cookie on a product page");
			assert.ok(!/no-store/.test(r.headers.get("cache-control") ?? ""), "product pages stay cacheable");
		});
		test(`view_item of a variable product names the parent (${label})`, async (t) => {
			if (await needs(t, "front", "page")) return;
			const r = await new Shopper({ theme }).req(s.urls.product_shirt);
			const ev = only(footerEvents(r.text), "view_item");
			assert.equal(ev.length, 1);
			assert.equal(Number(ev[0].props.id), s.products.shirt);
			assert.equal(ev[0].props.type, "variable");
		});
		test(`view_item_list on the shop, a category and a product search (${label})`, async (t) => {
			if (await needs(t, "front", "page")) return;
			const sh = new Shopper({ theme });
			const shop = only(footerEvents((await sh.req(s.urls.shop)).text), "view_item_list");
			assert.equal(shop.length, 1, "one list view on the shop page");
			assert.equal(shop[0].props.list, "shop");
			assert.ok(Number(shop[0].props.count) >= 4);
			assert.ok(String(shop[0].props.ids).split(/[ ,]/).map(Number).includes(s.products.mug), `ids: ${shop[0].props.ids}`);
			assert.ok(String(shop[0].props.ids).length <= 128);
			const cat = only(footerEvents((await sh.req(s.urls.category_kitchen)).text), "view_item_list");
			assert.equal(cat[0]?.props.list, "category");
			assert.equal(cat[0]?.props.list_id, "kitchen");
			const search = only(footerEvents((await sh.req(`/?s=Example&post_type=product`)).text), "view_item_list");
			assert.equal(search[0]?.props.list, "search");
		});
	}

	for (const mode of ["classic", "blocks"]) {
		test(`view_cart and begin_checkout from the request, not template hooks (${mode} cart and checkout)`, async (t) => {
			if (await needs(t, "front", "page")) return;
			const info = await fixture("store_mode", { mode });
			try {
				const sh = new Shopper();
				await sh.ajaxAdd(s.products.mug, 2);
				const cart = only(footerEvents((await sh.req(info.cart)).text), "view_cart");
				assert.equal(cart.length, 1, "one view_cart");
				assert.equal(Number(cart[0].props.lines), 1);
				assert.equal(Number(cart[0].props.units), 2);
				assert.equal(cart[0].props.cur, "USD");
				assert.equal(cart[0].props.coupon, false);
				const co = only(footerEvents((await sh.req(info.checkout)).text), "begin_checkout");
				assert.equal(co.length, 1, "one begin_checkout");
				for (const e of [...cart, ...co]) assert.equal(e.props.val, undefined, "no value on page events");
			} finally {
				await fixture("store_mode", { mode: "classic" });
			}
		});
	}

	test("order received page: no begin_checkout, no tag (order id in the address)", async (t) => {
		if (await needs(t, "front", "page")) return;
		const placed = await placeOrder({ via: "classic" });
		const r = await placed.shopper.req(placed.redirect);
		assert.equal(only(footerEvents(r.text), "begin_checkout").length, 0);
		assert.ok(!/\/_\/e\.js\?k=/.test(r.text), "no engine tag on the order received page");
	});

	test("AJAX add to cart: one add_to_cart through the sync endpoint, handed out once", async (t) => {
		if (await needs(t, "front", "cart", "sync")) return;
		const sh = new Shopper();
		await sh.ajaxAdd(s.products.mug, 1);
		const first = await sh.sync({ s: "abcdefghij0123456789" });
		assert.equal(first.status, 200);
		assert.match(first.headers.get("cache-control") ?? "", /no-store/);
		const adds = only(syncEvents(first.data), "add_to_cart");
		const again = await sh.sync({ s: "abcdefghij0123456789" });
		assert.deepEqual(syncEvents(again.data).map((e) => e.id), syncEvents(first.data).map((e) => e.id), "kept until the page acknowledges them (a page that navigates away loses nothing)");
		assert.equal(adds.length, 1, `one add_to_cart: ${JSON.stringify(first.data)}`);
		const p = adds[0].props;
		assert.equal(Number(p.id), s.products.mug);
		assert.equal(Number(p.qty), 1);
		assert.equal(Number(p.price), 12);
		assert.equal(p.cur, "USD");
		assert.equal(p.sku, "EX-MUG");
		assert.equal(p.val, undefined, "no value on cart events");
		assert.ok(adds[0].id, "each event has an id for the acknowledgement");
		const ack = await sh.sync({ a: syncEvents(first.data).map((e) => e.id) });
		assert.equal(syncEvents(ack.data).length, 0, "an acknowledgement call hands out nothing");
		const second = await sh.sync({ s: "abcdefghij0123456789" });
		assert.equal(syncEvents(second.data).length, 0, "acknowledged events are gone");
	});

	test("form add on the product page: delivered on the next page render, with no-cache headers", async (t) => {
		if (await needs(t, "front", "cart")) return;
		const sh = new Shopper();
		await sh.req(s.urls.product_mug);
		await sh.ajaxAdd(s.products.poster, 1); // starts the session; drained below
		await sh.req(s.urls.product_poster);
		const r = await sh.formAdd(s.urls.product_mug, s.products.mug, 2);
		const adds = only(footerEvents(r.text), "add_to_cart");
		assert.equal(adds.length, 1, `add_to_cart printed on the render after the add: ${JSON.stringify(footerEvents(r.text))}`);
		assert.equal(Number(adds[0].props.qty), 2);
		assert.match(r.headers.get("cache-control") ?? "", /no-cache|no-store|private/, "a page with queued events is not cacheable");
		const again = await sh.req(s.urls.product_mug);
		assert.equal(only(footerEvents(again.text), "add_to_cart").length, 0, "printed once");
	});

	test("Store API: add, add again (quantity path), lower the quantity, remove; variation names parent and variant", async (t) => {
		if (await needs(t, "front", "cart", "sync")) return;
		const sh = new Shopper();
		const sid = { s: "abcdefghij0123456789" };
		await sh.ajaxAdd(s.products.ebook, 1);
		await sh.drain(sid);
		await sh.storeAdd(s.products.mug, 1);
		await sh.storeAdd(s.products.mug, 2);
		let ev = (await sh.drain(sid));
		assert.deepEqual(only(ev, "add_to_cart").map((e) => Number(e.props.qty)), [1, 2], `adds: ${JSON.stringify(ev)}`);
		const cart = await sh.storeCart();
		const line = cart.items.find((i) => i.id === s.products.mug);
		await sh.storeUpdate(line.key, 1);
		ev = (await sh.drain(sid));
		assert.deepEqual(only(ev, "remove_from_cart").map((e) => Number(e.props.qty)), [2], "quantity 3 to 1: remove 2");
		await sh.storeRemove(line.key);
		ev = (await sh.drain(sid));
		assert.deepEqual(only(ev, "remove_from_cart").map((e) => Number(e.props.qty)), [1]);
		await sh.storeAdd(s.products.shirt_s, 1);
		ev = only((await sh.drain(sid)), "add_to_cart");
		assert.equal(ev.length, 1);
		assert.equal(Number(ev[0].props.id), s.products.shirt, "id is the parent");
		assert.equal(Number(ev[0].props.variant), s.products.shirt_s, "variant is the variation");
	});

	test("classic cart: remove link and undo give remove_from_cart then add_to_cart", async (t) => {
		if (await needs(t, "front", "cart")) return;
		await fixture("store_mode", { mode: "classic" });
		const sh = new Shopper({ theme: "storefront" });
		await sh.ajaxAdd(s.products.mug, 1);
		await sh.ajaxAdd(s.products.poster, 1);
		const cart = await sh.req(s.urls.classic_cart);
		footerEvents(cart.text);
		const link = Shopper.removeLinks(cart.text)[0];
		assert.ok(link, "remove link on the classic cart");
		const removed = await sh.req(link.href);
		assert.equal(only(footerEvents(removed.text), "remove_from_cart").length, 1, `remove printed: ${JSON.stringify(footerEvents(removed.text))}`);
		const undo = Shopper.undoLink(removed.text);
		assert.ok(undo, "undo link");
		const restored = await sh.req(undo);
		assert.equal(only(footerEvents(restored.text), "add_to_cart").length, 1, "undo is an add");
	});

	test("classic cart update as cart.js sends it (AJAX, HTML answer): the change comes through the sync call", async (t) => {
		if (await needs(t, "front", "cart", "sync")) return;
		await fixture("store_mode", { mode: "classic" });
		const sh = new Shopper({ theme: "storefront" });
		await sh.ajaxAdd(s.products.mug, 1);
		await sh.drain();
		const cart = await sh.req(s.urls.classic_cart);
		const nonce = Shopper.pageNonces(cart.text).cart;
		const key = Shopper.removeLinks(cart.text)[0]?.key;
		assert.ok(nonce && key, "cart nonce and item key on the classic cart");
		// cart.js keeps only the cart form of this answer, so events printed in its footer never run.
		const r = await sh.req(s.urls.classic_cart, {
			method: "POST",
			form: { [`cart[${key}][qty]`]: "3", "woocommerce-cart-nonce": nonce, update_cart: "Update cart", _wp_http_referer: new URL(s.urls.classic_cart).pathname },
			headers: { "x-requested-with": "XMLHttpRequest" },
		});
		assert.equal(r.status, 200);
		const ev = await sh.drain();
		assert.deepEqual(only(ev, "add_to_cart").map((e) => Number(e.props.qty)), [2], `quantity 1 to 3 through the sync call that updated_wc_div triggers: ${JSON.stringify(ev)}`);
	});

	test("coupon applied and removed: apply_coupon and remove_coupon, code only while the setting allows it", async (t) => {
		if (await needs(t, "front", "cart", "sync")) return;
		const sid = { s: "abcdefghij0123456789" };
		for (const codes of [true, false]) {
			await fixture("settings", { settings: { coupon_codes: codes } });
			const sh = new Shopper();
			await sh.ajaxAdd(s.products.poster, 1);
			await sh.drain(sid);
			const cart = await sh.req(s.urls.classic_cart);
			const n = Shopper.pageNonces(cart.text);
			assert.ok(n.applyCoupon, "apply coupon nonce");
			footerEvents(cart.text);
			await sh.applyCouponAjax("save5", n.applyCoupon);
			let ev = (await sh.drain(sid));
			const ap = only(ev, "apply_coupon");
			assert.equal(ap.length, 1, `apply_coupon: ${JSON.stringify(ev)}`);
			if (codes) assert.equal(ap[0].props.coupon, "save5");
			else assert.equal(ap[0].props.coupon, undefined, "no code with coupon codes as values off");
			assert.equal(ap[0].props.type, "fixed_cart");
			await sh.removeCouponAjax("save5", n.removeCoupon);
			ev = (await sh.drain(sid));
			assert.equal(only(ev, "remove_coupon").length, 1);
		}
		await fixture("settings", { settings: { coupon_codes: true } });
	});

	test("placing the order empties the cart without remove_from_cart events", async (t) => {
		if (await needs(t, "front", "cart", "sync")) return;
		// Both checkouts. The classic one has a cookie session and a cart snapshot (AJAX adds), so emptying the cart
		// would show up as a difference if the plugin did not know why the cart emptied; that is the one the
		// mutation check `cart-emptied-ignored` relies on.
		for (const via of ["classic", "store-api"]) {
			const placed = await placeOrder({ via, lines: [["mug", 1], ["poster", 1]] });
			assert.equal(only(await placed.shopper.drain(), "remove_from_cart").length, 0, `${via}: no removal through the sync call`);
			const page = await placed.shopper.req(placed.redirect);
			assert.equal(only(footerEvents(page.text), "remove_from_cart").length, 0, `${via}: no removal on the order received page`);
			const next = await placed.shopper.req(s.urls.shop);
			assert.equal(only(footerEvents(next.text), "remove_from_cart").length, 0, `${via}: none on the next page either`);
		}
	});

	test("an excluded role (editor) gets no cart events", async (t) => {
		if (await needs(t, "front", "cart", "sync")) return;
		const cookies = await login({ user: "cawp_editor", pass: "cawp-test-password" });
		const sh = new Shopper();
		for (const c of cookies.split("; ")) sh.jar.set(c.slice(0, c.indexOf("=")), c.slice(c.indexOf("=") + 1));
		await sh.ajaxAdd(s.products.mug, 1);
		assert.equal((await sh.drain()).length, 0);
		const page = await sh.req(s.urls.product_poster);
		assert.equal(footerEvents(page.text).length, 0, "no footer events for an excluded role");
	});
});

describe("sync endpoint guards", { skip: noWc ? `PENDING: ${noWc}` : false }, () => {
	let s;
	before(async () => {
		s = await store();
	});
	const withCart = async () => {
		const sh = new Shopper();
		await sh.ajaxAdd(s.products.mug, 1);
		return sh;
	};

	test("no WooCommerce session: empty answer, no session started, no cookie", async (t) => {
		if (await needs(t, "sync")) return;
		const sh = new Shopper();
		const r = await sh.sync({ s: "abcdefghij0123456789" });
		assert.equal(r.status, 200);
		assert.deepEqual(r.data, {}, "empty object");
		assert.equal(r.setCookies.length, 0, "no Set-Cookie");
		assert.equal(sh.hasSession(), false);
	});

	for (const [label, headers] of [
		["foreign Origin", { origin: "https://evil.example.com" }],
		["Sec-Fetch-Site cross-site", { "sec-fetch-site": "cross-site" }],
		["bot user agent", { "user-agent": "Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)" }],
		["empty user agent", { "user-agent": "" }],
	]) {
		test(`${label}: no events handed out`, async (t) => {
			if (await needs(t, "sync", "cart")) return;
			const sh = await withCart();
			const r = await sh.sync({ s: "abcdefghij0123456789" }, { headers });
			assert.equal(syncEvents(r.data).length, 0, `refused: ${r.text.slice(0, 200)}`);
			const ok = await sh.sync({ s: "abcdefghij0123456789" });
			assert.equal(only(syncEvents(ok.data), "add_to_cart").length, 1, "the events stay queued for the real page");
		});
	}

	for (const [label, nonce] of [
		["no nonce", null],
		["a wrong nonce", "0123456789"],
		["a nonce of another action", "other"],
	]) {
		test(`${label}: no events handed out and nothing written`, async (t) => {
			if (await needs(t, "sync", "cart")) return;
			const sh = await withCart();
			const n = nonce === "other" ? await sh.nonce("cawp_other_action") : nonce;
			const r = await sh.sync({ s: "abcdefghij0123456789" }, { nonce: n });
			assert.equal(r.status, 200);
			assert.deepEqual(r.data, {}, `refused: ${r.text.slice(0, 200)}`);
			const ok = await sh.sync({ s: "abcdefghij0123456789" });
			assert.equal(only(syncEvents(ok.data), "add_to_cart").length, 1, "the events stay queued for the real page");
		});
	}

	test("body over 1 KB and malformed session ids are refused", async (t) => {
		if (await needs(t, "sync", "cart")) return;
		const sh = await withCart();
		const big = await sh.sync(JSON.stringify({ s: "abcdefghij0123456789", x: "y".repeat(1100) }));
		assert.equal(syncEvents(big.data).length, 0, "body over 1 KB");
		for (const bad of ["ABCDEFGHIJ0123456789", "abcdefghij012345678", "abcdefghij0123456789\n", "abcdefghij-123456789"]) {
			const r = await sh.sync({ s: bad });
			assert.equal(r.status, 200);
			assert.ok(!r.text.includes(bad.trim()), "the value is not echoed");
		}
	});

	test("at most 30 calls per minute per session", async (t) => {
		if (await needs(t, "sync", "cart")) return;
		const sh = await withCart();
		await sh.drain();
		for (let i = 0; i < 28; i++) await sh.sync({ s: "abcdefghij0123456789" });
		await sh.ajaxAdd(s.products.poster, 1);
		const r = await sh.sync({ s: "abcdefghij0123456789" });
		assert.equal(syncEvents(r.data).length, 0, "31st call in the minute gets nothing");
	});

	test("an existing session: answer has Cache-Control no-store and sets no cookie", async (t) => {
		if (await needs(t, "sync")) return;
		const sh = await withCart();
		const r = await sh.sync({ o: 1 });
		assert.match(r.headers.get("cache-control") ?? "", /no-store/);
		assert.equal(r.setCookies.filter((c) => !c.startsWith("wp_woocommerce_session_") && !c.startsWith("woocommerce_")).length, 0, "the plugin sets no cookie");
		assert.equal(r.setCookies.filter((c) => /cawp|__ec/i.test(c)).length, 0);
	});

	test("the server never posts page events to the engine itself", async (t) => {
		if (await needs(t, "sync", "cart")) return;
		await mock.reset(true);
		const sh = await withCart();
		await sh.sync({ s: "abcdefghij0123456789" });
		const st = await mock.state();
		assert.equal(st.hits.length, 0, "cart events reach the engine only through the page script");
	});
});

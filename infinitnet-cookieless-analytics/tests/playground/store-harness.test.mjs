// The store harness itself, before any plugin check: the shop fixture, the three order storage modes set
// explicitly and read back, both checkout paths, the order actions the order suites use, and the queue runner.
// These checks need only WooCommerce, so they run on any build; a red result here is a harness problem.
import assert from "node:assert/strict";
import { before, describe, test } from "node:test";
import { fixture, requireRunner, WP } from "../../../tools/lib/site.mjs";
import { Shopper } from "../../../tools/lib/shopper.mjs";
import { missing, order, orderAction, placeOrder, setStorage, store } from "../../../tools/lib/store-flows.mjs";

requireRunner();
const noWc = await missing("woocommerce");

describe("store harness", { skip: noWc ? `PENDING: ${noWc}` : false }, () => {
	let s;
	before(async () => {
		s = await store(true);
	});

	test("shop fixture: products, variation, coupons, flat rate, classic and block pages", async () => {
		for (const k of ["mug", "poster", "ebook", "shirt", "shirt_s", "shirt_m"]) assert.ok(s.products[k] > 0, `product ${k}`);
		assert.ok(s.coupons.save5 > 0 && s.coupons.tenoff > 0, "coupons");
		assert.match(s.flat_rate, /^flat_rate:\d+$/);
		for (const k of ["classic_cart", "classic_checkout", "block_cart", "block_checkout", "mini_cart", "shop"]) assert.ok(s.urls[k]?.startsWith(WP), `page ${k}: ${s.urls[k]}`);
		const blocks = await fixture("store_mode", { mode: "blocks" });
		assert.equal(blocks.mode, "blocks", "checkout page has the Checkout block");
		assert.equal(blocks.cart_has_block, true, "cart page has the Cart block");
		const classic = await fixture("store_mode", { mode: "classic" });
		assert.equal(classic.mode, "classic");
		const shopPage = await new Shopper().req(s.urls.shop);
		assert.equal(shopPage.status, 200, "shop page answers 200 (no coming soon mode)");
		assert.ok(shopPage.text.includes("Example Mug"), "shop lists the products");
	});

	for (const mode of ["posts", "hpos-sync", "hpos"]) {
		test(`order storage ${mode}: set explicitly, read back, orders land in the right table`, async () => {
			const st = await setStorage(mode);
			assert.equal(st.tables_created, true, "HPOS tables exist");
			const { orderId } = await placeOrder({ via: "classic" });
			const o = await order(orderId);
			assert.equal(o.status, "processing");
			if (mode === "posts") {
				assert.equal(o.rows.posts_order, true, "order is a shop_order post");
				assert.equal(o.rows.hpos_row, false, "no HPOS row without compatibility mode");
			} else {
				assert.equal(o.rows.hpos_row, true, "order row in wc_orders");
				if (mode === "hpos-sync") assert.equal(o.rows.posts_order, true, "compatibility mode keeps a synced posts copy");
				else assert.equal(o.rows.posts_order, false, "HPOS only: no shop_order post (placeholder at most)");
			}
		});
	}

	test("classic checkout: guest, cash on delivery, tax and flat rate shipping, coupon, variation", async () => {
		await setStorage("posts");
		const { orderId, redirect } = await placeOrder({ via: "classic", lines: [["mug", 2], ["shirt_s", 1]], coupon: "save5" });
		assert.match(redirect, /order-received/);
		const o = await order(orderId);
		assert.equal(o.created_via, "checkout");
		assert.equal(o.customer_id, 0, "guest");
		assert.equal(o.shipping, 4);
		assert.ok(o.tax > 0, "tax charged");
		assert.deepEqual(o.coupons, ["save5"]);
		assert.ok(o.items.some((i) => i.variation_id === s.products.shirt_s && i.product_id === s.products.shirt), "variation line keeps parent and variation ids");
		// 2 x 12 + 25 - 5 = 44, shipping 4, tax 10 percent of 48.
		assert.equal(o.total, 52.8);
	});

	test("Store API checkout (Checkout block path): created via store-api", async () => {
		const { orderId } = await placeOrder({ via: "store-api", lines: [["poster", 1]] });
		const o = await order(orderId);
		assert.equal(o.created_via, "store-api");
		assert.equal(o.status, "processing");
		assert.equal(o.total, 26.4);
	});

	test("bank transfer and check orders are on-hold", async () => {
		const a = await placeOrder({ via: "classic", payment: "bacs" });
		assert.equal((await order(a.orderId)).status, "on-hold");
		const b = await placeOrder({ via: "store-api", payment: "cheque" });
		assert.equal((await order(b.orderId)).status, "on-hold");
	});

	test("order actions: partial refunds, refund by status, cancel, fail, trash, untrash, delete", async () => {
		const { orderId } = await placeOrder({ via: "classic", lines: [["poster", 2]] });
		const r1 = await orderAction(orderId, "refund", { amount: "5.00" });
		assert.ok(r1.refund_id > 0, JSON.stringify(r1));
		await orderAction(orderId, "refund", { amount: "3.00" });
		let o = await order(orderId);
		assert.deepEqual(o.refunds.map((r) => r.amount).sort(), [3, 5]);
		await orderAction(orderId, "status", { status: "refunded" });
		o = await order(orderId);
		assert.equal(o.status, "refunded");
		assert.equal(Math.round(o.refunds.reduce((a, r) => a + r.amount, 0) * 100) / 100, o.total, "the status change created the rest of the refund");

		const b = await placeOrder({ via: "classic" });
		assert.equal((await orderAction(b.orderId, "status", { status: "cancelled" })).state.status, "cancelled");
		const c = await placeOrder({ via: "classic" });
		assert.equal((await orderAction(c.orderId, "status", { status: "failed" })).state.status, "failed");
		const d = await placeOrder({ via: "classic" });
		assert.equal((await orderAction(d.orderId, "trash")).state.status, "trash");
		assert.equal((await orderAction(d.orderId, "untrash")).state.status, "processing");
		assert.equal((await orderAction(d.orderId, "delete")).state.exists, false);
	});

	test("orders created outside the checkout: admin, REST, renewal stub", async () => {
		const a = await fixture("create_order", { created_via: "admin" });
		assert.equal(a.state.created_via, "admin");
		const r = await fixture("create_order", { created_via: "rest-api", lines: [["ebook", 1]] });
		assert.equal(r.state.created_via, "rest-api");
		await fixture("subs_stubs", { on: true });
		try {
			const n = await fixture("create_order", { created_via: "subscription", renewal_of: 9001 });
			assert.equal(n.state.created_via, "subscription");
		} finally {
			await fixture("subs_stubs", { on: false });
		}
	});

	test("queue runner fixture answers without the order lane (no actions, no table)", async () => {
		const r = await fixture("run_queue", {});
		assert.deepEqual(r.errors, []);
		assert.ok(Array.isArray(r.actions));
	});

	test("thank-you page: the order received URL answers 200 for the buyer", async () => {
		const p = await placeOrder({ via: "classic" });
		const page = await p.shopper.req(p.redirect);
		assert.equal(page.status, 200);
		assert.match(page.text, /order-received|Order received|Thank you/i);
	});
});

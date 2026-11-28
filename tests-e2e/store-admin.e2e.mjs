// Refunds and a cancellation made in wp-admin (plan 8 layer 3), in the legacy and the HPOS order screen: two
// partial refunds through the Refund button (line quantities; WooCommerce computes the amount with tax), a full
// refund, and a cancellation. Each must reach the keyed endpoint once. The admin steps need only WooCommerce and
// always run; the keyed checks are pending until lane B is merged.
import assert from "node:assert/strict";
import { after, before, describe, test } from "node:test";
import { requireRunner, WP } from "../tools/lib/site.mjs";
import { configureStore, engineView, fixture, missing, mock, needs, placeOrder, runQueue, runQueueLater, setStorage } from "../tools/lib/store-flows.mjs";
import { adminLogin } from "./lib/admin-ui.mjs";
import { launch } from "./lib/browser.mjs";
import { adminRefund, adminStatus, orderEditUrl } from "./lib/store-ui.mjs";

requireRunner();
const noWc = await missing("woocommerce");

for (const mode of ["posts", "hpos"]) {
	describe(`wp-admin refunds and cancellation (${mode} order screen)`, { skip: noWc ? `PENDING: ${noWc}` : false }, () => {
		let b;
		let page;
		const done = { partial: null, full: null, cancel: null };
		before(async () => {
			await fixture("mutation", { ids: [] });
			await setStorage(mode);
			if (!(await missing("orders"))) await configureStore();
			await mock.reset(true);
			b = await launch();
			page = await (await b.context()).newPage();
			await adminLogin(page);
		});
		after(async () => {
			await b?.close();
		});

		test("harness: refunds and a status change through the order screen (WooCommerce only)", async () => {
			const lanesB = !(await missing("orders"));
			const a = await placeOrder({ via: "classic", lines: [["poster", 2], ["mug", 1]] });
			// A virtual product has no shipping line, so refunding its one line is the full order total.
			const f = await placeOrder({ via: "classic", lines: [["ebook", 1]] });
			const c = await placeOrder({ via: "classic", payment: "cheque" });
			if (lanesB) await runQueue();
			const urlA = await orderEditUrl(WP, fixture, a.orderId);
			const first = await adminRefund(page, urlA, { line: "Example Poster", qty: 1 });
			const second = await adminRefund(page, urlA, { line: "Example Mug", qty: 1 });
			assert.equal(first, 22, "one poster with tax");
			assert.equal(second, 13.2, "one mug with tax");
			const urlF = await orderEditUrl(WP, fixture, f.orderId);
			const full = await adminRefund(page, urlF, { line: "Example Ebook", qty: 1 });
			await adminStatus(page, await orderEditUrl(WP, fixture, c.orderId), "cancelled");
			const oa = await fixture("order", { id: a.orderId });
			assert.deepEqual(oa.refunds.map((r) => r.amount).sort((x, y) => x - y), [13.2, 22]);
			const of = await fixture("order", { id: f.orderId });
			assert.equal(of.refunds.length, 1);
			assert.equal(full, of.total, "the one line is the whole order");
			assert.equal(of.status, "refunded", "WooCommerce marks a fully refunded order refunded");
			assert.equal((await fixture("order", { id: c.orderId })).status, "cancelled");
			done.partial = { id: a.orderId, amounts: [first, second] };
			done.full = { id: f.orderId, amount: full, status: of.status };
			done.cancel = { id: c.orderId };
		});

		test("two partial refunds reach the keyed endpoint once each", async (t) => {
			if (await needs(t, "orders")) return;
			assert.ok(done.partial, "admin steps ran");
			await runQueue();
			await runQueueLater();
			await runQueueLater();
			const v = await engineView(done.partial.id);
			assert.deepEqual(v.refunds.map((r) => r.refund).sort((x, y) => x - y), [13.2, 22], "one item per refund, amount with tax");
			assert.equal(new Set(v.refunds.map((r) => r.rid)).size, 2, "distinct refund ids");
			assert.equal(v.voids.length, 0);
		});

		test("a full refund in the order screen: one refund item, no void", async (t) => {
			if (await needs(t, "orders")) return;
			assert.ok(done.full, "admin steps ran");
			await runQueueLater();
			const v = await engineView(done.full.id);
			assert.equal(v.refunds.length, 1);
			assert.equal(v.refunds[0].refund, done.full.amount);
			assert.equal(v.voids.length, 0, "fully refunded is not a void");
		});

		test("a cancellation in the order screen voids the on-hold order once", async (t) => {
			if (await needs(t, "orders")) return;
			assert.ok(done.cancel, "admin steps ran");
			await runQueueLater();
			await runQueueLater();
			const v = await engineView(done.cancel.id);
			assert.equal(v.purchases.length, 1, "on-hold was reported when placed");
			assert.equal(v.voids.length, 1, "one void");
		});
	});
}

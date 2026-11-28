// Mutation checks of the store suites (plan 8: "each must fail when the guarded line is removed"). Every entry
// switches on one deliberate break through the harness must-use plugin (the plugin's callbacks are removed from
// the hooks the guarded behavior hangs on), runs the same scenario the regular suite runs, and passes only when
// the scenario fails. A control run without the break comes first, so a scenario that is red anyway can never
// count as a caught mutation. Breaks that need a source edit are run by tools/mutate.mjs; both lists are in
// tests/playground/MUTATIONS.md.
import assert from "node:assert/strict";
import { after, before, describe, test } from "node:test";
import { randomSid } from "../../../tools/mock-engine/mock-engine.mjs";
import { mock, requireRunner } from "../../../tools/lib/site.mjs";
import { footerEvents, Shopper } from "../../../tools/lib/shopper.mjs";
import { configureStore, fixture, missing, needs, setStorage, store } from "../../../tools/lib/store-flows.mjs";
import * as S from "../../../tools/lib/store-scenarios.mjs";

requireRunner();
const noWc = await missing("woocommerce");

/** AJAX add, then a Store API add of the same product (quantity path): two add_to_cart with the right deltas. */
async function cartAdds() {
	const s = await store();
	const sh = new Shopper();
	await sh.ajaxAdd(s.products.mug, 1);
	let ev = (await sh.drain({ s: randomSid() })).filter((e) => e.name === "add_to_cart");
	assert.deepEqual(ev.map((e) => Number(e.props.qty)), [1], `AJAX add: ${JSON.stringify(ev)}`);
	await sh.storeAdd(s.products.mug, 2);
	ev = (await sh.drain({ s: randomSid() })).filter((e) => e.name === "add_to_cart");
	assert.deepEqual(ev.map((e) => Number(e.props.qty)), [2], `Store API add of a line in the cart: ${JSON.stringify(ev)}`);
}

/** view_item printed once on a product page. */
async function productView() {
	const s = await store();
	const r = await new Shopper().req(s.urls.product_mug);
	assert.equal(footerEvents(r.text).filter((e) => e.name === "view_item").length, 1);
}

/** [mutation id, what it breaks, parts needed, scenario that must catch it, order storage mode (default hpos)] */
const MUTATIONS = [
	["no-session-attach", "session id copied to the outbox at order creation", ["orders", "sync"], () => S.checkoutWithSession("classic")],
	["no-sync-endpoint", "the sync endpoint that hands over the session id", ["orders", "sync"], () => S.checkoutWithSession("store-api")],
	["no-refund-hooks", "refunds reported from woocommerce_order_refunded and woocommerce_update_order", ["orders"], S.partialRefunds],
	["no-status-hooks", "void on cancellation from the status hooks", ["orders"], S.onHoldThenCancel],
	["no-trash-hooks", "void on trash and delete from the WooCommerce order hooks", ["orders"], S.trashUntrashDelete],
	["no-legacy-post-hooks", "void on trash and delete from the wp-admin posts screens (legacy storage)", ["orders"], S.legacyAdminTrashRestoreDelete, "posts"],
	["no-flush", "the Action Scheduler runner that sends the outbox", ["orders"], () => S.checkoutWithoutSession("classic")],
	["no-cart-snapshot", "cart snapshot taken when the cart loads from the session", ["cart", "sync"], cartAdds],
	["no-shutdown-diff", "cart difference at shutdown (AJAX and Store API requests print no footer)", ["cart", "sync"], cartAdds],
	["no-footer", "page events printed in the footer block", ["front", "page"], productView],
];

describe("mutation checks (hook level)", { skip: noWc ? `PENDING: ${noWc}` : false }, () => {
	before(async () => {
		await fixture("mutation", { ids: [] });
		await setStorage("hpos");
		if (!(await missing("front"))) await configureStore();
	});
	after(async () => {
		await fixture("mutation", { ids: [] });
	});

	for (const [id, what, parts, scenario, mode = "hpos"] of MUTATIONS) {
		test(`${id}: removing ${what} is caught`, async (t) => {
			if (await needs(t, ...parts)) return;
			await setStorage(mode);
			await fixture("wipe_orders");
			await mock.reset(true);
			await scenario();
			await fixture("mutation", { ids: [id] });
			try {
				const set = await fixture("mutation", { ids: [id] });
				assert.deepEqual(set.mutation, [id], "mutation switched on");
				await fixture("wipe_orders");
				await mock.reset(true);
				await assert.rejects(scenario(), `mutation ${id} survived: the scenario passed with ${what} removed`);
			} finally {
				await fixture("mutation", { ids: [] });
			}
		});
	}
});

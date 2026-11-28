// Store flows shared by the Playground store suites, the mutation checks and the browser suites: configuring the
// plugin for orders, placing orders as a shopper, running the plugin's queue, and reading what reached the mock
// engine's keyed endpoint.
//
// Pending rule: a check that needs code of an unmerged lane calls `needs(t, part)`, which marks it pending with the
// lane, milestone and branch, decided by a probe of the running plugin (never by a guess).
import assert from "node:assert/strict";
import { TEST_API_KEY } from "../mock-engine/mock-engine.mjs";
import { fixture, mock, MOCK, pending, probe, sleep, waitFor, WP } from "./site.mjs";
import { Shopper } from "./shopper.mjs";

export const LANE_A6 = "needs lane A (milestone 6: src/Woo/Page/, assets/front/, branch lane-a6), not merged yet";
export const LANE_B7 = "needs lane B (milestone 7: src/Engine/AgentClient.php, src/Woo/Orders/, src/Woo/Queue/, branch lane-b7), not merged yet";

/** What each part needs from the probe, and which lane brings it. */
const PARTS = {
	woocommerce: { ok: (f) => f.woocommerce, why: "WooCommerce is not active in this run (start the runner with --wc)" },
	page: { ok: (f) => f.woocommerce && f.woo_page && f.page_events, why: `${LANE_A6} (Woo\\Page\\Boot or PageEvents missing)` },
	cart: { ok: (f) => f.woocommerce && f.woo_page && f.cart_diff, why: `${LANE_A6} (Woo\\Page\\CartDiff missing)` },
	sync: { ok: (f) => f.woocommerce && f.sync_endpoint, why: `${LANE_A6} (no plugin callback on wc_ajax_cawp_sync)` },
	orders: { ok: (f) => f.woocommerce && f.woo_orders && f.flush_hook && f.agent_client, why: `${LANE_B7} (Woo\\Orders\\Boot, Engine\\AgentClient or the cawp_flush action missing)` },
	outbox: { ok: (f) => f.woocommerce && f.outbox_table, why: `${LANE_B7} (table {prefix}cawp_outbox missing)` },
	subscriptions: { ok: (f) => f.woocommerce && f.woo_orders && f.subscriptions, why: `${LANE_B7} (Woo\\Orders\\Subscriptions missing)` },
	send_test: { ok: (f) => !!f.send_test, why: `${LANE_B7} (no admin-post or AJAX action for "Send test")` },
	front: { ok: (f) => f.frontend && f.script_tag, why: "needs lane A (milestone 3: src/Frontend/), not merged" },
};

let features = null;
/** Probe of the running plugin, read once per suite file (call refreshFeatures() after a reconfiguration). */
export async function storeFeatures() {
	if (!features) features = (await probe()).features;
	return features;
}
export async function refreshFeatures() {
	features = null;
	return storeFeatures();
}

/** The reason a part is missing, or an empty string. */
export async function missing(...parts) {
	const f = await storeFeatures();
	for (const p of parts) if (!PARTS[p].ok(f)) return PARTS[p].why;
	return "";
}

/** Marks the test pending when a part is missing; returns true then. */
export async function needs(t, ...parts) {
	const why = await missing(...parts);
	if (why) {
		pending(t, why);
		return true;
	}
	return false;
}

let storeCache = null;
export async function store(refresh = false) {
	if (!storeCache || refresh) storeCache = await fixture("store");
	return storeCache;
}

/**
 * Configures the plugin for the store suites: mock engine origin and client site key, discovery, site id `shop`,
 * the test API key, plus any settings. Resets the mock (keeping its config).
 */
export async function configureStore(settings = {}) {
	const out = await fixture("configure", { settings: { site_id: "shop", ...settings }, api_key: TEST_API_KEY });
	assert.equal(out.configured, true, `plugin configured against the mock: ${JSON.stringify(out).slice(0, 400)}`);
	await mock.reset(true);
	return out;
}

/** Sets the order storage mode and reads it back in a fresh request. */
export async function setStorage(mode) {
	const r = await fixture("storage", { mode });
	assert.equal(r.error, "", `storage switch to ${mode}: ${r.error}`);
	const st = await fixture("storage_state");
	assert.equal(st.mode, mode, `order storage read back: ${JSON.stringify(st)}`);
	return st;
}

/** Runs the plugin's queue (due `cawp_flush` actions; `force` also runs actions scheduled later). */
export async function runQueue({ force = false, max = 5 } = {}) {
	const r = await fixture("run_queue", { force, max });
	assert.deepEqual(r.errors ?? [], [], `queue run threw: ${JSON.stringify(r.errors)}`);
	return r;
}

/** Moves waiting rows to now and runs everything, as a later scheduler run would. */
export async function runQueueLater() {
	await fixture("queue_due");
	return runQueue({ force: true });
}

/** Keyed calls the mock received (requests to agent/v1/events), with parsed bodies. */
export async function keyedCalls() {
	const log = await mock.log("/_emdash/api/plugins/cookieless-analytics/agent/v1/events");
	return log.map((e) => {
		let body = null;
		try {
			body = JSON.parse(e.body);
		} catch {
			body = null;
		}
		return { ...e, json: body, events: body?.events ?? [] };
	});
}

/** Order reference pattern of the plan: `<order id>.<10 hex characters>`. */
export const OID_RE = /^(\d+)\.[0-9a-f]{10}$/;
export const oidOf = (id) => (o) => typeof o === "string" && OID_RE.test(o) && o.startsWith(`${id}.`);

/** Everything the mock knows about one WooCommerce order: stored order row, keyed items, events. */
export async function engineView(orderId) {
	const st = await mock.state();
	const mine = oidOf(orderId);
	const calls = await keyedCalls();
	const items = calls.flatMap((c) => c.events.map((ev) => ({ ...ev, call: c.seq, status: c.status, fault: c.fault ?? false })));
	const purchaseItems = items.filter((ev) => mine(ev.oid) && ev.val !== undefined && ev.refund === undefined && ev.void === undefined);
	const sids = new Set(purchaseItems.map((ev) => ev.sid).filter(Boolean));
	return {
		orders: st.orders.filter((o) => mine(o.oid)),
		events: st.events.filter((e) => mine(e.oid)),
		purchaseCalls: [...new Set(purchaseItems.map((ev) => ev.call))],
		purchases: purchaseItems,
		refunds: items.filter((ev) => mine(ev.oid) && ev.refund !== undefined),
		voids: items.filter((ev) => mine(ev.oid) && ev.void === true),
		// Server events without a reference that belong to this order's calls (items, checkout steps).
		related: items.filter((ev) => !ev.oid && purchaseItems.some((p) => p.call === ev.call)),
		calls,
		sids,
		state: st,
	};
}

/** The order's state in WooCommerce (status, totals, protected meta, storage rows). */
export const order = (id, needle = "") => fixture("order", { id, needle });
export const orderAction = (id, action, args = {}) => fixture("order_action", { id, action, ...args });

/**
 * Places an order as a guest shopper.
 *
 * @param {object} o
 * @param {"classic"|"store-api"} [o.via]   checkout path
 * @param {string}  [o.payment]               gateway id (cod: processing, bacs and cheque: on-hold)
 * @param {Array}   [o.lines]                 [product key, qty] pairs from the store fixture
 * @param {string}  [o.sid]                   session id to hand over through the sync call (seeded at the mock)
 * @param {boolean} [o.seed]                  seed the sid at the mock as a page view session (default true)
 * @param {boolean} [o.objection]             send `{"o":1}` through the sync call instead of a sid
 * @param {object}  [o.headers]               headers for every shopper request (for example `sec-gpc: 1`)
 * @param {object}  [o.checkoutHeaders]       headers only for the request that places the order
 * @param {string}  [o.coupon]                coupon code applied before checkout
 */
export async function placeOrder({ via = "classic", payment = "cod", lines = [["mug", 1]], sid = "", seed = true, objection = false, headers = {}, checkoutHeaders = {}, coupon = "" } = {}) {
	const s = await store();
	const shopper = new Shopper({ headers });
	await fixture("store_mode", { mode: via === "classic" ? "classic" : "blocks" });
	for (const [key, qty] of lines) {
		const id = s.products[key];
		assert.ok(id, `product ${key} in the store fixture`);
		if (via === "classic") {
			if (key.startsWith("shirt_")) await shopper.ajaxAdd(id, qty, { variation_id: String(id), attribute_size: key.endsWith("_s") ? "S" : "M" });
			else await shopper.ajaxAdd(id, qty);
		} else await shopper.storeAdd(id, qty);
	}
	if (coupon) {
		if (via === "classic") {
			const cart = await shopper.req(s.urls.classic_cart);
			const r = await shopper.applyCouponAjax(coupon, Shopper.pageNonces(cart.text).applyCoupon);
			assert.equal(r.status, 200, `coupon ${coupon}`);
		} else {
			const r = await shopper.storeCoupon(coupon);
			assert.ok(r.status < 300, `coupon ${coupon}: ${r.text.slice(0, 200)}`);
		}
	}
	const sync = { sent: false, data: null };
	if (sid || objection) {
		const f = await storeFeatures();
		if (f.sync_endpoint) {
			if (sid && seed) await fetch(`${MOCK}/__mock/sessions`, { method: "POST", body: JSON.stringify({ sid, site: "shop" }) });
			const r = await shopper.sync(objection ? { o: 1 } : { s: sid });
			sync.sent = true;
			sync.data = r.data;
			sync.status = r.status;
		}
	}
	const placed =
		via === "classic"
			? await shopper.checkoutClassic({ checkoutUrl: s.urls.classic_checkout, payment, shippingMethod: lines.every(([k]) => k === "ebook") ? "" : s.flat_rate, headers: checkoutHeaders })
			: await shopper.checkoutStoreApi({ payment, headers: checkoutHeaders });
	assert.ok(placed.orderId > 0, `order id from the ${via} checkout`);
	return { ...placed, shopper, sid, sync };
}

/** Waits until the mock holds a stored order for this WooCommerce order. */
export async function waitEngineOrder(orderId, timeout = 30_000) {
	return waitFor(async () => {
		const v = await engineView(orderId);
		return v.orders.length ? v : null;
	}, { timeout, interval: 500 });
}

export { fixture, mock, MOCK, sleep, waitFor, WP };

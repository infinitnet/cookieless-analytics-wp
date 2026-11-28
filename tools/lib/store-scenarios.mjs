// Order scenarios of the store suites (plan 4.6, 4.7, 8 layer 2). Each scenario drives WooCommerce, runs the
// plugin's queue and asserts what reached the mock engine's keyed endpoint; it throws on the first broken rule.
// store-orders.test.mjs runs them once per order storage mode; store-mutations.test.mjs runs the same functions
// with a deliberate break switched on and expects them to throw.
import assert from "node:assert/strict";
import { randomSid, TEST_API_KEY } from "../mock-engine/mock-engine.mjs";
import { ADMIN, login, probe, TOKEN } from "./site.mjs";
import { Shopper } from "./shopper.mjs";
import { engineView, fixture, keyedCalls, mock, MOCK, oidOf, order, orderAction, placeOrder, runQueue, runQueueLater, sleep, store, WP } from "./store-flows.mjs";

const round2 = (n) => Math.round(n * 100) / 100;

/** Outbox rows of one order, found by column names (`order...`, `op...`) so a rename inside the lane is harmless. */
export async function outboxRows(orderId) {
	const { rows } = await fixture("outbox");
	if (!rows) return null;
	const orderCol = (r) => Object.keys(r).find((k) => /order/.test(k));
	return rows
		.filter((r) => Number(r[orderCol(r)]) === Number(orderId))
		.map((r) => {
			const op = Object.keys(r).find((k) => /^op|operation/.test(k));
			const attempts = Object.keys(r).find((k) => /attempt/.test(k));
			const state = Object.keys(r).find((k) => /^state$|status/.test(k));
			return { op: op ? r[op] : undefined, attempts: attempts ? Number(r[attempts]) : undefined, state: state ? r[state] : undefined, row: r };
		});
}

/** The purchase item of an order as sent, the last one. */
function lastPurchase(v) {
	return v.purchases.at(-1);
}

/** Common rules of every reported purchase. */
function assertPurchase(v, o, { sid = null, type = "checkout" } = {}) {
	assert.equal(v.orders.length, 1, `exactly one engine order for WooCommerce order ${o.id}: ${JSON.stringify(v.orders).slice(0, 400)}`);
	const p = lastPurchase(v);
	assert.ok(p, "a purchase item was sent");
	assert.equal(p.name, "purchase");
	assert.match(p.oid, /^\d+\.[0-9a-f]{10}$/, "order reference is <id>.<10 hex>, never the bare id");
	assert.notEqual(p.oid, String(o.id));
	assert.equal(p.val, o.total, "value is the order total with tax and shipping");
	assert.equal(p.cur, o.currency);
	if (sid) assert.equal(p.sid, sid, "session id attached");
	else assert.equal(p.sid, undefined, "no session id");
	assert.ok(p.p && typeof p.p === "object", "purchase properties");
	assert.equal(p.p.type, type);
	assert.equal(round2(Number(p.p.tax)), round2(o.tax), "tax property");
	assert.equal(round2(Number(p.p.shipping)), round2(o.shipping), "shipping property");
	assert.equal(Number(p.p.lines), o.items.length, "lines property");
	assert.equal(Number(p.p.units), o.items.reduce((a, i) => a + i.qty, 0), "units property");
	if (o.payment_method) assert.equal(p.p.payment, o.payment_method, "payment property");
	for (const v2 of Object.values(p.p)) assert.ok(typeof v2 !== "string" || v2.length <= 128, "strings cut to 128 characters");
	assert.ok(Object.keys(p.p).length <= 10, "at most 10 properties");
	assert.equal(v.orders[0].val, o.total, "engine stored the amount");
	return p;
}

/** Keyed calls carry only the API key in its header, the site id, and no secret in the body. */
function assertKeyedCalls(calls) {
	assert.ok(calls.length > 0, "at least one keyed call");
	for (const c of calls) {
		assert.equal(c.method, "POST");
		assert.equal(c.headers["x-api-key"], TEST_API_KEY, "API key in its header");
		assert.equal(c.json?.site, "shop", "site id of the client site");
		assert.ok(!c.body.includes(TEST_API_KEY.split(".")[1]), "API key never in the body");
		assert.ok((c.json?.events ?? []).length >= 1 && c.json.events.length <= 20, "1 to 20 events per call");
		assert.match(String(c.headers["user-agent"] ?? ""), /cookieless|cawp/i, "user agent names the plugin");
	}
}

/** A purchase and its refund or void never share a call. */
function assertNoRefundWithPurchase(v) {
	for (const c of v.calls) {
		const mine = c.events.filter((e) => typeof e.oid === "string" && v.purchases.some((p) => p.oid === e.oid));
		const hasPurchase = mine.some((e) => e.val !== undefined && e.refund === undefined);
		const hasRefundOrVoid = mine.some((e) => e.refund !== undefined || e.void === true);
		assert.ok(!(hasPurchase && hasRefundOrVoid), `call ${c.seq} mixes a purchase with its refund or void`);
	}
}

/** The session id never reaches order meta (both storages, raw SQL). */
async function assertSidNotStored(orderId, sid) {
	const o = await order(orderId, sid);
	assert.deepEqual(o.needle_found, [], `session id found in order meta: ${o.needle_found.join(", ")}`);
	return o;
}

/** Classic or block checkout with a session id from the sync call: purchase, items and checkout steps. */
export async function checkoutWithSession(via = "classic") {
	const sid = randomSid();
	const placed = await placeOrder({ via, sid, lines: [["mug", 2], ["shirt_m", 1]] });
	assert.equal(placed.sync.sent, true, "sync call sent");
	assert.equal(placed.sync.status, 200, "sync call answered");
	await runQueue();
	const v = await engineView(placed.orderId);
	const o = await assertSidNotStored(placed.orderId, sid);
	const p = assertPurchase(v, o, { sid });
	assertKeyedCalls(v.calls);
	assert.equal(v.purchaseCalls.length, 1, "one keyed call carried the purchase");
	const items = v.related.filter((e) => e.name === "purchase_item");
	assert.equal(items.length, 2, "one purchase_item per line");
	const shirt = items.find((e) => Number(e.p?.variant) > 0);
	const s = await store();
	assert.ok(shirt, "variation line has a variant");
	assert.equal(Number(shirt.p.id), s.products.shirt, "item id is the parent product");
	assert.equal(Number(shirt.p.variant), s.products.shirt_m, "variant is the variation id");
	for (const it of items) assert.equal(it.val, undefined, "no value on purchase_item");
	const ship = v.related.find((e) => e.name === "add_shipping_info");
	const pay = v.related.find((e) => e.name === "add_payment_info");
	assert.ok(ship && pay, "checkout steps sent with a session id");
	assert.equal(ship.sid, sid);
	assert.equal(pay.sid, sid);
	assert.equal(pay.p?.method, "cod");
	assert.ok(Object.keys(o.cawp_meta).length > 0, "reported state stored as protected order meta");
	return { placed, v, p };
}

/** No sync call before the order: purchase without session, no checkout steps (they need a session). */
export async function checkoutWithoutSession(via = "classic") {
	const placed = await placeOrder({ via });
	await runQueue();
	const v = await engineView(placed.orderId);
	assertPurchase(v, await order(placed.orderId));
	assert.equal(v.related.filter((e) => e.name === "add_shipping_info" || e.name === "add_payment_info").length, 0, "no checkout steps without a session id");
	return { placed, v };
}

/** Bank transfer: on-hold counts when placed; a cancellation voids it once. */
export async function onHoldThenCancel() {
	const placed = await placeOrder({ via: "classic", payment: "bacs" });
	await runQueue();
	let v = await engineView(placed.orderId);
	assertPurchase(v, await order(placed.orderId));
	await orderAction(placed.orderId, "status", { status: "cancelled" });
	await runQueue();
	await runQueueLater();
	v = await engineView(placed.orderId);
	assert.equal(v.voids.length, 1, "one void after the cancellation");
	assert.equal(v.orders[0].voided, true, "engine order voided");
	assertNoRefundWithPurchase(v);
	return v;
}

/** Processing then failed after the report: void once. Pending and failed orders are never reported. */
export async function failTransitions() {
	const pendingOrder = await fixture("create_order", { created_via: "checkout", status: "pending" });
	await fixture("order_action", { id: pendingOrder.id, action: "status", status: "failed" });
	await runQueue();
	await runQueueLater();
	let v = await engineView(pendingOrder.id);
	assert.equal(v.purchases.length, 0, "pending and failed orders are never reported");
	const placed = await placeOrder({ via: "classic" });
	await runQueue();
	await orderAction(placed.orderId, "status", { status: "failed" });
	await runQueue();
	await runQueueLater();
	v = await engineView(placed.orderId);
	assert.equal(v.purchases.length, 1);
	assert.equal(v.voids.length, 1, "reported then failed: void once");
	return v;
}

/** Two partial refunds, each once, against the reported order; never in the purchase's call. */
export async function partialRefunds() {
	const placed = await placeOrder({ via: "classic", lines: [["poster", 2]] });
	await runQueue();
	const r1 = await orderAction(placed.orderId, "refund", { amount: "5.00" });
	const r2 = await orderAction(placed.orderId, "refund", { amount: "3.25" });
	await runQueue();
	await runQueueLater();
	const v = await engineView(placed.orderId);
	assert.equal(v.refunds.length, 2, `two refund items: ${JSON.stringify(v.refunds)}`);
	const byRid = new Map(v.refunds.map((r) => [String(r.rid), r]));
	assert.equal(byRid.get(String(r1.refund_id))?.refund, 5, "first refund amount, rid = WooCommerce refund id");
	assert.equal(byRid.get(String(r2.refund_id))?.refund, 3.25, "second refund amount");
	for (const r of v.refunds) {
		assert.equal(r.oid, lastPurchase(v).oid, "refund against the purchase reference");
		assert.equal(r.cur, "USD");
		assert.equal(typeof r.ts, "number", "refund time");
	}
	assert.equal(round2(v.orders[0].refunds.reduce((a, r) => a + r.amount, 0)), 8.25, "engine adds partial refunds up");
	assertNoRefundWithPurchase(v);
	assert.equal(v.voids.length, 0, "a refund is not a void");
	return v;
}

/** The status refunded makes WooCommerce create the rest of the refund: one refund item, no void. */
export async function fullRefundByStatus() {
	const placed = await placeOrder({ via: "store-api", lines: [["mug", 1]] });
	await runQueue();
	await orderAction(placed.orderId, "status", { status: "refunded" });
	await runQueue();
	await runQueueLater();
	const v = await engineView(placed.orderId);
	const o = await order(placed.orderId);
	assert.equal(v.refunds.length, 1);
	assert.equal(v.refunds[0].refund, o.total, "full amount");
	assert.equal(v.voids.length, 0, "fully refunded is a refund, not a void");
	return v;
}

/** Trash voids once; untrash does not create a second engine order; delete voids. */
export async function trashUntrashDelete() {
	const a = await placeOrder({ via: "classic" });
	await runQueue();
	await orderAction(a.orderId, "trash");
	await runQueue();
	await runQueueLater();
	let v = await engineView(a.orderId);
	assert.equal(v.voids.length, 1, "trash: one void");
	await orderAction(a.orderId, "untrash");
	await runQueue();
	await runQueueLater();
	v = await engineView(a.orderId);
	assert.equal(v.orders.length, 1, "untrash: still one engine order");
	const b = await placeOrder({ via: "classic" });
	await runQueue();
	await orderAction(b.orderId, "delete");
	await runQueue();
	await runQueueLater();
	const w = await engineView(b.orderId);
	assert.equal(w.voids.length, 1, "delete: one void");
	return { v, w };
}

/** A wp-admin request as a logged in user: status, body and redirect target. */
async function adminRequest(cookies, path) {
	const r = await fetch(path.startsWith("http") ? path : `${WP}${path}`, { headers: { cookie: cookies }, redirect: "manual", signal: AbortSignal.timeout(300_000) });
	return { status: r.status, text: await r.text(), location: r.headers.get("location") ?? "" };
}

/** The nonce of the bulk action form of a posts list screen (`bulk-posts`). */
function bulkNonce(html) {
	const m = /<input[^>]*name="_wpnonce"[^>]*value="([0-9a-f]+)"/.exec(html) ?? /<input[^>]*value="([0-9a-f]+)"[^>]*name="_wpnonce"/.exec(html);
	assert.ok(m, "bulk action nonce on the orders list");
	return m[1];
}

/**
 * Legacy order storage, through the wp-admin posts screens an administrator uses: "Move to Trash" on the order
 * edit screen (post.php, wp_trash_post()), "Restore" from the Trash view of the orders list (edit.php bulk
 * action, wp_untrash_post()) and "Delete Permanently" (edit.php bulk action, wp_delete_post()). None of these
 * fires a WooCommerce order hook or saves the order, unlike `$order->delete()`.
 */
export async function legacyAdminTrashRestoreDelete() {
	const st = await fixture("storage_state");
	assert.equal(st.mode, "posts", "this scenario needs the legacy posts storage");
	const cookies = await login(ADMIN);
	const a = await placeOrder({ via: "classic" });
	await runQueue();
	const placed = await order(a.orderId);
	let v = await engineView(a.orderId);
	assert.equal(v.orders.length, 1, "reported before the trash");

	// Move to Trash on the order edit screen.
	const edit = await adminRequest(cookies, `/wp-admin/post.php?post=${a.orderId}&action=edit`);
	assert.equal(edit.status, 200, "legacy order edit screen");
	const amp = "&(?:amp;|#038;)?";
	const href = new RegExp(`href="([^"]*post\\.php\\?post=${a.orderId}${amp}action=trash${amp}_wpnonce=[0-9a-f]+)"`).exec(edit.text);
	assert.ok(href, `Move to Trash link on the order edit screen: ${(/[^\n]{0,200}action=trash[^\n]{0,200}/.exec(edit.text) ?? ["none"])[0]}`);
	const trashed = await adminRequest(cookies, href[1].replaceAll("&amp;", "&").replaceAll("&#038;", "&"));
	assert.equal(trashed.status, 302, `trash request redirects back to the list: ${trashed.status}`);
	assert.equal((await order(a.orderId)).status, "trash", "order is in the trash");
	await runQueue();
	await runQueueLater();
	v = await engineView(a.orderId);
	assert.equal(v.voids.length, 1, "Move to Trash in wp-admin: one void");
	assert.equal(v.orders[0].val, null, "engine order voided");

	// Restore from the Trash view of the orders list.
	let list = await adminRequest(cookies, "/wp-admin/edit.php?post_status=trash&post_type=shop_order");
	assert.equal(list.status, 200, "orders list, Trash view");
	const restored = await adminRequest(cookies, `/wp-admin/edit.php?post_type=shop_order&post_status=trash&action=untrash&post[]=${a.orderId}&_wpnonce=${bulkNonce(list.text)}`);
	assert.equal(restored.status, 302, `restore request redirects: ${restored.status}`);
	assert.equal((await order(a.orderId)).status, placed.status, "order restored to its earlier status");
	await runQueue();
	await runQueueLater();
	v = await engineView(a.orderId);
	assert.equal(v.orders.length, 1, "restore: still one engine order");
	assert.equal(v.voids.length, 1, "restore: no second void");
	assert.equal(v.orders[0].val, placed.total, "restore: the amount is reported again");

	// Delete Permanently from the orders list (the bulk action the Trash view offers), on a reported order.
	const b = await placeOrder({ via: "classic" });
	await runQueue();
	assert.equal((await engineView(b.orderId)).orders.length, 1, "second order reported");
	list = await adminRequest(cookies, "/wp-admin/edit.php?post_type=shop_order");
	assert.equal(list.status, 200, "orders list");
	const deleted = await adminRequest(cookies, `/wp-admin/edit.php?post_type=shop_order&action=delete&post[]=${b.orderId}&_wpnonce=${bulkNonce(list.text)}`);
	assert.equal(deleted.status, 302, `delete request redirects: ${deleted.status}`);
	assert.equal((await order(b.orderId)).exists, false, "order deleted");
	await runQueue();
	await runQueueLater();
	const w = await engineView(b.orderId);
	assert.equal(w.voids.length, 1, "Delete Permanently in wp-admin: one void");
	assert.equal(w.orders[0].val, null, "engine order voided");

	// Trash, then Delete Permanently from the Trash view: still one void.
	await adminRequest(cookies, `/wp-admin/edit.php?post_type=shop_order&action=trash&post[]=${a.orderId}&_wpnonce=${bulkNonce(list.text)}`);
	assert.equal((await order(a.orderId)).status, "trash", "bulk Move to Trash");
	list = await adminRequest(cookies, "/wp-admin/edit.php?post_status=trash&post_type=shop_order");
	await adminRequest(cookies, `/wp-admin/edit.php?post_type=shop_order&post_status=trash&action=delete&post[]=${a.orderId}&_wpnonce=${bulkNonce(list.text)}`);
	assert.equal((await order(a.orderId)).exists, false, "trashed order deleted");
	await runQueue();
	await runQueueLater();
	v = await engineView(a.orderId);
	assert.equal(v.voids.length, 2, "trash after the restore voids once more; the delete adds nothing");
	return { v, w };
}

/** The protected order meta with the reported state is not part of a WooCommerce REST order answer. */
export async function restHidesReportedState() {
	const a = await placeOrder({ via: "classic" });
	await runQueue();
	const o = await order(a.orderId);
	assert.ok(o.cawp_meta?._cawp_reported, "the reported state is stored on the order");
	const cookies = await login(ADMIN);
	const dash = await adminRequest(cookies, "/wp-admin/index.php");
	const nonce = /createNonceMiddleware\(\s*"([0-9a-f]+)"\s*\)/.exec(dash.text);
	assert.ok(nonce, "REST nonce on the dashboard");
	const r = await fetch(`${WP}/?rest_route=/wc/v3/orders/${a.orderId}`, { headers: { cookie: cookies, "x-wp-nonce": nonce[1] }, signal: AbortSignal.timeout(300_000) });
	const text = await r.text();
	assert.equal(r.status, 200, `REST order answer: ${text.slice(0, 200)}`);
	const body = JSON.parse(text);
	assert.equal(body.id, a.orderId);
	assert.ok(Array.isArray(body.meta_data), "the answer lists order meta");
	assert.equal(body.meta_data.filter((m) => m.key === "_cawp_reported").length, 0, "no _cawp_reported in meta_data");
	assert.ok(!text.includes(o.cawp_meta._cawp_reported.ref ?? "no-ref-stored"), "the order reference with its keyed suffix is not in the answer");
}

/** Total changed within 6 days: sale again with the new amount. After 6 days: nothing more. */
export async function valueCorrection() {
	const a = await placeOrder({ via: "classic" });
	await runQueue();
	await orderAction(a.orderId, "total", { total: "99.00" });
	await runQueue();
	await runQueueLater();
	let v = await engineView(a.orderId);
	assert.equal(v.orders.length, 1);
	assert.equal(v.orders[0].val, 99, "engine order carries the corrected amount");
	assert.equal(lastPurchase(v).val, 99);
	const b = await placeOrder({ via: "classic" });
	await runQueue();
	const before = (await engineView(b.orderId)).purchases.length;
	const week = 7 * 86400;
	await fixture("clock", { offset: week });
	await mock.config({ clockOffset: week });
	try {
		await orderAction(b.orderId, "total", { total: "77.00" });
		await runQueue();
		await runQueueLater();
		v = await engineView(b.orderId);
		assert.equal(v.purchases.length, before, "no correction after the 6 day window");
	} finally {
		await fixture("clock", { offset: 0 });
		await mock.config({ clockOffset: 0 });
	}
	return v;
}

/** Admin, REST and import orders are left out by default; the setting includes them. */
export async function excludedSources() {
	const a = await fixture("create_order", { created_via: "admin" });
	const r = await fixture("create_order", { created_via: "rest-api" });
	await runQueue();
	await runQueueLater();
	assert.equal((await engineView(a.id)).purchases.length, 0, "admin order not reported");
	assert.equal((await engineView(r.id)).purchases.length, 0, "REST order not reported");
	await orderAction(a.id, "refund", { amount: "1.00" });
	await runQueueLater();
	assert.equal((await engineView(a.id)).refunds.length, 0, "refund of a never reported order: nothing");
	await fixture("settings", { settings: { external_orders: true } });
	try {
		const b = await fixture("create_order", { created_via: "admin" });
		await runQueue();
		await runQueueLater();
		assert.equal((await engineView(b.id)).purchases.length, 1, "setting on: admin order reported");
	} finally {
		await fixture("settings", { settings: { external_orders: false } });
	}
}

/** An order placed by a user with an excluded role (editor) is not reported. */
export async function excludedRole() {
	const e = await fixture("create_order", { created_via: "checkout", customer_login: "cawp_editor" });
	await runQueue();
	await runQueueLater();
	assert.equal((await engineView(e.id)).purchases.length, 0, "editor's order not reported");
	const c = await fixture("create_order", { created_via: "checkout", customer_login: "cawp_subscriber" });
	await runQueue();
	assert.equal((await engineView(c.id)).purchases.length, 1, "subscriber's order reported (control)");
}

/** Renewal through the Subscriptions stubs: purchase of type renewal, no session, once. */
export async function renewal() {
	await fixture("subs_stubs", { on: true });
	try {
		const n = await fixture("create_order", { created_via: "subscription", renewal_of: 9001 });
		await runQueue();
		await orderAction(n.id, "rehook");
		await runQueue();
		await runQueueLater();
		const v = await engineView(n.id);
		assert.equal(v.purchases.length, 1, "renewal reported once");
		const p = assertPurchase(v, await order(n.id), { type: "renewal" });
		assert.equal(p.sid, undefined);
		const parent = await fixture("create_order", { created_via: "checkout", subscription_type: "parent" });
		await runQueue();
		const pv = await engineView(parent.id);
		assert.ok(["subscription", "parent"].includes(lastPurchase(pv)?.p?.type), `parent order type: ${lastPurchase(pv)?.p?.type}`);
		return v;
	} finally {
		await fixture("subs_stubs", { on: false });
	}
}

/** A zero value order is reported with value 0, once; an unlisted currency is not sent. */
export async function zeroAndCurrency() {
	const z = await fixture("create_order", { created_via: "checkout", zero: true });
	await runQueue();
	await runQueueLater();
	const v = await engineView(z.id);
	assert.ok(v.purchases.length <= 1, "zero order at most once");
	if (v.purchases.length) assert.equal(lastPurchase(v).val, 0);
	const codes = (await mock.state()).engine.currencyCodes ?? [];
	// A code WooCommerce lists that the engine does not (Bitcoin is in WooCommerce's list).
	const unlisted = ["BTC", "IRT", "PRB", "GGP"].find((c) => codes.length && !codes.includes(c));
	if (unlisted) {
		const c = await fixture("create_order", { created_via: "checkout", currency: unlisted });
		assert.equal(c.state.currency, unlisted, "WooCommerce kept the currency");
		await runQueue();
		await runQueueLater();
		assert.equal((await engineView(c.id)).purchases.length, 0, `currency ${unlisted} not sent`);
	}
	return v;
}

/** Dedupe: the hooks fired again, the queue run again and the thank-you page loaded three times send nothing new. */
export async function dedupe() {
	const placed = await placeOrder({ via: "classic" });
	await orderAction(placed.orderId, "rehook");
	await orderAction(placed.orderId, "rehook");
	const rows = await outboxRows(placed.orderId);
	if (rows) assert.equal(rows.filter((r) => /sale/.test(String(r.op))).length, 1, `one sale row in the outbox: ${JSON.stringify(rows.map((r) => r.row))}`);
	// Layer 2 on its own (layer 3, the reported state, already stops the rehook above): the table refuses a copy.
	const dup = await fixture("outbox_duplicate", { order: placed.orderId });
	if (dup.table && dup.row) assert.equal(dup.inserted, false, "the outbox refuses a second row for the same order, operation and reference");
	await runQueue();
	await runQueue({ force: true });
	await runQueueLater();
	let v = await engineView(placed.orderId);
	assert.equal(v.purchases.length, 1, "one purchase sent");
	const callsBefore = (await keyedCalls()).length;
	const rowsBefore = (await outboxRows(placed.orderId))?.length;
	for (let i = 0; i < 3; i++) {
		const page = await placed.shopper.req(placed.redirect);
		assert.equal(page.status, 200, "thank-you page");
	}
	await orderAction(placed.orderId, "rehook");
	await runQueue({ force: true });
	await runQueueLater();
	v = await engineView(placed.orderId);
	assert.equal((await keyedCalls()).length, callsBefore, "thank-you reloads and repeated hooks send nothing");
	if (rowsBefore !== undefined) assert.equal((await outboxRows(placed.orderId)).length, rowsBefore, "and queue nothing");
	assert.equal(v.orders.length, 1);
	return v;
}

/** 429 with Retry-After: not an attempt, sent after the wait. */
export async function retry429() {
	await fetch(`${MOCK}/__mock/faults`, { method: "POST", body: JSON.stringify({ route: "events", responses: [{ status: 429, headers: { "retry-after": "3" }, body: { ok: false, error: "rate_limited" } }] }) });
	const placed = await placeOrder({ via: "classic" });
	await runQueue();
	let v = await engineView(placed.orderId);
	assert.equal(v.orders.length, 0, "nothing stored on 429");
	assert.equal(v.calls.at(-1)?.status, 429);
	const rows = await outboxRows(placed.orderId);
	const sale = rows?.find((r) => /sale/.test(String(r.op)));
	if (sale?.attempts !== undefined) assert.equal(sale.attempts, 0, "a 429 is not counted as an attempt");
	await sleep(4000);
	await runQueue({ force: true });
	v = await engineView(placed.orderId);
	assertPurchase(v, await order(placed.orderId));
	return v;
}

/** 503, then the retry: one stored order; events without a reference are not repeated. */
export async function retry5xx({ fault = { status: 503 }, lost = false } = {}) {
	await fetch(`${MOCK}/__mock/faults`, { method: "POST", body: JSON.stringify({ route: "events", responses: [lost ? { ...fault, after: true } : fault] }) });
	const sid = randomSid();
	const placed = await placeOrder({ via: "classic", sid, lines: [["mug", 1], ["poster", 1]] });
	await runQueue();
	let v = await engineView(placed.orderId);
	assert.equal(v.orders.length, lost ? 1 : 0, lost ? "the engine kept the order of the lost answer" : "nothing stored on the failed call");
	const rows = await outboxRows(placed.orderId);
	const sale = rows?.find((r) => /sale/.test(String(r.op)));
	if (sale?.attempts !== undefined) assert.ok(sale.attempts >= 1, "the failure counted as an attempt");
	await runQueueLater();
	v = await engineView(placed.orderId);
	assert.equal(v.orders.length, 1, "one engine order after the retry");
	assert.ok(v.purchases.length >= 2, "the purchase was sent again");
	const items = (await mock.state()).events.filter((e) => e.name === "purchase_item" && v.calls.some((c) => c.events.some((x) => x.name === "purchase_item")));
	const itemCalls = v.calls.filter((c) => c.events.some((x) => x.name === "purchase_item"));
	assert.ok(itemCalls.length <= 1, "purchase_item events are not retried (at most once delivery)");
	if (lost) assert.equal(v.orders[0].reposts, 1, "the retry was a duplicate the engine replaced");
	return { v, items };
}

/** A 404 pauses the queue (configuration problem); rows are kept; a successful Send test resumes it. */
export async function pauseAndResume({ sendTest = true } = {}) {
	await fetch(`${MOCK}/__mock/faults`, { method: "POST", body: JSON.stringify({ route: "events", responses: [{ status: 404, body: {} }] }) });
	const placed = await placeOrder({ via: "classic" });
	await runQueue();
	const callsAfter404 = (await keyedCalls()).length;
	await runQueueLater();
	await runQueueLater();
	assert.equal((await keyedCalls()).length, callsAfter404, "paused: no further keyed calls");
	const rows = await outboxRows(placed.orderId);
	if (rows) assert.ok(rows.some((r) => /sale/.test(String(r.op)) && !/fail|skip/.test(String(r.state))), "the sale row is kept, not failed");
	if (!sendTest) return null;
	const res = await sendTestAsAdmin();
	assert.ok(res.ok, `Send test: ${res.detail}`);
	const test = (await keyedCalls()).at(-1);
	assert.equal(test.status, 200, "Send test reached the keyed endpoint");
	assert.ok((test.json?.events ?? []).length === 1, "one item");
	assert.equal(test.response?.data?.rejected?.[0]?.reason, "reserved_name", "the test item is rejected per item and stores nothing");
	await runQueue({ force: true });
	await runQueueLater();
	const v = await engineView(placed.orderId);
	assert.equal(v.orders.length, 1, "queue resumed after Send test");
	return v;
}

/**
 * A paused queue resumes on its own: an hour after the pause (plugin clock moved forward) the next run repeats the
 * Send test key check, the engine passes it, and the waiting purchase goes out in the same run.
 */
export async function pauseThenAutomaticResume() {
	await fetch(`${MOCK}/__mock/faults`, { method: "POST", body: JSON.stringify({ route: "events", responses: [{ status: 404, body: {} }] }) });
	const placed = await placeOrder({ via: "classic" });
	await runQueue();
	await runQueueLater();
	assert.equal((await engineView(placed.orderId)).orders.length, 0, "paused after the 404");
	const before = (await keyedCalls()).length;
	try {
		await fixture("clock", { offset: 3601 });
		await runQueueLater();
		await runQueueLater();
		const calls = (await keyedCalls()).slice(before);
		assert.ok(calls.length >= 2, `a probe and the purchase: ${calls.length} calls`);
		assert.deepEqual(calls[0].events.map((e) => e.name), ["_cawp_test"], "the first call after the pause is the key check");
		const v = await engineView(placed.orderId);
		assert.equal(v.orders.length, 1, "the queue resumed without a click and reported the order");
		return v;
	} finally {
		await fixture("clock", { offset: 0 });
	}
}

/** Clicks "Send test" on the Status tab as the administrator. */
export async function sendTestAsAdmin() {
	const r = await queueButtonAsAdmin("cawp_send_test");
	return { ...r, ok: r.ok && /cawp_queue=test_ok/.test(r.where) };
}

/**
 * Submits one of the queue forms of the settings page Status tab ("Send test", "Retry failed") as the
 * administrator, with the fields the page printed (action and nonce). Fails when the page has no such form.
 */
export async function queueButtonAsAdmin(action) {
	const cookies = await login(ADMIN);
	const shopper = new Shopper();
	for (const c of cookies.split("; ")) {
		const i = c.indexOf("=");
		shopper.jar.set(c.slice(0, i), c.slice(i + 1));
	}
	const page = await shopper.req(`${WP}/wp-admin/admin.php?page=cawp&tab=status`);
	const html = page.text;
	const form = /<form[^>]*action="([^"]*admin-post\.php[^"]*)"[^>]*>([\s\S]*?)<\/form>/g;
	for (let m = form.exec(html); m; m = form.exec(html)) {
		const inner = m[2];
		if ((/name="action"\s+value="([^"]*)"/.exec(inner) ?? [])[1] !== action) continue;
		const fields = {};
		for (const f of inner.matchAll(/<input[^>]*name="([^"]+)"[^>]*value="([^"]*)"/g)) fields[f[1]] = f[2];
		assert.ok(fields._wpnonce, `${action} form carries a nonce`);
		const r = await shopper.req(m[1].replace(/&amp;/g, "&"), { method: "POST", form: fields });
		const where = [r.url, ...r.redirects].join(" ");
		return { ok: r.status < 400, where, detail: `POST ${action}: ${r.status} ${where}` };
	}
	assert.fail(`no ${action} form on the Status tab`);
}

/** A failed row (400 invalid_body) is put back by "Retry failed" on the Status tab and sent on the next run. */
export async function retryFailedButton() {
	await fetch(`${MOCK}/__mock/faults`, { method: "POST", body: JSON.stringify({ route: "events", responses: [{ status: 400, body: { ok: false, error: "invalid_body", message: "test" } }] }) });
	const placed = await placeOrder({ via: "classic" });
	await runQueue();
	const rows = await outboxRows(placed.orderId);
	if (rows) assert.ok(rows.some((r) => /sale/.test(String(r.op)) && /fail/.test(String(r.state))), `the sale row failed: ${JSON.stringify(rows)}`);
	assert.equal((await engineView(placed.orderId)).orders.length, 0, "nothing stored by the refused call");
	const r = await queueButtonAsAdmin("cawp_retry_failed");
	assert.ok(r.ok, r.detail);
	assert.match(r.where, /cawp_queue=retried_[1-9]/, "the Status tab reports the rows put back");
	await runQueue({ force: true });
	await runQueueLater();
	const v = await engineView(placed.orderId);
	assert.equal(v.orders.length, 1, "sent after Retry failed");
	return v;
}

/** invalid_sid: the session id is removed and the purchase sent again in the same run. */
export async function invalidSid() {
	const sid = randomSid();
	const placed = await placeOrder({ via: "classic", sid, seed: false });
	await runQueue();
	const v = await engineView(placed.orderId);
	assert.equal(v.orders.length, 1, "stored after the resend");
	assert.equal(v.orders[0].sid, null, "stored without a session");
	const withSid = v.purchases.filter((p) => p.sid === sid);
	const without = v.purchases.filter((p) => p.sid === undefined);
	assert.ok(withSid.length >= 1 && without.length === 1, "first with the rejected session id, then once without");
	return v;
}

/** unknown_order on a refund is final: no retry. */
export async function unknownOrderFinal() {
	const placed = await placeOrder({ via: "classic" });
	await runQueue();
	await mock.reset(true);
	await orderAction(placed.orderId, "refund", { amount: "2.00" });
	await runQueue();
	const first = (await engineView(placed.orderId)).refunds.length;
	assert.equal(first, 1, "refund sent once");
	await runQueueLater();
	await runQueueLater();
	assert.equal((await engineView(placed.orderId)).refunds.length, 1, "unknown_order is final, not retried");
}

/** Opt-out flag through the sync call: reported without session by default; skipped with the setting on. */
export async function objection({ skip = false } = {}) {
	if (skip) await fixture("settings", { settings: { skip_objected: true } });
	try {
		const placed = await placeOrder({ via: "classic", objection: true });
		assert.equal(placed.sync.sent, true, "objection sent through the sync call");
		await runQueue();
		await runQueueLater();
		const v = await engineView(placed.orderId);
		if (skip) {
			assert.equal(v.purchases.length, 0, "skip objected: not reported at all");
		} else {
			// The amount only, as the setting help, the readme and the suggested privacy policy say: no session, no
			// path, no properties, no line items and no checkout steps.
			const o = await order(placed.orderId);
			assert.equal(v.orders.length, 1, "one engine order");
			assert.equal(v.purchases.length, 1, "one purchase");
			const p = v.purchases[0];
			assert.deepEqual(Object.keys(p).filter((k) => !["call", "status", "fault"].includes(k)).sort(), ["cur", "name", "oid", "ts", "val"], `exactly amount, currency, reference and time: ${JSON.stringify(p)}`);
			assert.equal(p.name, "purchase");
			assert.equal(p.val, o.total, "the order total");
			assert.equal(p.cur, o.currency);
			assert.match(p.oid, /^\d+\.[0-9a-f]{10}$/);
			assert.equal(v.related.length, 0, "no purchase_item events and no checkout steps for an objecting shopper");
			assert.equal(v.orders[0].val, o.total, "engine stored the amount");
		}
		return v;
	} finally {
		if (skip) await fixture("settings", { settings: { skip_objected: false } });
	}
}

/**
 * The objection is kept on the order (`_cawp_objected`): a sale row written after the placement row is gone (skipped
 * after 7 days held, deleted 30 days later), and the renewal of a subscription bought with the order, carry the
 * amount only by default and are left out with "Do not report orders of visitors who objected". The flag stays out of
 * WooCommerce REST answers.
 */
export async function objectionKeptOnOrder({ skip = false } = {}) {
	const amountOnly = (p, what) => assert.deepEqual(Object.keys(p).filter((k) => !["call", "status", "fault"].includes(k)).sort(), ["cur", "name", "oid", "ts", "val"], `${what}: amount, currency, reference and time only: ${JSON.stringify(p)}`);
	if (skip) await fixture("settings", { settings: { skip_objected: true } });
	await fixture("subs_stubs", { on: true });
	try {
		const placed = await placeOrder({ via: "classic", objection: true });
		assert.equal(placed.sync.sent, true, "objection sent through the sync call");
		assert.equal((await order(placed.orderId)).cawp_meta._cawp_objected, "1", "the objection is stored on the order");
		assert.equal((await engineView(placed.orderId)).purchases.length, 0, "nothing sent before the queue runs");
		const forgot = await orderAction(placed.orderId, "forget_rows");
		assert.ok(forgot.deleted >= 1, `the placement row is gone: ${JSON.stringify(forgot)}`);
		await orderAction(placed.orderId, "rehook");
		await runQueue();
		await runQueueLater();
		const v = await engineView(placed.orderId);

		// A stand-in subscription bought with that order (pending admin order, never reported) and its renewal.
		const sub = await fixture("create_order", { created_via: "admin", status: "pending", parent_id: placed.orderId });
		assert.ok(sub.id, `stand-in subscription: ${JSON.stringify(sub)}`);
		const renewal = await fixture("create_order", { created_via: "subscription", renewal_of: sub.id });
		await runQueue();
		await runQueueLater();
		const r = await engineView(renewal.id);
		assert.equal((await engineView(sub.id)).purchases.length, 0, "the stand-in subscription is not an order report");

		if (skip) {
			assert.equal(v.purchases.length, 0, "skip objected: the later sale row is not reported");
			assert.equal(r.purchases.length, 0, "skip objected: the renewal is not reported");
			return { v, r };
		}
		assert.equal(v.purchases.length, 1, "the later sale row is reported once");
		amountOnly(v.purchases[0], "later sale row");
		assert.equal(v.related.length, 0, "no purchase_item events for the later sale row");
		assert.equal(r.purchases.length, 1, "the renewal is reported once");
		amountOnly(r.purchases[0], "renewal");
		assert.equal(r.related.length, 0, "no purchase_item events for the renewal");
		assert.equal(r.purchases[0].val, (await order(renewal.id)).total, "the renewal total");

		// Control: the renewal of a subscription bought without an objection carries its properties.
		const plain = await placeOrder({ via: "classic" });
		const sub2 = await fixture("create_order", { created_via: "admin", status: "pending", parent_id: plain.orderId });
		const renewal2 = await fixture("create_order", { created_via: "subscription", renewal_of: sub2.id });
		await runQueue();
		const r2 = await engineView(renewal2.id);
		assert.equal(r2.purchases.length, 1, "control renewal reported");
		assert.equal(r2.purchases[0].p?.type, "renewal", `control renewal carries its properties: ${JSON.stringify(r2.purchases[0])}`);

		// The flag stays out of WooCommerce REST order answers.
		const cookies = await login(ADMIN);
		const dash = await adminRequest(cookies, "/wp-admin/index.php");
		const nonce = /createNonceMiddleware\(\s*"([0-9a-f]+)"\s*\)/.exec(dash.text);
		assert.ok(nonce, "REST nonce on the dashboard");
		const res = await fetch(`${WP}/?rest_route=/wc/v3/orders/${placed.orderId}`, { headers: { cookie: cookies, "x-wp-nonce": nonce[1] }, signal: AbortSignal.timeout(300_000) });
		const text = await res.text();
		assert.equal(res.status, 200, `REST order answer: ${text.slice(0, 200)}`);
		const body = JSON.parse(text);
		assert.ok(Array.isArray(body.meta_data), "the answer lists order meta");
		assert.equal(body.meta_data.filter((m) => String(m.key).startsWith("_cawp")).length, 0, `no _cawp meta in meta_data: ${JSON.stringify(body.meta_data.map((m) => m.key))}`);
		return { v, r };
	} finally {
		await fixture("subs_stubs", { on: false });
		if (skip) await fixture("settings", { settings: { skip_objected: false } });
	}
}

/** Sec-GPC on the order request without a reported flag counts as an objection. */
export async function gpcWithoutSync() {
	await fixture("settings", { settings: { skip_objected: true } });
	try {
		const gpc = await placeOrder({ via: "store-api", checkoutHeaders: { "sec-gpc": "1" } });
		const plain = await placeOrder({ via: "store-api" });
		await runQueue();
		await runQueueLater();
		assert.equal((await engineView(gpc.orderId)).purchases.length, 0, "Sec-GPC: objection, skipped with the setting on");
		assert.equal((await engineView(plain.orderId)).purchases.length, 1, "without Sec-GPC: reported (control)");
	} finally {
		await fixture("settings", { settings: { skip_objected: false } });
	}
}

/**
 * A redirect from the keyed endpoint is never followed: the key must not reach another URL. The order lane treats
 * a redirect as a configuration problem (queue paused, rows kept), so nothing is lost either.
 */
export async function redirectNotFollowed() {
	await fetch(`${MOCK}/__mock/faults`, { method: "POST", body: JSON.stringify({ route: "events", responses: [{ status: 307, headers: { location: `${MOCK}/elsewhere/agent/v1/events` } }] }) });
	const placed = await placeOrder({ via: "classic" });
	await runQueue();
	const log = await mock.log();
	assert.equal(log.filter((e) => e.path.startsWith("/elsewhere")).length, 0, "redirect not followed");
	assert.equal((await engineView(placed.orderId)).orders.length, 0, "nothing stored");
	const rows = await outboxRows(placed.orderId);
	if (rows) assert.ok(rows.some((r) => /sale/.test(String(r.op)) && !/fail|skip|sent/.test(String(r.state))), "the sale row is kept for later");
}

/** Malformed session ids from the sync call are never used. */
export async function malformedSessionId() {
	const bad = ["ABCDEFGHIJ0123456789", "abcdefghij012345678", "abcdefghij-123456789"];
	const ids = [];
	for (const b of bad) {
		const placed = await placeOrder({ via: "classic", sid: b, seed: false });
		ids.push(placed.orderId);
	}
	await runQueue();
	await runQueueLater();
	const calls = await keyedCalls();
	for (const b of bad) assert.ok(!calls.some((c) => c.body.includes(b)), `malformed session id ${b} never sent`);
	for (const id of ids) assert.equal((await engineView(id)).orders.length, 1, "the order itself is reported");
}

export const SCENARIOS = {
	checkoutWithSession,
	checkoutWithoutSession,
	onHoldThenCancel,
	failTransitions,
	partialRefunds,
	fullRefundByStatus,
	trashUntrashDelete,
	valueCorrection,
	excludedSources,
	excludedRole,
	renewal,
	zeroAndCurrency,
	dedupe,
	retry429,
	retry5xx,
	pauseAndResume,
	invalidSid,
	unknownOrderFinal,
	objection,
	objectionKeptOnOrder,
	gpcWithoutSync,
	redirectNotFollowed,
	malformedSessionId,
};

export { oidOf };

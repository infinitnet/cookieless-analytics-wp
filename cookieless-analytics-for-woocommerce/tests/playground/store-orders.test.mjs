// Orders through the keyed endpoint (plan 4.6, 4.7, 8 layer 2), run once per order storage mode: legacy posts,
// HPOS with compatibility mode, HPOS only. A fresh Playground shop may start in any mode, so each run sets its
// mode explicitly and reads it back before the first order.
//
// Every check drives real WooCommerce (classic checkout, Store API checkout, admin style status changes and
// refunds), runs the plugin's Action Scheduler queue, and asserts what reached the mock engine over real HTTP.
// Checks that need unmerged code report as pending with the lane and branch (probe of the running plugin).
//
// CAWP_STORAGE_MODES=posts,hpos-sync,hpos (default all three) limits the modes for a quick run.
import assert from "node:assert/strict";
import { after, before, describe, test } from "node:test";
import { mock, requireRunner } from "../../../tools/lib/site.mjs";
import { configureStore, fixture, missing, needs, setStorage } from "../../../tools/lib/store-flows.mjs";
import * as S from "../../../tools/lib/store-scenarios.mjs";

requireRunner();
const MODES = (process.env.CAWP_STORAGE_MODES || "posts,hpos-sync,hpos").split(",").filter(Boolean);
const noWc = await missing("woocommerce");

const CASES = [
	["classic checkout with a session id: purchase, items, checkout steps, session never in order meta", ["orders", "sync"], () => S.checkoutWithSession("classic")],
	["Checkout block (Store API) with a session id", ["orders", "sync"], () => S.checkoutWithSession("store-api")],
	["guest order without a sync call: purchase without session, no checkout steps", ["orders"], () => S.checkoutWithoutSession("classic")],
	["on-hold (bank transfer) counts when placed; cancel voids it once", ["orders"], S.onHoldThenCancel],
	["pending and failed never reported; reported then failed voids once", ["orders"], S.failTransitions],
	["two partial refunds from the admin side, each once, never with the purchase", ["orders"], S.partialRefunds],
	["refund by status change to refunded: one refund of the full amount, no void", ["orders"], S.fullRefundByStatus],
	["trash voids, untrash keeps one engine order, delete voids", ["orders"], S.trashUntrashDelete],
	["legacy wp-admin screens: Move to Trash voids, Restore reports again, Delete Permanently voids", ["orders"], S.legacyAdminTrashRestoreDelete, ["posts"]],
	["the reported state stays out of WooCommerce REST order answers", ["orders"], S.restHidesReportedState],
	["value correction inside the 6 day window, none after it", ["orders"], S.valueCorrection],
	["admin and REST orders left out by default, included by the setting", ["orders"], S.excludedSources],
	["excluded role (editor) not reported", ["orders"], S.excludedRole],
	["renewal through Subscriptions stubs: type renewal, no session, once", ["orders", "subscriptions"], S.renewal],
	["zero value order and a currency the engine does not list", ["orders"], S.zeroAndCurrency],
	["dedupe: hooks fired twice, queue run twice, thank-you page loaded three times", ["orders"], S.dedupe],
	["429 with Retry-After: not an attempt, sent after the wait", ["orders"], S.retry429],
	["503 then retry: one engine order, items not repeated", ["orders", "sync"], () => S.retry5xx({ fault: { status: 503 } })],
	["lost answer (stored, then 503): idempotent retry, engine replaces, items not repeated", ["orders", "sync"], () => S.retry5xx({ fault: { status: 503 }, lost: true })],
	["network error (hang up) then retry", ["orders", "sync"], () => S.retry5xx({ fault: { hangup: true } })],
	["invalid_sid: resent without the session id in the same run", ["orders", "sync"], S.invalidSid],
	["unknown_order on a refund is final", ["orders"], S.unknownOrderFinal],
	["opt-out flag: purchase without session or path by default", ["orders", "sync"], () => S.objection({ skip: false })],
	["opt-out flag with \"Do not report orders of visitors who objected\": skipped", ["orders", "sync"], () => S.objection({ skip: true })],
	["opt-out flag kept on the order: a later sale row and a subscription renewal carry the amount only", ["orders", "sync", "subscriptions"], () => S.objectionKeptOnOrder({ skip: false })],
	["opt-out flag kept on the order with \"Do not report orders of visitors who objected\": later row and renewal left out", ["orders", "sync", "subscriptions"], () => S.objectionKeptOnOrder({ skip: true })],
	["Sec-GPC on the order request without a reported flag counts as an objection", ["orders"], S.gpcWithoutSync],
	["a redirect from the keyed endpoint is never followed", ["orders"], S.redirectNotFollowed],
	["malformed session ids from the sync call are never sent", ["orders", "sync"], S.malformedSessionId],
	["404 pauses the queue and keeps the rows; Send test resumes it", ["orders", "send_test"], () => S.pauseAndResume({ sendTest: true })],
	["a paused queue repeats the key check an hour later and resumes on its own", ["orders", "send_test"], S.pauseThenAutomaticResume],
	["a failed row is put back by Retry failed on the Status tab", ["orders", "send_test"], S.retryFailedButton],
];

for (const mode of MODES) {
	describe(`orders, ${mode} order storage`, { skip: noWc ? `PENDING: ${noWc}` : false }, () => {
		before(async () => {
			await fixture("mutation", { ids: [] });
			await fixture("clock", { offset: 0 });
			await fixture("subs_stubs", { on: false });
			await setStorage(mode);
			if (!(await missing("orders"))) await configureStore();
		});
		after(async () => {
			await mock.config({ clockOffset: 0 });
		});

		test(`storage mode ${mode} is active (read back from WooCommerce)`, async () => {
			const st = await fixture("storage_state");
			assert.equal(st.mode, mode);
		});

		for (const [name, parts, run, modes] of CASES) {
			if (modes && !modes.includes(mode)) continue;
			test(name, async (t) => {
				if (await needs(t, ...parts)) return;
				// Each check starts from an empty order history and outbox, so rows of an earlier check cannot be sent
				// during this one.
				await fixture("wipe_orders");
				await mock.reset(true);
				await run();
			});
		}
	});
}

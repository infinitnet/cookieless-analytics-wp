// Assertions shared by the store browser suites: page events at the mock engine, their sessions, and the keyed
// purchase whose session id the engine saw from a real page.
import assert from "node:assert/strict";
import { mock, WP } from "../../tools/lib/site.mjs";

/** Page views and events the engine script posted, from the mock's stored hits. */
export async function pageHits() {
	const st = await mock.state();
	return { pv: st.hits.filter((h) => h.t === "pv"), ev: st.hits.filter((h) => h.t === "ev"), state: st };
}

/** Events by name with their props. */
export function byName(ev, name) {
	return ev.filter((e) => e.name === name);
}

/**
 * Every store event belongs to a page view of the same browser: its session id is the session id of a page view
 * the engine stored. With the hit id present, it must be that page's hit.
 */
export function assertEventsOnPageViews(pv, ev) {
	const sids = new Set(pv.map((h) => h.sid));
	const hits = new Map(pv.map((h) => [h.h, h]));
	for (const e of ev) {
		assert.ok(e.sid && sids.has(e.sid), `event ${e.name} carries a session id of a stored page view (${e.sid})`);
		if (e.h && hits.has(e.h)) assert.equal(hits.get(e.h).sid, e.sid, `event ${e.name} has its page's session`);
		assert.equal(e.val, null, `no value on the page event ${e.name}`);
	}
}

/** Collects the bodies of the plugin's sync calls a page makes. */
export function watchSync(page) {
	const bodies = [];
	page.on("request", (r) => {
		if (r.url().includes("wc-ajax=cawp_sync")) bodies.push(r.postData() ?? "");
	});
	return bodies;
}

/** Context options for a browser that sends a privacy signal (header and navigator property). */
export async function gpcContext(b) {
	const ctx = await b.context({ extraHTTPHeaders: { "Sec-GPC": "1" } });
	await ctx.addInitScript(() => Object.defineProperty(Navigator.prototype, "globalPrivacyControl", { get: () => true, configurable: true }));
	return ctx;
}

export async function themeCookie(ctx, theme) {
	if (theme) await ctx.addCookies([{ name: "cawp_test_theme", value: theme, url: WP }]);
}

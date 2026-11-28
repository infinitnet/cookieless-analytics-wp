// Helpers for the suites that tools/run-tests.mjs starts: the Playground site, its test endpoints, the mock
// engine's control API and the pending rule.
//
// Environment set by the runner: CAWP_WP_URL, CAWP_MOCK_URL, CAWP_TEST_TOKEN, CAWP_OUT, CAWP_STRICT.
import assert from "node:assert/strict";
import { sleep, waitFor } from "./host.mjs";

export const WP = process.env.CAWP_WP_URL ?? "";
export const MOCK = process.env.CAWP_MOCK_URL ?? "";
export const TOKEN = process.env.CAWP_TEST_TOKEN ?? "";
export const STRICT = process.env.CAWP_STRICT === "1";
export const OUT = process.env.CAWP_OUT ?? "";
export const SHORTCODE = "cookieless_analytics_optout";
export const FORBIDDEN_PUBLIC_WORDS = ["analytics", "track", "tracker", "tracking", "pixel", "telemetry", "collect", "stats", "beacon"];
export const PLUGIN_DIR_PATH = "/wp-content/plugins/cookieless-analytics-for-woocommerce/";
export const PENDING_LANE_A = "needs lane A (milestone 3: src/Frontend/, assets/blocks/), not merged yet";
export const PENDING_LANE_B = "needs lane B (milestone 4: src/Admin/, assets/admin/), not merged yet";
export const ADMIN = { user: "admin", pass: "password" };
export const SUBSCRIBER = { user: "cawp_subscriber", pass: "cawp-test-password" };

/** Fails when the runner did not set the environment, instead of testing nothing. */
export function requireRunner() {
	assert.ok(WP && MOCK && TOKEN, "run the suites through tools/run-tests.mjs (CAWP_WP_URL, CAWP_MOCK_URL, CAWP_TEST_TOKEN)");
}

/**
 * Marks a test as pending with its reason. With CAWP_STRICT=1 (after the lanes merged) a pending test fails.
 * Returns true so a test can `if (pending(t, ...)) return;`.
 */
export function pending(t, reason) {
	if (STRICT) assert.fail(`pending in strict mode: ${reason}`);
	t.todo(`PENDING: ${reason}`);
	return true;
}

async function call(path, init = {}) {
	const r = await fetch(WP + path, { ...init, headers: { "x-cawp-test": TOKEN, ...(init.headers ?? {}) }, signal: AbortSignal.timeout(300_000) });
	const text = await r.text();
	let data;
	try {
		data = JSON.parse(text);
	} catch {
		throw new Error(`test endpoint ${path} answered ${r.status} without JSON: ${text.slice(0, 400)}`);
	}
	if (r.status !== 200) throw new Error(`test endpoint ${path} answered ${r.status}: ${text.slice(0, 400)}`);
	return data;
}

export const probe = () => call("/?cawp_test=probe");
export const fixture = (name, args = {}) => call(`/?cawp_test=fixture&name=${name}`, { method: "POST", body: JSON.stringify(args) });
/** Runs a PHP suite; `admin: true` runs it through admin-post.php, after `admin_init`. */
export const suite = (name, { admin = false } = {}) => call(admin ? `/wp-admin/admin-post.php?action=cawp_test&cawp_test=suite&name=${name}` : `/?cawp_test=suite&name=${name}`);
export const option = async (name) => (await fixture("option", { option: name })).value;

export const mock = {
	async reset(keepConfig = false) {
		await fetch(`${MOCK}/__mock/reset`, { method: "POST", body: JSON.stringify({ keepConfig }) });
	},
	async config(c) {
		const r = await fetch(`${MOCK}/__mock/config`, { method: "POST", body: JSON.stringify(c) });
		return r.json();
	},
	async log(path) {
		return (await fetch(`${MOCK}/__mock/log${path ? `?path=${encodeURIComponent(path)}` : ""}`)).json();
	},
	async state() {
		return (await fetch(`${MOCK}/__mock/state`)).json();
	},
	/** Page hits stored by the event route. */
	async hits() {
		return (await this.state()).hits;
	},
	waitFor(pred, timeout = 45000) {
		return waitFor(async () => pred(await this.state()), { timeout, interval: 500 });
	},
};

/** GET a site page as HTML, with optional cookies. */
export async function page(path, { cookies = "", theme = "" } = {}) {
	const jar = [cookies, theme ? `cawp_test_theme=${theme}` : ""].filter(Boolean).join("; ");
	const r = await fetch(WP + path, { headers: jar ? { cookie: jar } : {}, redirect: "follow", signal: AbortSignal.timeout(300_000) });
	return { status: r.status, html: await r.text(), headers: r.headers };
}

/** Logs a user in through wp-login.php and returns the cookie header for later requests. */
export async function login({ user, pass }) {
	const body = new URLSearchParams({ log: user, pwd: pass, "wp-submit": "Log In", testcookie: "1", redirect_to: `${WP}/wp-admin/` });
	const r = await fetch(`${WP}/wp-login.php`, {
		method: "POST",
		body,
		redirect: "manual",
		headers: { cookie: "wordpress_test_cookie=WP%20Cookie%20check", "content-type": "application/x-www-form-urlencoded" },
		signal: AbortSignal.timeout(300_000),
	});
	await r.arrayBuffer();
	const set = r.headers.getSetCookie().map((c) => c.split(";")[0]);
	assert.ok(set.some((c) => c.startsWith("wordpress_logged_in_")), `login as ${user} failed (status ${r.status})`);
	return set.join("; ");
}

/** Attributes of every tag `name` in an HTML text, with the tag's offset. */
export function tags(html, name) {
	const out = [];
	const re = new RegExp(`<${name}\\b([^>]*)>`, "gi");
	for (let m = re.exec(html); m; m = re.exec(html)) {
		const attrs = {};
		const ar = /([^\s=/]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?/g;
		for (let a = ar.exec(m[1]); a; a = ar.exec(m[1])) attrs[a[1].toLowerCase()] = a[2] ?? a[3] ?? a[4] ?? "";
		out.push({ attrs, at: m.index, raw: m[0] });
	}
	return out;
}

/** The engine script tags of a page: an external script whose src is the script path with `?k=`. */
export function engineTags(html, scriptPath = "/_/e.js") {
	return tags(html, "script").filter((s) => {
		const src = (s.attrs.src ?? "").replace(/&amp;/g, "&");
		return src.includes(`${scriptPath}?`) && /[?&]k=/.test(src);
	});
}

export const neutral = (value) => FORBIDDEN_PUBLIC_WORDS.filter((w) => String(value).toLowerCase().includes(w));

export { sleep, waitFor };

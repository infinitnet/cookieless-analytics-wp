// Settings page in a real browser (plan 4.2, 4.8, 8 layer 2 settings): capability, nonce, save, "Test connection"
// against the mock engine's discovery (with and without the proxy capability) and against the mock's proxy/check,
// and secrets never shown. Written against the plan's control names; pending while the settings page is missing.
// Selectors that the plan does not fix live in lib/admin-ui.mjs.
import assert from "node:assert/strict";
import { after, before, describe, test } from "node:test";
import { mock, option, PENDING_LANE_B, pending, probe, requireRunner, WP } from "../tools/lib/site.mjs";
import { adminLogin, checkConnection, fill, findSettingsPage, gotoTab, save, tagSourceChoices, testConnection } from "./lib/admin-ui.mjs";
import { TEST_API_KEY, TEST_PROXY_SECRET, TEST_SITE_KEY } from "../tools/mock-engine/mock-engine.mjs";
import { launch, NAV } from "./lib/browser.mjs";

requireRunner();
const info = await probe();
const KEY = TEST_SITE_KEY;
const SECRET = TEST_PROXY_SECRET;
const API_KEY = TEST_API_KEY;
let b;
let ctx;
let page;
let settingsUrl = "";
let missing = info.features.admin ? "" : `${PENDING_LANE_B} (Admin\\Boot missing)`;

before(async () => {
	await mock.config({ namespace: "__ec", proxy: true });
	b = await launch();
	ctx = await b.context();
	page = await ctx.newPage();
	await adminLogin(page);
	if (!missing) {
		settingsUrl = await findSettingsPage(page);
		if (!settingsUrl) missing = `${PENDING_LANE_B} (no settings page under Settings)`;
	}
});
after(() => b?.close());

describe("settings page", () => {
	test("save engine URL and client site key", async (t) => {
		if (missing) return void pending(t, missing);
		await page.goto(settingsUrl, NAV);
		await gotoTab(page, "Connection");
		await fill(page, "engine_url", /engine url/i, process.env.CAWP_MOCK_URL);
		await fill(page, "site_key", /site key/i, KEY);
		await save(page);
		const stored = await option("cawp_settings");
		assert.equal(stored.engine_url, process.env.CAWP_MOCK_URL);
		assert.equal(stored.site_key, KEY);
		await page.goto(settingsUrl, NAV);
		await gotoTab(page, "Connection");
		assert.equal(await page.locator('[name$="[engine_url]"]').first().inputValue(), process.env.CAWP_MOCK_URL);
	});

	test("Test connection reads discovery from the mock and shows the values", async (t) => {
		if (missing) return void pending(t, missing);
		await mock.reset(true);
		await page.goto(settingsUrl, NAV);
		await checkConnection(page);
		const calls = (await mock.log()).filter((e) => e.route === "contract");
		assert.ok(calls.length >= 1, "discovery requested from the engine");
		assert.match(calls.at(-1).headers["user-agent"] ?? "", /^CookielessAnalyticsWP\//);
		const text = await page.locator("#wpbody-content").innerText();
		for (const v of ["/_/e", "/_/e.js", "__ec"]) assert.ok(text.includes(v), `page shows ${v}`);
	});

	test("proxy choice only when discovery reports the capability", async (t) => {
		if (missing) return void pending(t, missing);
		await mock.config({ proxy: false });
		try {
			await page.goto(settingsUrl, NAV);
			await checkConnection(page);
			assert.ok(!(await tagSourceChoices(page)).includes("proxy"), "no proxy choice without the capability");
		} finally {
			await mock.config({ proxy: true });
		}
		await page.goto(settingsUrl, NAV);
		await checkConnection(page);
		assert.ok((await tagSourceChoices(page)).includes("proxy"), "proxy choice with the capability");
	});

	test("Test connection: the right secret passes, a wrong one fails, the secret is never shown", async (t) => {
		if (missing) return void pending(t, missing);
		await mock.reset(true);
		await page.goto(settingsUrl, NAV);
		await checkConnection(page);
		const right = await testConnection(page, SECRET);
		const checks = (await mock.log()).filter((e) => e.route === "proxy-check");
		assert.ok(checks.length >= 1, "proxy/check requested");
		assert.equal(checks.at(-1).headers["x-ec-proxy-key"], SECRET, "secret sent in X-EC-Proxy-Key");
		assert.equal(new URLSearchParams(checks.at(-1).query).get("k"), KEY);
		assert.equal(checks.at(-1).status, 200);
		assert.equal(right.ok, true, `page reports success: ${right.text}`);
		assert.ok(!(await page.content()).includes(SECRET), "secret not in the page");

		const wrong = await testConnection(page, "W".repeat(43));
		assert.equal((await mock.log()).filter((e) => e.route === "proxy-check").at(-1).status, 403);
		assert.equal(wrong.ok, false, `page reports failure: ${wrong.text}`);
		assert.ok(!(await page.content()).includes("W".repeat(43)), "wrong secret not echoed");
	});

	test("Test connection right after the secret was created: retried until the engine applies it", async (t) => {
		if (missing) return void pending(t, missing);
		// Engine 1.4.0: a new secret applies on every isolate within 60 seconds, so proxy/check can answer 403 first.
		const fresh = "Fr3shProxySecretForTestsOnly_abcdefghijklmn";
		const sites = (await mock.config({})).sites.map((s) => (s.key === KEY ? { ...s, proxySecret: fresh } : s));
		await mock.config({ proxySecretActivationSeconds: 20, sites });
		try {
			await mock.reset(true);
			await page.goto(settingsUrl, NAV);
			await checkConnection(page);
			const result = await testConnection(page, fresh);
			const statuses = (await mock.log()).filter((e) => e.route === "proxy-check").map((e) => e.status);
			assert.ok(statuses.includes(403) && statuses.at(-1) === 200, `proxy/check answers: ${statuses.join(", ")}`);
			assert.equal(result.ok, true, `page reports success: ${result.text}`);
		} finally {
			await mock.config({ proxySecretActivationSeconds: 0, sites: sites.map((s) => (s.key === KEY ? { ...s, proxySecret: SECRET } : s)) });
		}
	});

	test("API key: only the 8 character prefix is shown", async (t) => {
		if (missing) return void pending(t, missing);
		await page.goto(settingsUrl, NAV);
		await gotoTab(page, "Connection");
		await fill(page, "api_key", /api key/i, API_KEY);
		await save(page);
		const html = await page.content();
		assert.ok(!html.includes(API_KEY.slice(9)), "secret part not in the page");
		assert.ok(html.includes("testkey1"), "prefix shown");
		await page.goto(settingsUrl, NAV);
		assert.ok(!(await page.content()).includes(API_KEY.slice(9)), "secret part not in the page after reload");
	});

	test("a subscriber cannot open the page", async (t) => {
		if (missing) return void pending(t, missing);
		const sub = await b.context();
		try {
			const p = await sub.newPage();
			await adminLogin(p, { user: "cawp_subscriber", pass: "cawp-test-password" });
			const r = await p.goto(settingsUrl, NAV);
			const body = await p.content();
			assert.ok(r.status() === 403 || /not allowed/i.test(body), `status ${r.status()}`);
			assert.ok(!(await p.locator('[name$="[engine_url]"]').count()), "no settings form");
		} finally {
			await sub.close();
		}
	});

	test("a save without the nonce changes nothing", async (t) => {
		if (missing) return void pending(t, missing);
		await page.goto(settingsUrl, NAV);
		const group = (await page.locator('form input[name="option_page"]').first().getAttribute("value")) ?? "cawp_settings";
		const before = await option("cawp_settings");
		const r = await page.request.post(`${WP}/wp-admin/options.php`, {
			form: { option_page: group, action: "update", "cawp_settings[site_key]": "zzzzzzzzzzzzzzzzzzzz" },
			maxRedirects: 0,
		});
		assert.ok(r.status() >= 400 || /expired|not allowed/i.test(await r.text()), `status ${r.status()}`);
		assert.deepEqual(await option("cawp_settings"), before);
	});
});

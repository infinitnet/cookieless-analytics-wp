// WordPress proxy in a real browser (milestone 11): the engine script runs from the site's own origin, the page view
// and the engagement update go to the site's event path and reach the mock engine through WordPress with the
// visitor address taken from a simulated trusted reverse proxy. The browser never talks to the engine origin.
import assert from "node:assert/strict";
import { after, before, describe, test } from "node:test";
import { TEST_PROXY_SECRET, TEST_SITE_KEY } from "../tools/mock-engine/mock-engine.mjs";
import { fixture, MOCK, mock, requireRunner, TOKEN, WP } from "../tools/lib/site.mjs";
import { launch, NAV, scriptView } from "./lib/browser.mjs";

requireRunner();
const SITE = { id: "shop", key: TEST_SITE_KEY, hosts: ["shop.example.com", "127.0.0.1", "localhost"], proxySecret: TEST_PROXY_SECRET, paused: false, linked: false };
const VISITOR = "203.0.113.77";
let b;
let real = "";

const proxyState = async (what = "state") => (await fetch(`${WP}/?cawp_test_proxy=${what}`, { headers: { "x-cawp-test": TOKEN } })).json();

before(async () => {
	await mock.reset();
	await mock.config({ proxy: true, namespace: "__ec", sites: [SITE] });
	real = (await proxyState("reset")).real_remote;
	assert.ok(real, "Playground reports its connection address");
	// The browser's requests come from Playground's own address, which plays the trusted reverse proxy here; the
	// reverse proxy states the visitor in X-Forwarded-For (added to every browser request below).
	const out = await fixture("configure", {
		settings: { tag_source: "proxy", proxy_ip_header: "x-forwarded-for", proxy_trusted_ranges: `${real}/${real.includes(":") ? 128 : 32}` },
		proxy_secret: TEST_PROXY_SECRET,
		proxy_check: true,
	});
	assert.equal(out.effective_tag_source, "proxy", JSON.stringify(out).slice(0, 300));
	b = await launch();
});
after(async () => {
	await b?.close();
	await proxyState("reset");
	await fixture("reset");
});

describe("proxy mode in Chrome", () => {
	test("script from the site, page view and engagement through WordPress, nothing sent to the engine origin", async () => {
		const ctx = await b.context({ extraHTTPHeaders: { "x-forwarded-for": `198.51.100.250, ${VISITOR}` } });
		const page = await ctx.newPage();
		const requests = [];
		page.on("request", (r) => requests.push({ url: r.url(), method: r.method() }));
		try {
			const before = (await mock.state()).hits.length;
			await page.goto(`${WP}/`, NAV);
			const s = await mock.waitFor((st) => st.hits.slice(before).some((h) => h.t === "pv" && h.u === "/") && st, 60000);
			assert.ok(s, "no page view reached the mock engine through the proxy");
			const view = await scriptView(page);
			assert.equal(view.webdriver, false);
			assert.ok(view.api, "window API of the engine script");
			const pv = s.hits.slice(before).find((h) => h.t === "pv" && h.u === "/");
			assert.equal(pv.proxied, true, "recorded as a proxied post");
			assert.equal(pv.ip, VISITOR, "visitor address from the trusted proxy header, right-most untrusted entry");
			assert.equal(pv.k, TEST_SITE_KEY);
			assert.equal(pv.sid, view.sid, "session of the page's window API");
			assert.equal(pv.origin, `https://${new URL(WP).host}`, "fixed https origin of the site");
			assert.equal(pv.ua, b.userAgent, "the browser's user agent reached the engine");

			const script = requests.find((r) => /cawp\/v1\/s/.test(decodeURIComponent(r.url)));
			assert.ok(script, `script requested from the site: ${requests.map((r) => r.url).join(" ")}`);
			assert.equal(new URL(script.url).origin, new URL(WP).origin);
			assert.ok(requests.some((r) => r.method === "POST" && new URL(r.url).origin === new URL(WP).origin && new URL(r.url).pathname === "/_/e"), "the page script posted to the site's origin root");
			assert.deepEqual(requests.filter((r) => r.url.startsWith(MOCK)), [], "the browser never contacted the engine origin");

			// Engagement: hiding the page sends its running totals by beacon (visibilitychange). The page stays open,
			// so the beacon carries the context's extra headers (the simulated reverse proxy's X-Forwarded-For); a
			// beacon sent while the page unloads may leave without them.
			const hitsBefore = (await mock.state()).hits.length;
			await page.mouse.move(200, 200);
			await page.mouse.wheel(0, 200);
			await page.waitForTimeout(1500);
			await page.evaluate(() => {
				Object.defineProperty(document, "hidden", { configurable: true, get: () => true });
				Object.defineProperty(document, "visibilityState", { configurable: true, get: () => "hidden" });
				document.dispatchEvent(new Event("visibilitychange"));
			});
			const en = await mock.waitFor((st) => st.hits.slice(hitsBefore).find((h) => h.t === "en"), 30000).catch(() => null);
			if (!en) console.log(`no engagement update; proxy state: ${JSON.stringify((await proxyState()).state.note)}; requests: ${requests.map((r) => `${r.method} ${r.url}`).join(" ")}`);
			assert.ok(en, "engagement update forwarded");
			assert.equal(en.proxied, true);
			assert.equal(en.ip, VISITOR);
			assert.equal(en.h, pv.h, "the update belongs to the page view");

			const log = (await mock.log()).filter((e) => e.route === "in");
			assert.ok(log.length >= 2);
			for (const e of log) {
				assert.equal(e.headers["x-ec-proxy-key"], TEST_PROXY_SECRET);
				assert.ok(!("cookie" in e.headers) && !("x-forwarded-for" in e.headers) && !("referer" in e.headers), "allowlist held in the browser flow");
			}
		} finally {
			await ctx.close();
		}
	});
});

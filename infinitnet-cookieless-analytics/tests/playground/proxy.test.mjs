// WordPress proxy over real HTTP (milestone 11, plan 4.10, engine 1.4.0 docs/client-sites.md section 4a): the tag
// loads the script from the site itself, the script route serves the engine's bytes with its ETag, the event path
// at the site's origin root forwards the browser body with exactly the proxy headers, the visitor address comes
// from the trusted proxy model, the engine's 503 with Retry-After passes through, a failing engine opens the
// breaker, and nothing is forwarded while the proxy is not in effect.
//
// The connection address of a request is simulated with the test header X-Cawp-Test-Remote (mu/cawp-test-proxy.php);
// without it Playground serves every request from its own address.
import assert from "node:assert/strict";
import { after, before, beforeEach, describe, test } from "node:test";
import { TEST_PROXY_SECRET, TEST_SITE_KEY } from "../../../tools/mock-engine/mock-engine.mjs";
import { fixture, MOCK, mock, neutral, page, probe, requireRunner, sleep, suite, tags, TOKEN, WP } from "../../../tools/lib/site.mjs";

requireRunner();
const info = await probe();
const UA = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36";
const SITE = { id: "shop", key: TEST_SITE_KEY, hosts: ["shop.example.com", "127.0.0.1", "localhost"], proxySecret: TEST_PROXY_SECRET, paused: false, linked: false };
const wpOrigin = new URL(WP).origin;
const forwardOrigin = `https://${new URL(WP).host}`;
const answers = [];

const proxyState = async (what = "state") => {
	const r = await fetch(`${WP}/?cawp_test_proxy=${what}`, { headers: { "x-cawp-test": TOKEN }, signal: AbortSignal.timeout(120_000) });
	assert.equal(r.status, 200, `proxy state endpoint answered ${r.status}`);
	return r.json();
};
const configureProxy = (settings = {}, extra = {}) =>
	fixture("configure", { settings: { tag_source: "proxy", ...settings }, proxy_secret: TEST_PROXY_SECRET, proxy_check: true, ...extra });
const fault = (responses) => fetch(`${MOCK}/__mock/faults`, { method: "POST", body: JSON.stringify({ route: "in", responses }) });
const inLog = async () => (await mock.log()).filter((e) => e.route === "in");

let seq = 0;
const hit = () => (++seq).toString(36).padStart(12, "0").slice(-12);
const body = (t = "pv", extra = {}) => JSON.stringify({ v: 1, t, k: TEST_SITE_KEY, sid: "proxyvisit0000000001", h: hit(), u: "/proxied/", ...(t === "en" ? { d: 1500 } : {}), ...extra });

/** A browser post to the site's event path. `remote` simulates the connection address; null keeps Playground's. */
async function post(payload = body(), { headers = {}, remote = "203.0.113.9", method = "POST" } = {}) {
	const h = {
		"user-agent": UA,
		origin: wpOrigin,
		"sec-fetch-site": "same-origin",
		"content-type": "text/plain;charset=UTF-8",
		"accept-language": "fi-FI,fi;q=0.9,en;q=0.8",
		"x-cawp-test": TOKEN,
		...(remote ? { "x-cawp-test-remote": remote } : {}),
		...headers,
	};
	for (const [k, v] of Object.entries(h)) if (v === null) delete h[k];
	const r = await fetch(`${WP}/_/e`, { method, headers: h, body: method === "POST" ? payload : undefined, signal: AbortSignal.timeout(120_000) });
	const text = await r.text();
	const out = { status: r.status, headers: r.headers, text };
	answers.push({ status: r.status, headers: [...r.headers.entries()], text });
	return out;
}

/** Posts and returns what reached the mock engine's event route because of it. */
async function forwarded(payload, opts) {
	const before = (await inLog()).length;
	const res = await post(payload, opts);
	// An engagement update is forwarded after the answer; give it a moment to arrive.
	let t = "";
	try {
		t = JSON.parse(payload ?? "{}").t;
	} catch {
		t = "";
	}
	if (t === "en") await mock.waitFor(async () => (await inLog()).length > before, 20000).catch(() => null);
	const entries = (await inLog()).slice(before);
	return { res, entries };
}

before(async () => {
	await mock.reset();
	await mock.config({ proxy: true, sites: [SITE] });
	await proxyState("reset");
	const out = await configureProxy();
	assert.equal(out.effective_tag_source, "proxy", `proxy not in effect: ${JSON.stringify(out).slice(0, 400)}`);
});

// Every test starts with empty buckets, a closed breaker and no note.
beforeEach(() => proxyState("reset"));

const setLimits = (limits) => fetch(`${WP}/?cawp_test_proxy=limits`, { method: "POST", headers: { "x-cawp-test": TOKEN }, body: JSON.stringify(limits), signal: AbortSignal.timeout(120_000) });

after(async () => {
	await setLimits({});
	await mock.config({ proxy: true, sites: [SITE] });
	await proxyState("reset");
	await fixture("reset");
});

describe("script served from the site itself", () => {
	let src;
	test("the tag points at the site's own origin, with ?k=", async () => {
		const { html } = await page("/");
		const tag = tags(html, "script").find((s) => s.attrs.id === "cawp-page-js");
		assert.ok(tag, "the plugin's script tag is printed");
		src = new URL(tag.attrs.src.replace(/&amp;/g, "&"));
		assert.equal(src.origin, wpOrigin, "same origin as the page");
		assert.equal(src.searchParams.get("k"), TEST_SITE_KEY);
		assert.ok(src.pathname.includes("/cawp/v1/s") || src.searchParams.get("rest_route") === "/cawp/v1/s", `REST route URL: ${src}`);
		assert.deepEqual(neutral(src.pathname + src.search.replace(TEST_SITE_KEY, "")), [], "no word content blockers match");
		assert.ok(!html.includes(`${MOCK}/_/e.js`), "the page does not load the engine's own script URL");
		assert.ok(!tags(html, "link").some((l) => /preconnect/.test(l.attrs.rel ?? "") && (l.attrs.href ?? "").startsWith(new URL(MOCK).protocol + "//" + new URL(MOCK).hostname + ":")), "no preconnect to the engine in proxy mode");
	});

	test("the route answers the engine's script byte for byte, with its ETag, cached and revalidated", async () => {
		assert.ok(src, "needs the tag test");
		await proxyState("reset");
		const before = (await mock.log()).filter((e) => e.route === "script").length;
		const engine = await fetch(`${MOCK}/_/e.js`);
		const engineBody = await engine.text();
		const r = await fetch(src, { signal: AbortSignal.timeout(120_000) });
		const text = await r.text();
		assert.equal(r.status, 200);
		assert.equal(text, engineBody, "identical bytes");
		assert.match(r.headers.get("content-type") ?? "", /^text\/javascript/);
		assert.equal(r.headers.get("etag"), engine.headers.get("etag"), "the engine's ETag");
		assert.match(r.headers.get("cache-control") ?? "", /^public, max-age=\d+$/);
		assert.equal(r.headers.get("x-content-type-options"), "nosniff");
		assert.equal(r.headers.get("set-cookie"), null);
		assert.ok(!text.includes(TEST_PROXY_SECRET));

		const again = await fetch(src, { headers: { "if-none-match": r.headers.get("etag") }, signal: AbortSignal.timeout(120_000) });
		assert.equal(again.status, 304, "304 on a matching If-None-Match");
		assert.equal(await again.text(), "");
		const third = await fetch(src, { signal: AbortSignal.timeout(120_000) });
		assert.equal(await third.text(), engineBody);
		const fetched = (await mock.log()).filter((e) => e.route === "script").slice(before);
		// One fetch by WordPress (the Node fetch above is the other); later answers come from the cache.
		const byWp = fetched.filter((e) => String(e.headers["user-agent"] ?? "").startsWith("CookielessAnalyticsWP/"));
		assert.equal(byWp.length, 1, `WordPress fetched the script ${byWp.length} times`);
		assert.equal(byWp[0].query, "", "the script is fetched without the site key");
		assert.ok(!("x-ec-proxy-key" in byWp[0].headers), "no secret on the script fetch");
		const st = (await proxyState()).state.script;
		assert.equal(st.bytes, Buffer.byteLength(engineBody));
		assert.match(st.h, /^[0-9a-f]{64}$/, "stored with its SHA-256");
	});
});

describe("event path at the origin root", () => {
	test("a page view is forwarded unchanged with exactly the proxy headers", async () => {
		const payload = body("pv", { r: "https://www.example.com/from?q=1" });
		const { res, entries } = await forwarded(payload, {
			headers: {
				cookie: "wordpress_logged_in_x=1; other=2",
				authorization: "Bearer synthetic",
				referer: `${WP}/private/`,
				"x-forwarded-for": "198.51.100.66",
				"x-forwarded-proto": "https",
				"x-api-key": "testkey1.synthetic",
				"x-ec-country": "SE",
				"sec-gpc": "1",
				dnt: "1",
				"sec-ch-ua-mobile": "?0",
				"sec-ch-ua-platform": '"Linux"',
			},
		});
		assert.equal(res.status, 204);
		assert.equal(res.text, "");
		assert.equal(entries.length, 1, "one post reached the engine");
		const e = entries[0];
		assert.equal(e.method, "POST");
		assert.equal(e.path, "/_/e");
		assert.equal(e.body, payload, "the browser body, unchanged");
		const h = e.headers;
		assert.equal(h["x-ec-proxy-key"], TEST_PROXY_SECRET);
		assert.equal(h["x-ec-client-ip"], "203.0.113.9");
		assert.equal(h.origin, forwardOrigin, "fixed https origin of the site");
		assert.equal(h["user-agent"], UA, "the visitor's user agent");
		assert.ok(!/^WordPress\//.test(h["user-agent"]), "never the WordPress user agent (a bot to the engine)");
		assert.equal(h["accept-language"], "fi-FI,fi;q=0.9,en;q=0.8");
		assert.equal(h["sec-gpc"], "1");
		assert.equal(h.dnt, "1");
		assert.equal(h["sec-ch-ua-mobile"], "?0");
		assert.equal(h["sec-ch-ua-platform"], '"Linux"');
		assert.match(h["content-type"], /^text\/plain/);
		for (const name of ["cookie", "authorization", "referer", "x-forwarded-for", "x-forwarded-proto", "x-api-key", "x-ec-country", "x-cawp-test", "x-cawp-test-remote", "sec-fetch-site"]) {
			assert.ok(!(name in h), `${name} must not be forwarded`);
		}
		assert.equal(e.status, 204);
		assert.equal(e.stored, "pv", `the mock stored it (drop: ${e.drop ?? "-"})`);
		const stored = (await mock.hits()).at(-1);
		assert.equal(stored.proxied, true);
		assert.equal(stored.ip, "203.0.113.9");
		assert.equal(stored.country, null, "no country without a trusted edge header");
		assert.equal(res.headers.get("set-cookie"), null);
		assert.equal(res.headers.get("cache-control"), "no-store");
	});

	test("events are forwarded too; an engagement update is answered first and forwarded after", async () => {
		const ev = await forwarded(body("ev", { name: "signup", p: { plan: "pro" } }));
		assert.equal(ev.res.status, 204);
		assert.equal(ev.entries.length, 1);
		assert.equal(ev.entries[0].stored, "ev");
		const en = await forwarded(body("en"));
		assert.equal(en.res.status, 204);
		assert.equal(en.entries.length, 1, "engagement update forwarded after the answer");
		assert.equal(en.entries[0].headers["x-ec-client-ip"], "203.0.113.9");
	});

	test("the body limit matches the engine: 8,192 bytes accepted, 8,193 not", async () => {
		const sized = (n) => {
			const base = body("pv", { x: "" });
			return base.replace('"x":""', `"x":"${"a".repeat(n - Buffer.byteLength(base))}"`);
		};
		const ok = await forwarded(sized(8192));
		assert.equal(Buffer.byteLength(sized(8192)), 8192);
		assert.equal(ok.entries.length, 1, "exactly 8,192 bytes is accepted");
		assert.equal(JSON.parse(ok.entries[0].body).x, undefined, "the padding field is not forwarded");
		const big = await forwarded(sized(8193));
		assert.equal(big.res.status, 204);
		assert.equal(big.entries.length, 0);
	});

	test("posts that are not the site's own are answered 204 and never forwarded", async () => {
		const cases = [
			["foreign origin", body(), { headers: { origin: "https://evil.example.com" } }],
			["cross-site fetch", body(), { headers: { "sec-fetch-site": "cross-site" } }],
			["another site key", body("pv", { k: "zzzzzzzzzz0123456789" }), {}],
			["not the page script's body", "hello", {}],
			["no user agent", body(), { headers: { "user-agent": "" } }],
			["a post that already carries the proxy headers", body(), { headers: { "x-ec-proxy-key": TEST_PROXY_SECRET, "x-ec-client-ip": "198.51.100.1" } }],
			["a loopback connection address", body(), { remote: "127.0.0.1" }],
			["a mapped loopback connection address", body(), { remote: "::ffff:127.0.0.1" }],
			["a list as connection address", body(), { remote: "203.0.113.9, 198.51.100.1" }],
		];
		for (const [label, payload, opts] of cases) {
			const { res, entries } = await forwarded(payload, opts);
			assert.equal(res.status, 204, label);
			assert.equal(entries.length, 0, `${label}: nothing forwarded`);
		}
	});

	test("an IPv4-mapped connection address is forwarded as IPv4", async () => {
		const { entries } = await forwarded(body(), { remote: "::ffff:203.0.113.10" });
		assert.equal(entries.length, 1);
		assert.equal(entries[0].headers["x-ec-client-ip"], "203.0.113.10");
	});

	test("preflight allows only content-type; GET falls through to WordPress", async () => {
		const pre = await post(body(), { method: "OPTIONS" });
		assert.equal(pre.status, 204);
		assert.equal(pre.headers.get("access-control-allow-headers"), "content-type");
		assert.equal(pre.headers.get("access-control-allow-methods"), "POST");
		const before = (await inLog()).length;
		const get = await fetch(`${WP}/_/e`, { signal: AbortSignal.timeout(120_000) });
		const html = await get.text();
		assert.match(get.headers.get("content-type") ?? "", /text\/html/, `WordPress renders the request itself (status ${get.status})`);
		assert.match(html, /<html/i);
		assert.equal((await inLog()).length, before, "a GET is never forwarded");
	});
});

describe("visitor address behind a trusted reverse proxy", () => {
	let real;
	before(async () => {
		real = (await proxyState()).real_remote;
	});

	test("Playground's own connection address is not a visitor address", async () => {
		await configureProxy();
		const { res, entries } = await forwarded(body(), { remote: null });
		assert.equal(res.status, 204);
		assert.equal(entries.length, 0, `REMOTE_ADDR ${JSON.stringify(real)} is not forwarded without a trusted header`);
		const st = await proxyState();
		assert.equal(st.state.note?.code, "no_address", "kept for the admin note");
	});

	test("the trusted header is read from the trusted range only, right to left, with the trusted country", async () => {
		assert.ok(real, "Playground reports a connection address");
		const out = await configureProxy({ proxy_ip_header: "x-forwarded-for", proxy_trusted_ranges: `${real}/${real.includes(":") ? 128 : 32}`, proxy_country_header: "cf-ipcountry" });
		assert.equal(Object.keys(out.errors ?? {}).length, 0, JSON.stringify(out.errors));
		await proxyState("reset");

		const viaProxy = await forwarded(body(), { remote: null, headers: { "x-forwarded-for": "198.51.100.1, 203.0.113.50", "cf-ipcountry": "fi" } });
		assert.equal(viaProxy.entries.length, 1);
		assert.equal(viaProxy.entries[0].headers["x-ec-client-ip"], "203.0.113.50", "the right-most address outside the trusted ranges");
		assert.equal(viaProxy.entries[0].headers["x-ec-country"], "FI");
		assert.equal((await mock.hits()).at(-1).country, "FI");

		const direct = await forwarded(body(), { remote: "203.0.113.9", headers: { "x-forwarded-for": "198.51.100.77", "cf-ipcountry": "SE" } });
		assert.equal(direct.entries[0].headers["x-ec-client-ip"], "203.0.113.9", "a header from an untrusted connection is ignored");
		assert.ok(!("x-ec-country" in direct.entries[0].headers), "no country from an untrusted connection");

		const xx = await forwarded(body(), { remote: null, headers: { "x-forwarded-for": "203.0.113.51", "cf-ipcountry": "XX" } });
		assert.ok(!("x-ec-country" in xx.entries[0].headers), "XX is not a country");

		const missing = await forwarded(body(), { remote: null });
		assert.equal(missing.entries.length, 0, "trusted proxy without the header: no fallback to its address");
		const loop = await forwarded(body(), { remote: null, headers: { "x-forwarded-for": "127.0.0.1" } });
		assert.equal(loop.entries.length, 0, "a loopback address in the header is not forwarded");
		await configureProxy();
	});
});

describe("rate limits", () => {
	test("a visitor over its bucket gets a silent 204; the site over its bucket gets 503 with Retry-After", async () => {
		await setLimits({ visitor_burst: 2, visitor_rate: 0.01, site_burst: 4, site_rate: 0.1 });
		try {
			for (let i = 0; i < 2; i++) assert.equal((await forwarded(body(), { remote: "203.0.113.20" })).entries.length, 1, `visitor post ${i + 1}`);
			const limited = await forwarded(body(), { remote: "203.0.113.20" });
			assert.equal(limited.res.status, 204);
			assert.equal(limited.entries.length, 0, "third post of the visitor is dropped");
			assert.equal((await forwarded(body(), { remote: "203.0.113.21" })).entries.length, 1, "another visitor has its own bucket");
			assert.equal((await forwarded(body(), { remote: "203.0.113.22" })).entries.length, 1);
			const site = await forwarded(body(), { remote: "203.0.113.23" });
			assert.equal(site.res.status, 503, "site ceiling");
			assert.match(site.res.headers.get("retry-after") ?? "", /^\d+$/);
			assert.equal(site.entries.length, 0);
			const st = await proxyState();
			assert.ok(st.visitors.length >= 3, "one bucket per visitor");
			assert.ok(!JSON.stringify(st.raw).includes("203.0.113.2"), "addresses are never stored, only their daily HMAC");
		} finally {
			await setLimits({});
		}
	});
});

describe("engine answers and the breaker", () => {
	test("503 with Retry-After from the engine passes through", async () => {
		await proxyState("reset");
		await fault([{ status: 503, headers: { "retry-after": "17" } }]);
		const { res } = await forwarded(body());
		assert.equal(res.status, 503);
		assert.equal(res.headers.get("retry-after"), "17");
		assert.equal(res.headers.get("cache-control"), "no-store");
		await fault([{ status: 503 }]);
		const bare = await post(body());
		assert.equal(bare.status, 503);
		assert.equal(bare.headers.get("retry-after"), null, "a 503 without Retry-After tells the script not to resend");
	});

	test("a refusal (403) is answered 204 and noted", async () => {
		await proxyState("reset");
		await fault([{ status: 403 }]);
		const r = await post(body());
		assert.equal(r.status, 204);
		assert.equal((await proxyState()).state.note?.code, "engine_refused");
	});

	test("a timeout is answered 503 with Retry-After: 5", async () => {
		await proxyState("reset");
		await fault([{ status: 204, delayMs: 6000 }]);
		const start = Date.now();
		const r = await post(body());
		assert.equal(r.status, 503);
		assert.equal(r.headers.get("retry-after"), "5");
		assert.ok(Date.now() - start < 30000, "bounded by the forward timeout");
		await sleep(4000);
	});

	test("repeated failures open the breaker: 204 without calling the engine, then one probe closes it", async () => {
		await proxyState("reset");
		await fault(Array.from({ length: 5 }, () => ({ status: 500 })));
		for (let i = 0; i < 5; i++) {
			const r = await post(body());
			assert.equal(r.status, 503, `failure ${i + 1}`);
			assert.equal(r.headers.get("retry-after"), "5");
		}
		const brk = (await proxyState()).state.brk;
		assert.equal(brk?.opens, 1, `breaker open: ${JSON.stringify(brk)}`);
		const open = await forwarded(body());
		assert.equal(open.res.status, 204, "open circuit answers 204: no retry, no wait");
		assert.equal(open.entries.length, 0, "no call while open");
		assert.equal((await proxyState()).state.note?.code, "breaker_open");

		await sleep((brk.until - Date.now() / 1000 + 2) * 1000);
		const probe = await forwarded(body());
		assert.equal(probe.res.status, 204);
		assert.equal(probe.entries.length, 1, "the probe reached the engine");
		assert.equal(probe.entries[0].stored, "pv");
		assert.equal((await proxyState()).state.brk, null, "closed after the probe");
	});
});

describe("proxy not in effect", () => {
	test("secret not confirmed: tag from the engine, script route 404, posts not forwarded", async () => {
		const out = await fixture("configure", { settings: { tag_source: "proxy" }, proxy_secret: TEST_PROXY_SECRET });
		assert.equal(out.effective_tag_source, "direct");
		const { html } = await page("/");
		const tag = tags(html, "script").find((s) => s.attrs.id === "cawp-page-js");
		assert.equal(new URL(tag.attrs.src.replace(/&amp;/g, "&")).origin, MOCK, "falls back to the plain script");
		const script = await fetch(`${WP}/?rest_route=/cawp/v1/s`, { signal: AbortSignal.timeout(120_000) });
		assert.equal(script.status, 404);
		const { res, entries } = await forwarded(body());
		assert.equal(res.status, 204);
		assert.equal(entries.length, 0);
	});

	test("discovery without the proxy capability: the plain script", async () => {
		await mock.config({ proxy: false });
		try {
			const out = await configureProxy();
			assert.equal(out.effective_tag_source, "direct");
			const { entries } = await forwarded(body());
			assert.equal(entries.length, 0);
		} finally {
			await mock.config({ proxy: true });
			await configureProxy();
		}
	});
});

describe("WordPress side (PHP suite)", async () => {
	const result = await suite("proxy", { admin: true });
	test("suite produced results", () => assert.ok(Array.isArray(result.results) && result.results.length > 10, JSON.stringify(result).slice(0, 600)));
	for (const r of result.results ?? []) test(r.name, () => assert.equal(r.status, "pass", r.detail));
});

test("the proxy secret never appears in an answer of WordPress", () => {
	assert.ok(answers.length > 20);
	assert.ok(!JSON.stringify(answers).includes(TEST_PROXY_SECRET));
	assert.ok(answers.every((a) => !a.headers.some(([k]) => k === "set-cookie")), "no Set-Cookie on proxy answers");
});

test(`runtime: PHP ${info.versions.php}, WordPress ${info.versions.wp}`, () => assert.ok(info.versions.wp));

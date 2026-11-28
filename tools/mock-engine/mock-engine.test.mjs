// Rules of the mock engine, checked over real HTTP. Runs without WordPress: `npm run test:mock`.
import assert from "node:assert/strict";
import { after, before, beforeEach, describe, test } from "node:test";
import { createMockEngine, PATHS, randomSid, TEST_API_KEY, TEST_PROXY_SECRET, TEST_READ_KEY, TEST_SITE_KEY } from "./mock-engine.mjs";

const UA = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/156.0.0.0 Safari/537.36";
const ORIGIN = "http://127.0.0.1:9400";
let mock;
let base;

before(async () => {
	mock = createMockEngine({ quiet: true });
	base = await mock.listen(0);
});
after(() => mock.close());
beforeEach(() => mock.reset());

const req = (path, init = {}) => fetch(base + path, init);
const json = async (r) => JSON.parse((await r.text()) || "null");
const lastEntry = () => mock.state.log.at(-1);
const hit = (body, headers = {}) =>
	req("/_/e", { method: "POST", body: JSON.stringify(body), headers: { "user-agent": UA, origin: ORIGIN, ...headers } });
const pv = (sid = randomSid(), extra = {}) => ({ v: 1, t: "pv", h: "abcdef123456", u: "/", sid, k: TEST_SITE_KEY, ...extra });
const keyed = (body, key = TEST_API_KEY) => req(PATHS.events, { method: "POST", body: JSON.stringify(body), headers: { "content-type": "application/json", "x-api-key": key } });
const config = (c) => req("/__mock/config", { method: "POST", body: JSON.stringify(c) });

describe("discovery and script", () => {
	test("discovery reports the proxy capability", async () => {
		const r = await req(PATHS.contract);
		assert.equal(r.status, 200);
		assert.equal(r.headers.get("cache-control"), "public, max-age=60");
		assert.deepEqual(await json(r), { v: 1, pluginId: "cookieless-analytics", collectPath: "/_/e", scriptPath: "/_/e.js", namespace: "__ec", proxy: true });
	});
	test("discovery without the proxy capability leaves the field out", async () => {
		await config({ proxy: false });
		const body = await json(await req(PATHS.contract));
		assert.equal("proxy" in body, false);
	});
	test("the real page script with the configured namespace, ETag and 304", async () => {
		await config({ namespace: "__xy" });
		const r = await req("/_/e.js?k=" + TEST_SITE_KEY);
		assert.equal(r.status, 200);
		const text = await r.text();
		assert.ok(text.includes('"n":"__xy"') && text.includes('"a":"data-xy-"'), "configuration injected");
		assert.ok(text.includes("navigator") || text.includes("webdriver"), "real script body");
		const etag = r.headers.get("etag");
		assert.equal((await req("/_/e.js", { headers: { "if-none-match": etag } })).status, 304);
		const head = await req("/_/e.js", { method: "HEAD" });
		assert.equal(head.status, 200);
		assert.equal(await head.text(), "");
	});
});

describe("event route", () => {
	test("a page view from a listed origin is stored and opens a session", async () => {
		const sid = randomSid();
		const r = await hit(pv(sid));
		assert.equal(r.status, 204);
		assert.equal(r.headers.get("access-control-allow-origin"), "*");
		assert.equal(lastEntry().stored, "pv");
		assert.equal(mock.snapshot().sessions[0].sid, sid);
		assert.equal(mock.snapshot().hits[0].site, "shop");
	});
	test("drops: bot user agent, WordPress user agent, invalid body, unknown key, foreign origin", async () => {
		await hit(pv(), { "user-agent": "Mozilla/5.0 HeadlessChrome/156.0.0.0" });
		assert.equal(lastEntry().drop, "bot");
		await hit(pv(), { "user-agent": "WordPress/7.1.5; https://shop.example.com" });
		assert.equal(lastEntry().drop, "bot");
		await hit({ v: 2, t: "pv" });
		assert.equal(lastEntry().drop, "invalid");
		await hit(pv(randomSid(), { k: "zzzzzzzzzzzzzzzzzzzz" }));
		assert.equal(lastEntry().drop, "unknown_key");
		await hit(pv(), { origin: "https://other.example.net" });
		assert.equal(lastEntry().drop, "origin_rejected");
		assert.equal(mock.snapshot().hits.length, 0);
	});
	test("http origins are refused when allowHttpOrigins is off, as on the real engine", async () => {
		await config({ allowHttpOrigins: false });
		await hit(pv());
		assert.equal(lastEntry().drop, "origin_rejected");
		await hit(pv(), { origin: "https://shop.example.com" });
		assert.equal(lastEntry().stored, "pv");
	});
	test("body over 8192 bytes and the preflight", async () => {
		const r = await req("/_/e", { method: "POST", body: "x".repeat(9000), headers: { "user-agent": UA } });
		assert.equal(r.status, 413);
		const o = await req("/_/e", { method: "OPTIONS" });
		assert.equal(o.status, 204);
		assert.equal(o.headers.get("access-control-allow-headers"), "content-type");
	});
	test("proxy mode: secret, client address and country", async () => {
		const proxied = { "x-ec-proxy-key": TEST_PROXY_SECRET, "x-ec-client-ip": "203.0.113.7", "x-ec-country": "de", origin: "https://shop.example.com" };
		assert.equal((await hit(pv(), proxied)).status, 204);
		assert.equal(lastEntry().stored, "pv");
		const h = mock.snapshot().hits.at(-1);
		assert.equal(h.proxied, true);
		assert.equal(h.ip, "203.0.113.7");
		assert.equal(h.country, "DE");
		await hit(pv(), { ...proxied, "x-ec-country": "XX" });
		assert.equal(mock.snapshot().hits.at(-1).country, null);
		await hit(pv(), { ...proxied, "x-ec-proxy-key": "W".repeat(43) });
		assert.equal(lastEntry().drop, "proxy_auth");
		const { "x-ec-client-ip": _ip, ...noIp } = proxied;
		await hit(pv(), noIp);
		assert.equal(lastEntry().drop, "invalid");
		await hit(pv(), { ...proxied, "x-ec-client-ip": "127.0.0.1" });
		assert.equal(lastEntry().drop, "invalid");
		await hit(pv(), { ...proxied, "x-ec-client-ip": "::1" });
		assert.equal(lastEntry().drop, "invalid");
	});
	test("proxy mode: X-EC-Client-IP is one address; mapped IPv6 counts as its IPv4", async () => {
		const proxied = (ip) => ({ "x-ec-proxy-key": TEST_PROXY_SECRET, "x-ec-client-ip": ip, origin: "https://shop.example.com" });
		for (const bad of ["203.0.113.7, 198.51.100.2", "[2001:db8::1]", "fe80::1%eth0", "203.0.113.7:443", "::ffff:127.0.0.1", "::ffff:7f00:1", "0:0:0:0:0:ffff:7f00:0001", "::ffff:0.0.0.0", "0.0.0.0", "::", "1".repeat(46), "not-an-ip", "300.1.1.1"]) {
			await hit(pv(), proxied(bad));
			assert.equal(lastEntry().drop, "invalid", bad);
		}
		for (const [good, stored] of [
			["::ffff:203.0.113.7", "::ffff:203.0.113.7"],
			["::ffff:cb00:7107", "::ffff:cb00:7107"],
			["2001:db8::5", "2001:db8::5"],
			["198.51.100.9", "198.51.100.9"],
		]) {
			await hit(pv(), proxied(good));
			assert.equal(lastEntry().stored, "pv", good);
			assert.equal(mock.snapshot().hits.at(-1).ip, stored);
		}
	});
	test("a new proxy secret applies after the activation delay; a stale registry refuses every secret", async () => {
		const fresh = "N".repeat(43);
		await config({ proxySecretActivationSeconds: 60, sites: [{ id: "shop", key: TEST_SITE_KEY, hosts: ["shop.example.com"], proxySecret: fresh }] });
		const check = () => req(`${PATHS.proxyCheck}?k=${TEST_SITE_KEY}`, { headers: { "x-ec-proxy-key": fresh } });
		assert.equal((await check()).status, 403, "403 right after creation");
		await hit(pv(), { "x-ec-proxy-key": fresh, "x-ec-client-ip": "203.0.113.7", origin: "https://shop.example.com" });
		assert.equal(lastEntry().drop, "proxy_auth");
		await config({ clockOffset: 61 });
		assert.equal((await check()).status, 200, "200 once active");
		await config({ registryStale: true });
		assert.equal((await check()).status, 403, "stale registry fails closed");
	});
	test("proxy ceiling answers 503 with Retry-After", async () => {
		await config({ proxyRateLimitPerMinute: 1 });
		const proxied = { "x-ec-proxy-key": TEST_PROXY_SECRET, "x-ec-client-ip": "2001:db8::5", origin: "https://shop.example.com" };
		assert.equal((await hit(pv(), proxied)).status, 204);
		const r = await hit(pv(), proxied);
		assert.equal(r.status, 503);
		assert.ok(Number(r.headers.get("retry-after")) >= 1);
		assert.equal(lastEntry().drop, "proxy_rate");
	});
});

describe("proxy check", () => {
	const check = (k, secret) => req(`${PATHS.proxyCheck}?k=${k}`, { headers: secret === undefined ? {} : { "x-ec-proxy-key": secret } });
	test("200 for the site's secret, one 403 for everything else", async () => {
		const ok = await check(TEST_SITE_KEY, TEST_PROXY_SECRET);
		assert.equal(ok.status, 200);
		assert.deepEqual(await json(ok), { v: 1, ok: true });
		assert.equal(ok.headers.get("cache-control"), "private, no-store");
		for (const [k, s] of [
			[TEST_SITE_KEY, "W".repeat(43)],
			[TEST_SITE_KEY, undefined],
			["zzzzzzzzzzzzzzzzzzzz", TEST_PROXY_SECRET],
			["short", TEST_PROXY_SECRET],
		]) {
			const r = await check(k, s);
			assert.equal(r.status, 403);
			assert.deepEqual(await json(r), { v: 1, ok: false });
		}
		await config({ sites: [{ id: "shop", key: TEST_SITE_KEY, hosts: ["shop.example.com"], proxySecret: "" }] });
		assert.equal((await check(TEST_SITE_KEY, TEST_PROXY_SECRET)).status, 403);
	});
});

describe("keyed events endpoint", () => {
	const order = (oid, val = 10, extra = {}) => ({ name: "purchase", oid, val, cur: "USD", ...extra });
	test("key, scope and site rules answer 404 with an empty object", async () => {
		for (const r of [
			await req(PATHS.events, { method: "POST", body: JSON.stringify({ events: [order("1.a")] }) }),
			await keyed({ events: [order("1.a")] }, "not-a-key"),
			await keyed({ events: [order("1.a")] }, "zzzzzzzz." + "A".repeat(43)),
			await keyed({ events: [order("1.a")] }, TEST_READ_KEY),
			await keyed({ site: "other", events: [order("1.a")] }),
			await req(PATHS.events, { headers: { "x-api-key": TEST_API_KEY } }),
		]) {
			assert.equal(r.status, 404);
			assert.deepEqual(await json(r), {});
		}
	});
	test("site binding: own site of a key without restriction, unknown and remote sites", async () => {
		await config({ keys: [{ token: TEST_API_KEY, scopes: ["write:events"], sites: [] }], remoteSites: ["far"] });
		const own = await keyed({ events: [{ name: "placed_test" }] });
		assert.equal(own.status, 200);
		assert.equal((await json(own)).meta.site, "main");
		const unknown = await keyed({ site: "nope", events: [{ name: "x" }] });
		assert.equal(unknown.status, 400);
		assert.equal((await json(unknown)).error, "unknown_site");
		const remote = await keyed({ site: "far", events: [{ name: "x" }] });
		assert.equal((await json(remote)).error, "site_not_allowed");
	});
	test("body must hold 1 to 20 events and nothing else", async () => {
		for (const body of [{ site: "shop", events: [] }, { site: "shop", events: Array.from({ length: 21 }, () => ({ name: "x" })) }, { site: "shop", events: [{ name: "x" }], extra: 1 }]) {
			const r = await keyed(body);
			assert.equal(r.status, 400, JSON.stringify(body).slice(0, 60));
			assert.equal((await json(r)).error, "invalid_body");
		}
		// The key's site restriction is checked before the body: a malformed site of a restricted key is a 404.
		assert.equal((await keyed({ site: "SHOP!", events: [{ name: "x" }] })).status, 404);
		const twenty = await keyed({ site: "shop", events: Array.from({ length: 20 }, () => ({ name: "x" })) });
		assert.equal((await json(twenty)).data.accepted, 20);
	});
	test("per item reasons", async () => {
		const now = Math.floor(Date.now() / 1000);
		const r = await keyed({
			site: "shop",
			events: [
				{ name: "_form" },
				{ name: "_secret" },
				{ name: "bad/name" },
				{ name: "purchase", val: -1 },
				{ name: "purchase", val: 1, cur: "XXY" },
				{ name: "purchase", val: 1, oid: "bad oid!" },
				{ name: "purchase", ts: now - 31 * 86400 },
				{ name: "purchase", sid: "NOT-A-SID" },
				{ name: "purchase", sid: randomSid() },
				{ name: "purchase", u: "//evil.example.com" },
				{ name: "ok_event", p: { a: "x".repeat(129), b: 1 } },
			],
		});
		const data = (await json(r)).data;
		assert.deepEqual(
			data.rejected.map((x) => x.reason),
			["reserved_name", "reserved_name", "invalid_name", "invalid_value", "invalid_currency", "invalid_id", "invalid_ts", "invalid_sid", "invalid_sid", "invalid_path"],
		);
		assert.equal(data.accepted, 1);
		assert.deepEqual(mock.snapshot().events.at(-1).props, { b: 1 }, "a string over 128 characters is dropped, not cut");
	});
	test("orders are idempotent by oid and a repeat replaces amount and currency", async () => {
		let d = (await json(await keyed({ site: "shop", events: [order("7.abc", 10)] }))).data;
		assert.deepEqual(d, { accepted: 1, duplicates: 0, rejected: [] });
		d = (await json(await keyed({ site: "shop", events: [order("7.abc", 12.345, { cur: "EUR" })] }))).data;
		assert.deepEqual(d, { accepted: 0, duplicates: 1, rejected: [] });
		const o = mock.snapshot().orders.find((x) => x.oid === "7.abc");
		assert.equal(o.val, 12.35);
		assert.equal(o.cur, "EUR");
		d = (await json(await keyed({ site: "shop", events: [order("8.abc"), order("8.abc", 11)] }))).data;
		assert.deepEqual(d, { accepted: 1, duplicates: 1, rejected: [] });
	});
	test("refunds by rid, partial refunds add up, voids need a stored order", async () => {
		const refund = (rid, amount, extra = {}) => ({ name: "purchase", oid: "9.abc", rid, refund: amount, ...extra });
		let d = (await json(await keyed({ site: "shop", events: [order("9.abc", 30), refund("r1", 5)] }))).data;
		assert.deepEqual(d.rejected, [{ index: 1, reason: "unknown_order" }], "a refund never shares a call with its order");
		d = (await json(await keyed({ site: "shop", events: [refund("r1", 5), refund("r2", 10), refund("r1", 5)] }))).data;
		assert.deepEqual(d, { accepted: 2, duplicates: 1, rejected: [] });
		d = (await json(await keyed({ site: "shop", events: [refund("r1", 5)] }))).data;
		assert.deepEqual(d, { accepted: 0, duplicates: 1, rejected: [] });
		d = (await json(await keyed({ site: "shop", events: [refund("r3", 16), refund("r4", 1, { cur: "EUR" })] }))).data;
		assert.deepEqual(d.rejected.map((x) => x.reason), ["refund_exceeds_order", "currency_mismatch"]);
		d = (await json(await keyed({ site: "shop", events: [{ name: "purchase", oid: "9.abc", void: true }, { name: "purchase", oid: "404.x", void: true }] }))).data;
		assert.deepEqual(d, { accepted: 0, duplicates: 1, rejected: [{ index: 1, reason: "unknown_order" }] });
		const o = mock.snapshot().orders.find((x) => x.oid === "9.abc");
		assert.equal(o.val, null);
		assert.equal(o.voided, true);
	});
	test("session attach: a page view's sid is accepted, an expired one is invalid_sid", async () => {
		const sid = randomSid();
		await hit(pv(sid));
		let d = (await json(await keyed({ site: "shop", events: [order("10.abc", 5, { sid })] }))).data;
		assert.deepEqual(d, { accepted: 1, duplicates: 0, rejected: [] });
		assert.equal(mock.snapshot().orders.find((x) => x.oid === "10.abc").sid, sid);
		const old = randomSid();
		await req("/__mock/sessions", { method: "POST", body: JSON.stringify({ sid: old, site: "shop", ageSeconds: 90000 }) });
		d = (await json(await keyed({ site: "shop", events: [order("11.abc", 5, { sid: old })] }))).data;
		assert.deepEqual(d.rejected, [{ index: 0, reason: "invalid_sid" }]);
	});
	test("rate limit answers 429 with Retry-After before the scope check", async () => {
		await config({ agentRateLimitPerMinute: 2 });
		await keyed({ site: "shop", events: [{ name: "x" }] });
		await keyed({ site: "shop", events: [{ name: "x" }] });
		const r = await keyed({ site: "shop", events: [{ name: "x" }] });
		assert.equal(r.status, 429);
		assert.ok(Number(r.headers.get("retry-after")) >= 1);
		assert.equal((await json(r)).error, "rate_limited");
	});
	test("openapi.json needs a valid key of any scope and is the engine's document", async () => {
		assert.equal((await req(PATHS.openapi)).status, 404);
		const r = await req(PATHS.openapi, { headers: { "x-api-key": TEST_READ_KEY } });
		assert.equal(r.status, 200);
		const doc = await json(r);
		assert.ok(doc.paths["/agent/v1/events"].post, "events operation documented");
	});
});

describe("faults", () => {
	test("scripted answers and a hang up", async () => {
		await req("/__mock/faults", { method: "POST", body: JSON.stringify({ route: "events", responses: [{ status: 503 }, { status: 429, headers: { "retry-after": "7" }, body: { ok: false, error: "rate_limited" } }, { hangup: true }] }) });
		assert.equal((await keyed({ site: "shop", events: [{ name: "x" }] })).status, 503);
		const r = await keyed({ site: "shop", events: [{ name: "x" }] });
		assert.equal(r.status, 429);
		assert.equal(r.headers.get("retry-after"), "7");
		await assert.rejects(keyed({ site: "shop", events: [{ name: "x" }] }));
		assert.equal((await keyed({ site: "shop", events: [{ name: "x" }] })).status, 200);
	});
	test("a lost answer: stored first, then 503 or a hang up; the retry is a duplicate of the same order", async () => {
		await req("/__mock/faults", { method: "POST", body: JSON.stringify({ route: "events", responses: [{ after: true, status: 503 }, { after: true, hangup: true }] }) });
		const order = { name: "purchase", val: 12.5, cur: "USD", oid: "42.0123456789" };
		assert.equal((await keyed({ site: "shop", events: [order, { name: "purchase_item", p: { id: 7 } }] })).status, 503);
		assert.equal(lastEntry().fault, "after");
		assert.deepEqual(lastEntry().handled.response.data, { accepted: 2, duplicates: 0, rejected: [] });
		await assert.rejects(keyed({ site: "shop", events: [order] }));
		const r = await keyed({ site: "shop", events: [{ ...order, val: 13 }] });
		assert.equal(r.status, 200);
		assert.deepEqual((await json(r)).data, { accepted: 0, duplicates: 1, rejected: [] });
		const st = mock.snapshot();
		assert.equal(st.orders.length, 1, "one order whatever was retried");
		assert.equal(st.orders[0].val, 13, "a repeat replaces the amount");
		assert.equal(st.orders[0].reposts, 2);
		assert.equal(st.events.filter((e) => e.name === "purchase_item").length, 1);
	});
	test("the engine's currency codes are listed in the state", async () => {
		const st = await json(await req("/__mock/state"));
		assert.ok(Array.isArray(st.engine.currencyCodes));
		if (st.engine.currencies) assert.ok(st.engine.currencyCodes.includes("USD"));
	});
});

// Mock of a Cookieless Analytics engine install for the plugin's tests. It serves the real page script (see
// engine-source.mjs) and follows the engine's own rules for the routes the plugin uses:
//
//   GET  /_emdash/api/plugins/cookieless-analytics/contract           discovery, with or without `proxy: true`
//   GET  <scriptPath>                                                  the page script with its configuration
//   POST <collectPath>                                                 the public event route, proxy mode included
//   GET  /_emdash/api/plugins/cookieless-analytics/proxy/check?k=      proxy secret check, 200 or one 403
//   POST /_emdash/api/plugins/cookieless-analytics/agent/v1/events     keyed ingest (X-Api-Key, write:events)
//   GET  /_emdash/api/plugins/cookieless-analytics/agent/v1/openapi.json
//
// Every request is recorded. Test control lives under /__mock/ (log, state, reset, config, faults, sessions).
// Rules follow engine 1.4.0: src/agent/routes.ts, src/core/agent-events.ts, src/core/ids.ts, src/routes/in.ts,
// src/routes/proxy-check.ts, src/keys/*. Known simplifications are listed in tools/mock-engine/README.md.
import { randomBytes } from "node:crypto";
import { createServer } from "node:http";
import { BlockList, isIP } from "node:net";
import { loadEngine } from "./engine-source.mjs";

export const API_BASE = "/_emdash/api/plugins/cookieless-analytics/";
export const PATHS = {
	contract: `${API_BASE}contract`,
	proxyCheck: `${API_BASE}proxy/check`,
	events: `${API_BASE}agent/v1/events`,
	openapi: `${API_BASE}agent/v1/openapi.json`,
};

// Synthetic test identities. Never real keys.
export const TEST_SITE_KEY = "abcdefghij0123456789";
export const TEST_PROXY_SECRET = "Pr0xySecretForTestsOnly_abcdefghijklmnopqrs";
export const TEST_API_KEY = "testkey1.ApiKeySecretForTestsOnly_abcdefghijklmnopqr";
export const TEST_READ_KEY = "readkey1.ReadOnlyKeyForTestsOnly_abcdefghijklmnopqrs";

const SID_RE = /^[a-z0-9]{20}$/;
const HIT_RE = /^[a-z0-9]{12}$/;
const SITE_ID_RE = /^[a-z0-9-]{1,32}$/;
const TOKEN_RE = /^([a-z0-9]{8})\.([A-Za-z0-9_-]{43})$/;
const SECRET_RE = /^[A-Za-z0-9_-]{43}$/;
const EVENT_NAME_RE = /^[A-Za-z0-9_.:\- ]{1,64}$/;
const PROP_KEY_RE = /^[A-Za-z0-9_]{1,32}$/;
const CONTROL_RE = /[\u0000-\u001f\u007f]/;
const OID_RE = /^[A-Za-z0-9_.:\-]{1,64}$/;
const RESERVED_EVENTS = { _outbound: "url", _download: "file", _form: "form" };
const NAMESPACE_RE = /^[A-Za-z_][A-Za-z0-9_]{1,15}$/;
const MAX_URL = 2048;
const REVENUE_MAX_VALUE = 1_000_000_000;
const AGENT_EVENTS_MAX_PER_CALL = 20;
const AGENT_EVENT_MAX_AGE_DAYS = 30;
const FUTURE_SKEW_S = 60;
const IN_MAX_BYTES = 8192;
const GENERIC_BOT_RE = /(?<!cu)bot(?![a-z])|crawl(?:er|ing)?(?![a-z])|spider|scraper|fetch(?:er)?(?![a-z])|monitor(?:ing)?(?![a-z])|check(?:er)?(?![a-z])|probe(?![a-z])/;
const WEBVIEW_MARKERS = ["fban/", "fbav/", "instagram", "linkedinapp", " line/"];
// Used only when the engine's user agent list is not available.
const FALLBACK_BOT_PATTERNS = ["wordpress/", "headlesschrome", "python", "curl/", "wget", "go-http-client", "okhttp", "java/"];

const NOT_A_CLIENT = new BlockList();
NOT_A_CLIENT.addSubnet("127.0.0.0", 8, "ipv4");
NOT_A_CLIENT.addAddress("0.0.0.0", "ipv4");
NOT_A_CLIENT.addAddress("::1", "ipv6");
NOT_A_CLIENT.addAddress("::", "ipv6");

/** Port of the engine's publicNames(): `__ec` gives `data-ec-`. */
export function attrPrefix(namespace) {
	const ns = NAMESPACE_RE.test(namespace) ? namespace : "__ec";
	const slug = ns.replace(/^_+/, "").toLowerCase().replace(/_/g, "-") || "ec";
	return `data-${slug}-`;
}

/** Configuration of a fresh mock. Every value can be replaced through options or POST /__mock/config. */
export function defaultConfig() {
	return {
		// The install's own site id (a request without `site` belongs to it).
		siteId: "main",
		namespace: "__ec",
		collectPath: "/_/e",
		scriptPath: "/_/e.js",
		// Discovery reports the proxy capability (engine 1.4.0). False: the field is left out, as on 1.3.2.
		proxy: true,
		agentRateLimitPerMinute: 60,
		proxyRateLimitPerMinute: 3000,
		// The real engine only accepts `https` origins on keyed browser posts. Playground serves plain http, so the
		// mock accepts http origins of listed hosts unless this is false.
		allowHttpOrigins: true,
		// A session id seen in a page view can be attached for this long (an alias of a visit lives one day).
		sessionTtlSeconds: 86400,
		// Currency of a value sent without `cur` (the site's default currency setting).
		defaultCurrency: "USD",
		// A new or rotated proxy secret applies after this many seconds (the engine: within 60 s on every
		// isolate); until then proxy/check answers 403 and proxied posts are dropped as proxy_auth.
		proxySecretActivationSeconds: 0,
		// True simulates a registry snapshot older than 10 minutes (storage outage): every secret is refused.
		registryStale: false,
		// Seconds added to the mock's clock, for `ts` window tests.
		clockOffset: 0,
		// Site ids served by another database (`site_not_allowed`).
		remoteSites: [],
		// Client sites: key, hosts, proxy secret. `linked: true` makes a linked host of the install's own site.
		sites: [{ id: "shop", key: TEST_SITE_KEY, hosts: ["shop.example.com", "127.0.0.1", "localhost"], proxySecret: TEST_PROXY_SECRET, paused: false, linked: false }],
		// API keys: token, scopes, sites (empty: every site).
		keys: [
			{ token: TEST_API_KEY, scopes: ["write:events"], sites: ["shop"], revoked: false },
			{ token: TEST_READ_KEY, scopes: ["read:analytics"], sites: [], revoked: false },
		],
		// Page script configuration flags baked into the served script.
		script: { g: "gpc", o: 1, dl: 1, s: 1, f: 1, x: ["pdf", "zip"], m: 1800000, i: [], l: [], r: [] },
	};
}

/** Builds the bot check from the engine's user agent list, or a small fallback list. */
function botClassifier(agents) {
	const rules = (agents ?? []).map((r) => {
		const m = r.match ?? {};
		if (m.mode === "contains") return (ua) => ua.includes(String(m.pattern).toLowerCase());
		let re;
		try {
			re = new RegExp(m.pattern, "i");
		} catch {
			re = null;
		}
		return (ua) => (!m.lit || ua.includes(m.lit)) && !!re && re.test(ua);
	});
	if (!rules.length) for (const p of FALLBACK_BOT_PATTERNS) rules.push((ua) => ua.includes(p));
	return (raw) => {
		const ua = String(raw ?? "").slice(0, 512).toLowerCase();
		if (ua.trim().length < 10) return true;
		if (WEBVIEW_MARKERS.some((m) => ua.includes(m))) return false;
		if (rules.some((test) => test(ua))) return true;
		return GENERIC_BOT_RE.test(ua);
	};
}

function fnv(text) {
	let h = 0x811c9dc5;
	for (let i = 0; i < text.length; i++) h = Math.imul(h ^ text.charCodeAt(i), 0x01000193);
	return (h >>> 0).toString(36);
}

const isObj = (v) => !!v && typeof v === "object" && !Array.isArray(v);
const isSid = (v) => typeof v === "string" && SID_RE.test(v);
const isHitId = (v) => typeof v === "string" && HIT_RE.test(v);
const isInt = (v, min, max) => typeof v === "number" && Number.isInteger(v) && v >= min && v <= max;
const isPath = (v) => typeof v === "string" && v.startsWith("/") && !v.startsWith("//") && v.length <= MAX_URL && !CONTROL_RE.test(v);
const isReferrer = (v) => v === "" || (typeof v === "string" && v.length <= MAX_URL && !CONTROL_RE.test(v) && /^https?:\/\//i.test(v) && URL.canParse(v));
const isReserved = (name) => Object.hasOwn(RESERVED_EVENTS, name);
const isEventName = (v, allowReserved = false) => typeof v === "string" && EVENT_NAME_RE.test(v) && (!v.startsWith("_") || (allowReserved && isReserved(v)));

function cleanProps(p, eventName) {
	if (!isObj(p)) return undefined;
	const only = eventName && isReserved(eventName) ? RESERVED_EVENTS[eventName] : undefined;
	const out = {};
	let n = 0;
	for (const [k, v] of Object.entries(p)) {
		if (n >= 10) break;
		if (only ? k !== only : !PROP_KEY_RE.test(k)) continue;
		if ((typeof v === "string" && v.length <= 128 && !CONTROL_RE.test(v)) || typeof v === "boolean" || (typeof v === "number" && Number.isFinite(v))) {
			out[k] = v;
			n++;
		}
	}
	return n ? out : undefined;
}

/** Port of validateIngest(): a clean body or null. */
export function validateIngest(raw, maxEngagedMs = 7_200_000, normalizeCurrency = (c) => c) {
	if (!isObj(raw) || raw.v !== 1) return null;
	if (raw.sid !== undefined && !isSid(raw.sid)) return null;
	if (raw.k !== undefined && !isSid(raw.k)) return null;
	const base = { v: 1, ...(raw.sid ? { sid: raw.sid } : {}), ...(raw.k ? { k: raw.k } : {}), ...(raw.n === 0 || raw.n === 1 ? { n: raw.n } : {}) };
	switch (raw.t) {
		case "pv":
			if (!isHitId(raw.h) || !isPath(raw.u)) return null;
			if (raw.r !== undefined && !isReferrer(raw.r)) return null;
			if (raw.w !== undefined && !isInt(raw.w, 0, 100_000)) return null;
			return { ...base, t: "pv", h: raw.h, u: raw.u, ...(raw.r ? { r: raw.r } : {}), ...(raw.w !== undefined ? { w: raw.w } : {}), ...(isInt(raw.nt, 0, 2) ? { nt: raw.nt } : {}) };
		case "en":
			if (!isHitId(raw.h) || typeof raw.d !== "number" || !Number.isFinite(raw.d) || raw.d < 0) return null;
			if (raw.s !== undefined && !isInt(raw.s, 0, 100)) return null;
			return { ...base, t: "en", h: raw.h, d: Math.min(Math.round(raw.d), maxEngagedMs) };
		case "ev": {
			if (!isEventName(raw.name, true)) return null;
			if (raw.h !== undefined && !isHitId(raw.h)) return null;
			if (raw.u !== undefined && !isPath(raw.u)) return null;
			const rev = isReserved(raw.name) ? null : validateRevenue(raw, normalizeCurrency);
			const p = cleanProps(raw.p, raw.name);
			return {
				...base,
				t: "ev",
				name: raw.name,
				...(raw.h ? { h: raw.h } : {}),
				...(raw.u ? { u: raw.u } : {}),
				...(p ? { p } : {}),
				...(rev && !("error" in rev) ? rev : {}),
				...(rev && "error" in rev ? { revenueInvalid: true } : {}),
			};
		}
		default:
			return null;
	}
}

/** Port of validateRevenue(). */
function validateRevenue(b, normalizeCurrency) {
	if (b.val === undefined) return null;
	if (typeof b.val !== "number" || !Number.isFinite(b.val) || b.val < 0 || b.val > REVENUE_MAX_VALUE) return { error: "invalid_value" };
	const cur = b.cur === undefined ? undefined : normalizeCurrency(b.cur);
	if (cur === null) return { error: "invalid_currency" };
	if (b.oid !== undefined && (typeof b.oid !== "string" || !OID_RE.test(b.oid))) return { error: "invalid_id" };
	return { val: b.val, ...(cur ? { cur } : {}), ...(b.oid !== undefined ? { oid: b.oid } : {}) };
}

/** The eight 16 bit groups of an IPv6 address (dotted IPv4 tail allowed), or null. */
function v6Groups(ip) {
	let text = ip.toLowerCase();
	const dotted = /(\d{1,3}(?:\.\d{1,3}){3})$/.exec(text);
	let tail = [];
	if (dotted) {
		if (isIP(dotted[1]) !== 4) return null;
		const o = dotted[1].split(".").map(Number);
		tail = [(o[0] << 8) | o[1], (o[2] << 8) | o[3]];
		text = text.slice(0, -dotted[1].length);
		if (text.endsWith("::")) text += "";
		else if (text.endsWith(":")) text = text.slice(0, -1);
	}
	const halves = text.split("::");
	if (halves.length > 2) return null;
	const part = (s) => (s ? s.split(":").map((h) => parseInt(h, 16)) : []);
	const head = part(halves[0]);
	const rest = halves.length === 2 ? part(halves[1]) : [];
	const fill = 8 - tail.length - head.length - rest.length;
	if (halves.length === 1 ? fill !== 0 : fill < 1) return null;
	const g = [...head, ...Array(halves.length === 2 ? fill : 0).fill(0), ...rest, ...tail];
	return g.length === 8 && g.every((n) => Number.isInteger(n) && n >= 0 && n <= 0xffff) ? g : null;
}

/**
 * The address a forwarded value stands for: an IPv4-mapped IPv6 address (`::ffff:a.b.c.d` or its hex form, any
 * spelling of the zero groups) counts as its IPv4 address, as in engine 1.4.0 (`src/core/crypto.ts`).
 */
export function clientAddress(ip) {
	const family = isIP(ip);
	if (family === 4) return { ip, family: "ipv4" };
	if (family !== 6) return null;
	const g = v6Groups(ip);
	if (!g) return null;
	if (g.slice(0, 5).every((n) => n === 0) && g[5] === 0xffff) return { ip: [g[6] >> 8, g[6] & 255, g[7] >> 8, g[7] & 255].join("."), family: "ipv4" };
	return { ip, family: "ipv6" };
}

/**
 * Port of forwardedFacts(): the visitor's address and country from a proxied post, or null. One address of at
 * most 45 characters of hex digits, colons and dots: lists, brackets, ports and zone ids are refused, and so are
 * loopback and unspecified addresses, mapped ones included.
 */
export function forwardedFacts(headers) {
	const ip = String(headers["x-ec-client-ip"] ?? "").trim();
	if (!ip || ip.length > 45 || !/^[0-9a-fA-F:.]+$/.test(ip)) return null;
	const addr = clientAddress(ip);
	if (!addr) return null;
	if (NOT_A_CLIENT.check(addr.ip, addr.family)) return null;
	const country = String(headers["x-ec-country"] ?? "").trim().toUpperCase();
	return { ip, country: /^[A-Z]{2}$/.test(country) && country !== "XX" ? country : null };
}

/**
 * Creates a mock engine.
 *
 * @param {{ engine?: ReturnType<typeof loadEngine>, config?: object, quiet?: boolean }} opts
 */
export function createMockEngine(opts = {}) {
	const engine = opts.engine ?? loadEngine();
	const isBot = botClassifier(engine.agents);
	const currencyExp = new Map((engine.currencies ?? []).map((c) => [c.code, c.exp]));
	const normalizeCurrency = (input) => {
		if (typeof input !== "string") return null;
		const c = input.trim().toUpperCase();
		if (!/^[A-Z]{3}$/.test(c)) return null;
		return currencyExp.size === 0 || currencyExp.has(c) ? c : null;
	};
	const roundMinor = (v, cur) => {
		const f = 10 ** (currencyExp.get(cur) ?? 2);
		return Math.round(v * f) / f;
	};
	const initial = { ...defaultConfig(), ...(opts.config ?? {}) };
	let config = structuredClone(initial);

	const state = {
		seq: 0,
		log: [],
		hits: [],
		events: [],
		orders: new Map(),
		sessions: new Map(),
		faults: new Map(),
		rate: new Map(),
		proxyCounters: new Map(),
		// Per site: the proxy secret last seen and when it was set.
		secretSince: new Map(),
	};
	const now = () => Math.floor(Date.now() / 1000) + Number(config.clockOffset || 0);
	/** Secrets of the starting configuration count as created long ago. */
	const markSecrets = (at) => {
		for (const s of config.sites) {
			const seen = state.secretSince.get(s.id);
			if (!seen || seen.secret !== s.proxySecret) state.secretSince.set(s.id, { secret: s.proxySecret, at });
		}
	};
	markSecrets(Number.NEGATIVE_INFINITY);
	/** The site's proxy secret when it is set, active and the registry snapshot is fresh; else null. */
	const activeSecret = (rec) => {
		if (!rec?.proxySecret || config.registryStale) return null;
		const seen = state.secretSince.get(rec.id);
		if (!seen || seen.secret !== rec.proxySecret) return null;
		return now() - seen.at >= Number(config.proxySecretActivationSeconds || 0) ? rec.proxySecret : null;
	};

	function reset(keepConfig = false) {
		state.log.length = 0;
		state.hits.length = 0;
		state.events.length = 0;
		state.orders.clear();
		state.sessions.clear();
		state.faults.clear();
		state.rate.clear();
		state.proxyCounters.clear();
		if (!keepConfig) {
			config = structuredClone(initial);
			state.secretSince.clear();
			markSecrets(Number.NEGATIVE_INFINITY);
		}
	}

	const scriptCache = { key: "", body: "", etag: "" };
	function scriptBody() {
		const cfg = { c: config.collectPath, n: config.namespace, a: attrPrefix(config.namespace), ...config.script };
		const key = JSON.stringify(cfg);
		if (scriptCache.key !== key) {
			scriptCache.key = key;
			scriptCache.body = engine.pageScript.replace("__CFG__", () => key.replace(/</g, "\\u003c"));
			scriptCache.etag = `"${fnv(scriptCache.body)}"`;
		}
		return scriptCache;
	}

	// Per key sliding window of 60 seconds (src/keys/ratelimit.ts): 0 when allowed, else seconds to wait.
	function rateWait(id, limit) {
		const ms = now() * 1000;
		const list = (state.rate.get(id) ?? []).filter((t) => t > ms - 60_000);
		if (list.length >= limit) {
			state.rate.set(id, list);
			return Math.max(1, Math.ceil((list[0] + 60_000 - ms) / 1000));
		}
		list.push(ms);
		state.rate.set(id, list);
		return 0;
	}

	function verifyKey(header) {
		const m = TOKEN_RE.exec(String(header ?? "").trim());
		if (!m) return null;
		const key = config.keys.find((k) => k.token === `${m[1]}.${m[2]}`);
		if (!key || key.revoked) return null;
		return { id: m[1], scopes: key.scopes ?? [], sites: key.sites ?? [] };
	}

	const siteByKey = (k) => config.sites.find((s) => s.key === k);

	function send(res, status, body, headers = {}) {
		const text = body === undefined || body === null ? "" : typeof body === "string" ? body : JSON.stringify(body);
		const h = { ...headers };
		if (text && !Object.keys(h).some((k) => k.toLowerCase() === "content-type")) h["content-type"] = "application/json; charset=utf-8";
		res.writeHead(status, h);
		res.end(text);
		return { status, body: typeof body === "string" ? undefined : body };
	}
	const cors = { "access-control-allow-origin": "*" };

	// ── keyed agent API ─────────────────────────────────────────────────────────
	function agentRoute(req, res, url, input) {
		const name = url.pathname.slice(API_BASE.length);
		const declared = { "agent/v1/events": { method: "POST", scope: "write:events" }, "agent/v1/openapi.json": { method: "GET", scope: null } }[name];
		const key = declared && declared.method === req.method ? verifyKey(req.headers["x-api-key"]) : null;
		if (!declared || declared.method !== req.method || !key) return { ...send(res, 404, {}), note: "not_found" };
		const wait = rateWait(key.id, config.agentRateLimitPerMinute);
		if (wait) return { ...send(res, 429, { ok: false, error: "rate_limited", message: `More than ${config.agentRateLimitPerMinute} requests per minute.` }, { "retry-after": String(wait) }), note: "rate_limited" };
		if (declared.scope && !key.scopes.includes(declared.scope)) return { ...send(res, 404, {}), note: "scope" };
		const asked = isObj(input) && typeof input.site === "string" && input.site ? input.site : undefined;
		const requested = asked ?? config.siteId;
		const siteless = name === "agent/v1/openapi.json";
		if (!siteless && key.sites.length && !key.sites.includes(requested)) return { ...send(res, 404, {}), note: "site_restricted" };
		const fail = (status, error, message) => ({ ...send(res, status, { ok: false, error, message }), note: error });
		if (config.remoteSites.includes(requested)) return fail(400, "site_not_allowed", "The agent API serves the sites of this database only; ask the connected site itself.");
		let site = config.siteId;
		if (requested !== config.siteId) {
			const client = config.sites.find((s) => s.id === requested);
			if (!client) return fail(400, "unknown_site", `Unknown site ${requested.slice(0, 32)}.`);
			if (client.linked) return fail(400, "unknown_site", `The site ${requested} is linked to ${config.siteId}: its data is ${config.siteId}'s, use that id.`);
			site = client.id;
		}
		if (name === "agent/v1/openapi.json") {
			const doc = engine.openapi ?? minimalOpenApi(engine.version);
			return send(res, 200, doc);
		}
		// EventsBody: strict object { site?, events: 1 to 20 items }.
		const okBody =
			isObj(input) &&
			Object.keys(input).every((k) => k === "site" || k === "events") &&
			(input.site === undefined || (typeof input.site === "string" && SITE_ID_RE.test(input.site))) &&
			Array.isArray(input.events) &&
			input.events.length >= 1 &&
			input.events.length <= AGENT_EVENTS_MAX_PER_CALL;
		if (!okBody) return fail(400, "invalid_body", "Send an object with an events array of 1 to 20 items.");
		const data = recordAgentEvents(site, input.events);
		const t = now();
		return { ...send(res, 200, { ok: true, data, meta: { site, from: null, to: null, generatedAt: new Date(t * 1000).toISOString(), truncated: false } }), note: "events" };
	}

	function checkItem(raw, index, t) {
		if (!isObj(raw)) return "invalid_name";
		const name = raw.name;
		if (typeof name === "string" && isReserved(name)) return "reserved_name";
		if (!isEventName(name)) return typeof name === "string" && name.startsWith("_") ? "reserved_name" : "invalid_name";
		if (raw.void !== undefined) {
			if (raw.void !== true || raw.val !== undefined) return "invalid_value";
			if (typeof raw.oid !== "string" || !OID_RE.test(raw.oid)) return "invalid_id";
			return { index, name, ts: t, sid: null, u: undefined, props: null, val: null, cur: null, oid: raw.oid, void: true };
		}
		const ts = raw.ts === undefined ? t : raw.ts;
		const badTs = typeof ts !== "number" || !Number.isInteger(ts) || ts < t - AGENT_EVENT_MAX_AGE_DAYS * 86_400 || ts > t + FUTURE_SKEW_S;
		if (raw.refund !== undefined) {
			const amount = raw.refund;
			if (raw.val !== undefined || typeof amount !== "number" || !Number.isFinite(amount) || amount <= 0 || amount > REVENUE_MAX_VALUE) return "invalid_value";
			if (typeof raw.oid !== "string" || !OID_RE.test(raw.oid) || typeof raw.rid !== "string" || !OID_RE.test(raw.rid)) return "invalid_id";
			const cur = raw.cur === undefined ? null : normalizeCurrency(raw.cur);
			if (raw.cur !== undefined && !cur) return "invalid_currency";
			if (badTs) return "invalid_ts";
			return { index, name, ts, sid: null, u: undefined, props: null, val: null, cur, oid: raw.oid, refund: { amount, rid: raw.rid } };
		}
		const rev = validateRevenue(raw, normalizeCurrency);
		if (rev && "error" in rev) return rev.error;
		if (badTs) return "invalid_ts";
		if (raw.sid !== undefined && !isSid(raw.sid)) return "invalid_sid";
		if (raw.u !== undefined && !isPath(raw.u)) return "invalid_path";
		const p = cleanProps(raw.p, name);
		return { index, name, ts, sid: raw.sid ?? null, u: raw.u, props: p ?? null, val: rev ? rev.val : null, cur: rev?.cur ?? null, oid: rev?.oid };
	}

	/** Port of recordAgentEvents(): the same per item results; orders, refunds and voids are kept in memory. */
	function recordAgentEvents(site, events) {
		const t = now();
		const rejected = [];
		const items = [];
		events.slice(0, AGENT_EVENTS_MAX_PER_CALL).forEach((raw, i) => {
			const r = checkItem(raw, i, t);
			if (typeof r === "string") rejected.push({ index: i, reason: r });
			else items.push(r);
		});
		const attached = [];
		for (const x of items) {
			const session = x.sid ? sessionFor(site, x.sid, t) : null;
			if (x.sid && !session) rejected.push({ index: x.index, reason: "invalid_sid" });
			else attached.push({ ...x, session });
		}
		const ids = attached.map((x) => ((x.val !== null || x.void || x.refund) && x.oid ? `${site}|${x.name}|${x.oid}` : null));
		// Orders stored before this call: a purchase and its refund or void in one call do not see each other.
		const stored = new Map(
			ids
				.filter((id) => id && state.orders.has(id))
				.map((id) => {
					const o = state.orders.get(id);
					return [id, { ...o, refunds: new Map([...o.refunds].map(([rid, r]) => [rid, Number(r.amount ?? 0)])) }];
				}),
		);
		let accepted = 0;
		let duplicates = 0;
		const pending = new Map();
		attached.forEach((x, i) => {
			const orderId = ids[i];
			if (x.refund) {
				const o = stored.get(orderId);
				if (!o) return void rejected.push({ index: x.index, reason: "unknown_order" });
				if (o.refunds.has(x.refund.rid)) return void duplicates++;
				if (o.val === null || !o.cur) return void rejected.push({ index: x.index, reason: "refund_exceeds_order" });
				if (x.cur && x.cur !== o.cur) return void rejected.push({ index: x.index, reason: "currency_mismatch" });
				if (x.ts < o.ts) return void rejected.push({ index: x.index, reason: "invalid_ts" });
				const amount = roundMinor(x.refund.amount, o.cur);
				if (amount <= 0) return void rejected.push({ index: x.index, reason: "invalid_value" });
				const total = [...o.refunds.values()].reduce((a, b) => a + b, 0) + amount;
				if (roundMinor(total, o.cur) > roundMinor(o.val, o.cur)) return void rejected.push({ index: x.index, reason: "refund_exceeds_order" });
				o.refunds.set(x.refund.rid, amount);
				state.orders.get(orderId).refunds.set(x.refund.rid, { amount, ts: x.ts, cur: o.cur });
				state.events.push({ kind: "refund", site, name: x.name, oid: x.oid, rid: x.refund.rid, val: -amount, cur: o.cur, ts: x.ts, sid: o.sid });
				return void accepted++;
			}
			if (x.void && !stored.has(orderId)) return void rejected.push({ index: x.index, reason: "unknown_order" });
			const cur = x.val === null ? null : (x.cur ?? config.defaultCurrency);
			const sid = x.session?.sid ?? null;
			if (x.void) {
				const o = state.orders.get(orderId);
				o.val = null;
				o.cur = null;
				o.voided = true;
				for (const r of o.refunds.values()) r.amount = null;
				state.events.push({ kind: "void", site, name: x.name, oid: x.oid, ts: x.ts });
				return void duplicates++;
			}
			if (orderId) {
				const val = x.val === null || !cur ? null : roundMinor(x.val, cur);
				const earlier = pending.get(orderId);
				if (earlier) {
					earlier.val = val;
					earlier.cur = cur;
					earlier.sid = earlier.sid ?? sid;
					return void duplicates++;
				}
				const existing = state.orders.get(orderId);
				if (existing) {
					existing.val = val;
					existing.cur = cur;
					existing.sid = existing.sid ?? sid;
					existing.reposts++;
					pending.set(orderId, existing);
					state.events.push({ kind: "order_repeat", site, name: x.name, oid: x.oid, val, cur, sid, ts: x.ts });
					return void duplicates++;
				}
				const row = { site, name: x.name, oid: x.oid, val, cur, sid, ts: x.ts, props: x.props, u: x.u ?? null, voided: false, reposts: 0, refunds: new Map() };
				state.orders.set(orderId, row);
				pending.set(orderId, row);
				state.events.push({ kind: "order", site, name: x.name, oid: x.oid, val, cur, sid, ts: x.ts, props: x.props });
				return void accepted++;
			}
			state.events.push({ kind: "event", site, name: x.name, sid, ts: x.ts, props: x.props, u: x.u ?? null, val: null, cur: null });
			accepted++;
		});
		return { accepted, duplicates, rejected: rejected.sort((a, b) => a.index - b.index) };
	}

	function sessionFor(site, sid, t) {
		const s = state.sessions.get(sid);
		if (!s || s.site !== site) return null;
		return t - s.at <= config.sessionTtlSeconds ? s : null;
	}

	// ── public event route ──────────────────────────────────────────────────────
	function inRoute(req, res, url, text) {
		if (req.method === "OPTIONS") {
			// The preflight allows only content-type, so a browser can never send the proxy secret.
			return send(res, 204, null, { ...cors, "access-control-allow-methods": "POST", "access-control-allow-headers": "content-type", "access-control-max-age": "86400" });
		}
		if (req.method !== "POST") return send(res, 405, null, { ...cors, allow: "POST, OPTIONS" });
		if (Buffer.byteLength(text) > IN_MAX_BYTES) return { ...send(res, 413, null, cors), drop: "too_large" };
		const drop = (reason, status = 204, headers = {}) => ({ ...send(res, status, null, { ...cors, ...headers }), drop: reason });
		if (isBot(req.headers["user-agent"])) return drop("bot");
		let parsed = null;
		try {
			parsed = JSON.parse(text);
		} catch {
			parsed = null;
		}
		const body = validateIngest(parsed, config.script.m, normalizeCurrency);
		if (!body) return drop("invalid");
		const origin = req.headers.origin;
		const own = `http://${req.headers.host}`;
		let site = null;
		let host = null;
		if (!body.k) {
			if (origin && origin !== own) return drop("origin_rejected");
		} else {
			const rec = siteByKey(body.k);
			if (!rec) return drop("unknown_key");
			const okScheme = typeof origin === "string" && (origin.startsWith("https://") || (config.allowHttpOrigins && origin.startsWith("http://")));
			host = okScheme && URL.canParse(origin) ? new URL(origin).hostname : null;
			if (!host || origin === own || !rec.hosts.includes(host)) return drop("origin_rejected");
			if (rec.paused) return drop("site_paused");
			site = rec;
		}
		const proxyKey = req.headers["x-ec-proxy-key"];
		let fwd = null;
		if (proxyKey !== undefined) {
			const rec = body.k ? siteByKey(body.k) : undefined;
			const secret = String(proxyKey).trim();
			const active = activeSecret(rec);
			if (!rec || !SECRET_RE.test(secret) || !active || secret !== active) return drop("proxy_auth");
			const t = now();
			const k = `${rec.id}|${Math.floor(t / 60)}`;
			const n = (state.proxyCounters.get(k) ?? 0) + 1;
			state.proxyCounters.set(k, n);
			if (n > config.proxyRateLimitPerMinute) return drop("proxy_rate", 503, { "content-type": "text/plain", "retry-after": String(60 - (t % 60)) });
			fwd = forwardedFacts(req.headers);
			if (!fwd) return drop("invalid");
		}
		const siteId = site && !site.linked ? site.id : config.siteId;
		const t = now();
		const hit = {
			site: siteId,
			t: body.t,
			at: t,
			sid: body.sid ?? null,
			k: body.k ?? null,
			h: body.h ?? null,
			u: body.u ?? null,
			name: body.name ?? null,
			p: body.p ?? null,
			val: body.val ?? null,
			cur: body.cur ?? null,
			oid: body.oid ?? null,
			n: body.n ?? null,
			nt: body.nt ?? null,
			origin: origin ?? null,
			host,
			ua: req.headers["user-agent"] ?? "",
			proxied: !!fwd,
			ip: fwd ? fwd.ip : req.socket.remoteAddress,
			country: fwd ? fwd.country : null,
		};
		state.hits.push(hit);
		if (body.t === "pv" && body.sid && !state.sessions.has(body.sid)) state.sessions.set(body.sid, { sid: body.sid, site: siteId, at: t });
		return { ...send(res, 204, null, cors), stored: body.t };
	}

	// ── control API ─────────────────────────────────────────────────────────────
	function snapshot() {
		return {
			config,
			hits: state.hits,
			events: state.events,
			orders: [...state.orders.values()].map((o) => ({ ...o, refunds: [...o.refunds.entries()].map(([rid, r]) => ({ rid, ...r })) })),
			sessions: [...state.sessions.values()],
			engine: { version: engine.version, source: engine.source, openapi: !!engine.openapi, agents: engine.agents?.length ?? 0, currencies: engine.currencies?.length ?? 0, currencyCodes: (engine.currencies ?? []).map((c) => c.code) },
		};
	}

	function control(req, res, url, input) {
		const what = url.pathname.slice("/__mock/".length);
		if (what === "log" && req.method === "GET") {
			const since = Number(url.searchParams.get("since") || 0);
			const path = url.searchParams.get("path");
			return send(res, 200, state.log.filter((e) => e.seq > since && (!path || e.path === path)));
		}
		if (what === "state" && req.method === "GET") return send(res, 200, snapshot());
		if (what === "reset" && req.method === "POST") {
			reset(isObj(input) && input.keepConfig === true);
			return send(res, 200, { ok: true });
		}
		if (what === "config" && req.method === "POST") {
			if (!isObj(input)) return send(res, 400, { ok: false });
			config = { ...config, ...structuredClone(input) };
			// A secret that is new or changed by this call is created now: it applies after the activation delay.
			markSecrets(now());
			return send(res, 200, config);
		}
		if (what === "config" && req.method === "GET") return send(res, 200, config);
		if (what === "faults" && req.method === "POST") {
			// { route: "events" | "in" | "contract" | "script" | "proxy-check" | "openapi", responses: [{ status, headers, body, delayMs, hangup }] }
			if (!isObj(input) || typeof input.route !== "string" || !Array.isArray(input.responses)) return send(res, 400, { ok: false });
			state.faults.set(input.route, [...(state.faults.get(input.route) ?? []), ...input.responses]);
			return send(res, 200, { ok: true, pending: state.faults.get(input.route).length });
		}
		if (what === "sessions" && req.method === "POST") {
			// { sid, site?, ageSeconds? }: a session the keyed endpoint can attach to.
			if (!isObj(input) || !isSid(input.sid)) return send(res, 400, { ok: false });
			state.sessions.set(input.sid, { sid: input.sid, site: input.site ?? config.sites[0]?.id ?? config.siteId, at: now() - Number(input.ageSeconds || 0) });
			return send(res, 200, { ok: true });
		}
		return send(res, 404, { ok: false });
	}

	function routeOf(path) {
		if (path === PATHS.contract) return "contract";
		if (path === PATHS.proxyCheck) return "proxy-check";
		if (path === PATHS.events) return "events";
		if (path === PATHS.openapi) return "openapi";
		if (path === config.scriptPath) return "script";
		if (path === config.collectPath) return "in";
		return null;
	}

	function handle(req, res, raw) {
		const url = new URL(req.url, "http://mock.invalid");
		const text = raw.toString("utf8");
		let input = null;
		if (req.method === "GET") input = Object.fromEntries(url.searchParams);
		else if (text) {
			try {
				input = JSON.parse(text);
			} catch {
				input = null;
			}
		}
		if (url.pathname.startsWith("/__mock/")) return void control(req, res, url, input);
		if (url.pathname === "/ping") return void send(res, 200, "pong", { "content-type": "text/plain" });

		const route = routeOf(url.pathname);
		const entry = {
			seq: ++state.seq,
			at: Date.now(),
			method: req.method,
			path: url.pathname,
			query: url.search,
			route,
			headers: { ...req.headers },
			body: text.length > 65536 ? text.slice(0, 65536) : text,
		};
		state.log.push(entry);
		if (state.log.length > 20000) state.log.shift();

		const fault = route ? state.faults.get(route)?.shift() : undefined;
		if (fault?.after) {
			// The request is handled and stored as usual, then the answer is replaced: the engine kept the data but the
			// caller sees a failure (a lost answer), so a retry must be idempotent.
			entry.fault = "after";
			const sink = { writeHead() {}, end() {}, setHeader() {}, headersSent: false };
			const out = routeRequest(route, req, sink, url, text, input);
			entry.handled = { status: out?.status, note: out?.note, response: out?.body };
			const respond = () => {
				if (fault.hangup) {
					entry.status = 0;
					return req.socket.destroy();
				}
				entry.status = send(res, fault.status ?? 503, fault.body ?? null, fault.headers ?? {}).status;
			};
			if (fault.delayMs) setTimeout(respond, fault.delayMs);
			else respond();
			return;
		}
		if (fault) {
			entry.fault = true;
			const respond = () => {
				if (fault.hangup) {
					entry.status = 0;
					return req.socket.destroy();
				}
				const r = send(res, fault.status ?? 503, fault.body ?? null, { ...(route === "in" ? cors : {}), ...(fault.headers ?? {}) });
				entry.status = r.status;
			};
			if (fault.delayMs) setTimeout(respond, fault.delayMs);
			else respond();
			return;
		}

		const out = routeRequest(route, req, res, url, text, input);
		entry.status = out?.status;
		if (out?.drop) entry.drop = out.drop;
		if (out?.stored) entry.stored = out.stored;
		if (out?.note) entry.note = out.note;
		if (out?.body !== undefined) entry.response = out.body;
	}

	function routeRequest(route, req, res, url, text, input) {
		let out;
		switch (route) {
			case "contract":
				if (req.method !== "GET") out = send(res, 404, {});
				else
					out = send(
						res,
						200,
						{ v: 1, pluginId: "cookieless-analytics", collectPath: config.collectPath, scriptPath: config.scriptPath, namespace: config.namespace, ...(config.proxy ? { proxy: true } : {}) },
						{ "cache-control": "public, max-age=60", ...cors },
					);
				break;
			case "script": {
				if (req.method !== "GET" && req.method !== "HEAD") {
					out = send(res, 405, null);
					break;
				}
				const s = scriptBody();
				const headers = { "content-type": "text/javascript; charset=utf-8", "cache-control": "public, max-age=3600", etag: s.etag, "x-content-type-options": "nosniff", ...cors };
				if (req.headers["if-none-match"] === s.etag) out = send(res, 304, null, headers);
				else {
					res.writeHead(200, headers);
					res.end(req.method === "HEAD" ? undefined : s.body);
					out = { status: 200 };
				}
				break;
			}
			case "in":
				out = inRoute(req, res, url, text);
				break;
			case "proxy-check": {
				if (req.method !== "GET") {
					out = send(res, 404, {});
					break;
				}
				const k = url.searchParams.get("k");
				const rec = typeof k === "string" && SID_RE.test(k) ? siteByKey(k) : undefined;
				const secret = String(req.headers["x-ec-proxy-key"] ?? "").trim();
				const active = activeSecret(rec);
				const ok = !!active && SECRET_RE.test(secret) && secret === active;
				out = send(res, ok ? 200 : 403, { v: 1, ok }, { "cache-control": "private, no-store" });
				break;
			}
			case "events":
			case "openapi":
				out = agentRoute(req, res, url, input);
				break;
			default:
				if (url.pathname.startsWith(API_BASE)) out = send(res, 404, {});
				else out = send(res, 404, null, cors);
		}
		return out;
	}

	const server = createServer((req, res) => {
		const chunks = [];
		let size = 0;
		req.on("data", (c) => {
			size += c.length;
			if (size <= 1_048_576) chunks.push(c);
		});
		req.on("end", () => {
			try {
				handle(req, res, Buffer.concat(chunks));
			} catch (err) {
				if (!opts.quiet) console.error("mock engine error:", err);
				if (!res.headersSent) send(res, 500, { ok: false, error: "mock_error" });
			}
		});
	});

	return {
		server,
		engine,
		get config() {
			return config;
		},
		state,
		snapshot,
		reset,
		listen(port = 8787, host = "127.0.0.1") {
			return new Promise((resolveListen, reject) => {
				server.once("error", reject);
				server.listen(port, host, () => resolveListen(`http://${host}:${server.address().port}`));
			});
		},
		close() {
			return new Promise((r) => {
				server.closeAllConnections?.();
				server.close(() => r());
			});
		},
	};
}

/** A minimal OpenAPI document, used only when the engine's own document is not available. */
function minimalOpenApi(version) {
	return {
		openapi: "3.1.0",
		info: { title: "Cookieless Analytics agent API (mock, minimal)", version: version ?? "unknown" },
		"x-mock-minimal": true,
		servers: [{ url: API_BASE.replace(/\/$/, "") }],
		paths: { "/agent/v1/events": { post: { operationId: "post_events", "x-scope": "write:events" } }, "/agent/v1/openapi.json": { get: { operationId: "get_openapi_json", "x-scope": "any" } } },
	};
}

/** A random 20 character id in the engine's alphabet, for synthetic session ids in tests. */
export function randomSid() {
	const abc = "abcdefghijklmnopqrstuvwxyz0123456789";
	return [...randomBytes(20)].map((b) => abc[b % 36]).join("");
}

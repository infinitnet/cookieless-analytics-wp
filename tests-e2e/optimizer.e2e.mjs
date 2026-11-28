// Page optimizers in a real browser (plan 6, 10 "Page optimizers that delay or combine scripts"): the test must-use
// plugin cawp-test-optimizer.php rewrites the finished page the way optimizers do (defer every script, async
// instead of defer, scripts moved to the footer, a version query on every script URL, data attributes stripped,
// scripts held until the first interaction with and without honoring the exclusion attributes). For each, the
// page view and the footer queue's event (`cache_probe`, pushed through Plugin::page_queue()) must arrive at the
// mock engine once, with the page's session. No third-party plugin is installed; what this does not cover is
// listed in docs/compatibility.md.
import assert from "node:assert/strict";
import { after, before, describe, test } from "node:test";
import { engineTags, fixture, mock, PENDING_LANE_A, pending, probe, requireRunner, tags, WP } from "../tools/lib/site.mjs";
import { launch, NAV, scriptView } from "./lib/browser.mjs";
import { loadCounted } from "./lib/flows.mjs";

requireRunner();
const info = await probe();
const noFront = info.features.frontend && info.features.script_tag ? "" : `${PENDING_LANE_A} (Frontend\\Boot or Frontend\\ScriptTag missing)`;
let b;

before(async () => {
	await mock.config({ namespace: "__ec", proxy: true });
	b = await launch();
});
after(() => b?.close());

const cookiesFor = (modes) => [
	{ name: "cawp_test_probe", value: "1", url: WP },
	...(modes.length ? [{ name: "cawp_test_optimizer", value: modes.join(","), url: WP }] : []),
];

/** The page as the server sent it (after the simulated optimizer), fetched without a browser. */
async function served(modes) {
	const cookie = cookiesFor(modes)
		.map((c) => `${c.name}=${c.value}`)
		.join("; ");
	const r = await fetch(`${WP}/`, { headers: { cookie }, signal: AbortSignal.timeout(300_000) });
	return r.text();
}

const probes = (st, sid) => st.hits.filter((h) => h.t === "ev" && h.name === "cache_probe" && (!sid || h.sid === sid));

/** Waits for the probe event of the session; returns the count once it has stayed for a second. */
async function probeCount(sid) {
	const st = await mock.waitFor((s) => probes(s, sid).length > 0 && s);
	assert.ok(st, "the footer queue's event reached the mock engine");
	await new Promise((r) => setTimeout(r, 1500));
	return probes(await mock.state(), sid).length;
}

async function withPage(modes, fn) {
	const ctx = await b.context();
	await ctx.addCookies(cookiesFor(modes));
	try {
		return await fn(await ctx.newPage());
	} finally {
		await ctx.close();
	}
}

const CASES = [
	{ modes: [], label: "no optimizer", html: (tag) => assert.ok("defer" in tag.attrs) },
	{ modes: ["defer-all"], label: "defer every script", html: (tag) => assert.ok("defer" in tag.attrs && !("data-wp-strategy" in tag.attrs)) },
	{ modes: ["async"], label: "async instead of defer", html: (tag) => assert.ok("async" in tag.attrs && !("defer" in tag.attrs)) },
	{
		modes: ["footer"],
		label: "scripts moved to the footer, after the queue block",
		html: (tag, page) => {
			const block = tags(page, "script").find((s) => s.attrs.id === "cawp-q-js-after");
			assert.ok(block, "footer queue block printed");
			assert.ok(tag.at > page.indexOf("</head>") && tag.at > block.at, "engine tag after the footer block");
		},
	},
	{ modes: ["query"], label: "version query appended to the script URL", html: (tag) => assert.match(tag.attrs.src.replace(/&#038;|&amp;/g, "&"), /[?&]k=[a-z0-9]{20}&ver=9\.9$/) },
	{ modes: ["strip-data"], label: "data attributes stripped from script tags", html: (tag) => assert.deepEqual(Object.keys(tag.attrs).filter((a) => a.startsWith("data-")), []) },
	{
		modes: ["delay"],
		label: "scripts held until the first interaction, exclusions honored",
		html: (tag, page) => {
			assert.notEqual(tag.attrs.type, "cawp/delayed", "the engine tag is not delayed");
			assert.ok(tags(page, "script").some((s) => s.attrs.type === "cawp/delayed"), "another script is delayed");
			assert.notEqual(tags(page, "script").find((s) => s.attrs.id === "cawp-q-js-after")?.attrs.type, "cawp/delayed", "the queue block is not delayed");
		},
	},
	{ modes: ["footer", "async", "query", "strip-data"], label: "footer, async, version query and stripped data attributes together", html: (tag) => assert.ok("async" in tag.attrs) },
];

describe("page optimizers: page view and footer queue arrive once", () => {
	for (const c of CASES) {
		test(c.label, async (t) => {
			if (noFront) return void pending(t, noFront);
			await fixture("configure", {});
			const page = await served(c.modes);
			const found = engineTags(page);
			assert.equal(found.length, 1, "one engine tag after the rewrite");
			c.html(found[0], page);
			await mock.reset(true);
			await withPage(c.modes, async (p) => {
				const { view } = await loadCounted(p, `${WP}/`);
				assert.equal(await probeCount(view.sid), 1, "the footer queue's event arrived once");
				if (c.modes.includes("delay")) assert.equal(await p.evaluate(() => window.cawpTestOther), undefined, "the other script is still waiting for an interaction");
			});
			const st = await mock.state();
			assert.equal(probes(st).length, 1, "no second copy under another session");
			assert.equal((await mock.log()).filter((e) => e.route === "script").length, 1, "script requested once");
		});
	}

	test("scripts held until the first interaction, exclusions ignored: counted after the interaction", async (t) => {
		if (noFront) return void pending(t, noFront);
		await fixture("configure", {});
		const page = await served(["delay-all"]);
		assert.equal(engineTags(page).length, 0, "the engine tag became a delayed script");
		await mock.reset(true);
		await withPage(["delay-all"], async (p) => {
			await p.goto(`${WP}/`, NAV);
			// The negative wait: long enough for a page view and its first retry to arrive.
			await p.waitForTimeout(8000);
			assert.equal((await mock.state()).hits.length, 0, "nothing is sent before an interaction");
			await p.mouse.move(200, 200);
			await p.mouse.move(260, 240);
			const st = await mock.waitFor((s) => s.hits.some((h) => h.t === "pv") && s);
			assert.ok(st, "page view after the interaction");
			const view = await scriptView(p);
			assert.equal(st.hits.find((h) => h.t === "pv").k, "abcdefghij0123456789", "the key survived the re-inserted tag");
			assert.equal(await probeCount(view.sid), 1, "the queued event arrived once, with the page's session");
		});
	});
});

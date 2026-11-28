// Script tag on real Playground pages, fetched over HTTP (plan 4.1, 8 layer 2): printed once in the head of a
// block theme and of a classic theme, with `defer`, `?k=` and the optimizer exclusion attributes; every exclusion;
// the edge rule and proxy fallbacks; nothing requested from the plugin directory. Pending until lane A merges.
import assert from "node:assert/strict";
import { before, describe, test } from "node:test";
import { TEST_PROXY_SECRET, TEST_SITE_KEY } from "../../../tools/mock-engine/mock-engine.mjs";
import { ADMIN, engineTags, fixture, login, MOCK, mock, neutral, page, PENDING_LANE_A, pending, PLUGIN_DIR_PATH, probe, requireRunner, SUBSCRIBER, tags, WP } from "../../../tools/lib/site.mjs";

requireRunner();
const info = await probe();
const missing = info.features.frontend && info.features.script_tag ? "" : `${PENDING_LANE_A} (Frontend\\Boot or Frontend\\ScriptTag missing)`;
const KEY = TEST_SITE_KEY;
const THEMES = [
	{ label: "block theme", theme: "" },
	{ label: "classic theme", theme: "cawp-classic" },
];
let pages = {};

before(async () => {
	pages = await fixture("pages");
	await mock.config({ proxy: true, namespace: "__ec" });
});

const configure = (args = {}) => fixture("configure", args);
const pathOf = (url) => new URL(url).pathname;

describe("script tag", () => {
	for (const { label, theme } of THEMES) {
		test(`printed once in the head, defer, ?k= (${label})`, async (t) => {
			if (missing) return void pending(t, missing);
			await configure();
			const { html, status } = await page("/", { theme });
			assert.equal(status, 200);
			const found = engineTags(html);
			assert.equal(found.length, 1, `engine tags: ${found.map((x) => x.raw).join(" | ")}`);
			const tag = found[0];
			const src = new URL(tag.attrs.src.replace(/&amp;/g, "&"));
			assert.equal(src.origin, MOCK, "direct mode loads from the engine origin");
			assert.equal(src.searchParams.get("k"), KEY);
			assert.ok(tag.at < html.indexOf("</head>"), "tag is in the head");
			assert.ok("defer" in tag.attrs, "defer attribute");
			assert.equal(tag.attrs["data-wp-strategy"], "defer");
			assert.equal(tag.attrs["data-no-optimize"], "1");
			assert.equal(tag.attrs["data-no-minify"], "1");
			assert.equal(tag.attrs["data-cfasync"], "false");
			assert.ok(/-js$/.test(tag.attrs.id ?? ""), `id ${tag.attrs.id}`);
			assert.deepEqual(neutral(tag.attrs.id), [], "handle avoids blocked words");
			assert.ok(!("async" in tag.attrs), "no async next to defer");
		});

		test(`preconnect to the engine origin in direct mode (${label})`, async (t) => {
			if (missing) return void pending(t, missing);
			await configure();
			const { html } = await page("/", { theme });
			// wp_resource_hints() prints scheme and host only, so the mock's port is not part of the hint.
			const engine = new URL(MOCK);
			const preconnects = tags(html, "link").filter((l) => /preconnect/.test(l.attrs.rel ?? ""));
			const hints = preconnects.filter((l) => {
				const href = (l.attrs.href ?? "").replace(/\/$/, "");
				return href === MOCK || href === `${engine.protocol}//${engine.hostname}`;
			});
			assert.equal(hints.length, 1, `one preconnect hint to the engine; found ${preconnects.map((l) => l.raw).join(" | ") || "none"}`);
		});

		test(`nothing requested from the plugin directory on the front end (${label})`, async (t) => {
			if (missing) return void pending(t, missing);
			await configure();
			for (const path of ["/", ...Object.values(pages).map(pathOf)]) {
				const { html } = await page(path, { theme });
				assert.ok(!html.includes(PLUGIN_DIR_PATH), `${path} references ${PLUGIN_DIR_PATH}`);
			}
		});
	}
});

describe("exclusions", () => {
	test("not configured: no tag", async (t) => {
		if (missing) return void pending(t, missing);
		await fixture("reset");
		assert.equal(engineTags((await page("/")).html).length, 0);
	});
	test("print the script tag off: no tag", async (t) => {
		if (missing) return void pending(t, missing);
		await configure({ settings: { print_tag: false } });
		assert.equal(engineTags((await page("/")).html).length, 0);
	});
	test("filter cawp_print_tag false: no tag", async (t) => {
		if (missing) return void pending(t, missing);
		await configure();
		assert.equal(engineTags((await page("/", { cookies: "cawp_test_no_tag=1" })).html).length, 0);
	});
	test("excluded role (administrator by default): no tag; subscriber: tag", async (t) => {
		if (missing) return void pending(t, missing);
		await configure();
		assert.equal(engineTags((await page("/", { cookies: await login(ADMIN) })).html).length, 0, "administrator");
		assert.equal(engineTags((await page("/", { cookies: await login(SUBSCRIBER) })).html).length, 1, "subscriber");
	});
	test("feed and REST answers carry no tag", async (t) => {
		if (missing) return void pending(t, missing);
		await configure();
		assert.ok(!(await page("/feed/")).html.includes("/_/e.js?k="), "feed");
		assert.ok(!(await page("/wp-json/")).html.includes("/_/e.js?k="), "REST index");
	});
});

describe("tag source", () => {
	test("edge rule: the tag loads from the site's own origin", async (t) => {
		if (missing) return void pending(t, missing);
		await configure({ settings: { tag_source: "edge" } });
		const found = engineTags((await page("/")).html);
		assert.equal(found.length, 1);
		assert.equal(new URL(found[0].attrs.src.replace(/&amp;/g, "&")).origin, WP);
	});
	test("proxy chosen but discovery lacks the capability: direct mode", async (t) => {
		if (missing) return void pending(t, missing);
		await mock.config({ proxy: false });
		try {
			const out = await configure({ settings: { tag_source: "proxy" }, proxy_secret: TEST_PROXY_SECRET, proxy_check: true });
			assert.equal(out.effective_tag_source, "direct");
			const found = engineTags((await page("/")).html);
			assert.equal(found.length, 1);
			assert.equal(new URL(found[0].attrs.src.replace(/&amp;/g, "&")).origin, MOCK);
		} finally {
			await mock.config({ proxy: true });
		}
	});
});

// Front end in a real browser (plan 4.1, 4.3, 8 layer 3): the plugin's tag runs the real engine script in a block
// theme and in a classic theme, and the opt-out shortcode and block work with the script. Pending until lane A
// merges the front end.
import assert from "node:assert/strict";
import { after, before, describe, test } from "node:test";
import { fixture, mock, PENDING_LANE_A, pending, probe, requireRunner, WP } from "../tools/lib/site.mjs";
import { launch } from "./lib/browser.mjs";
import { loadCounted, optOutFlow } from "./lib/flows.mjs";

requireRunner();
const info = await probe();
const noFront = info.features.frontend && info.features.script_tag ? "" : `${PENDING_LANE_A} (Frontend\\Boot or Frontend\\ScriptTag missing)`;
const noShortcode = noFront || (info.features.shortcode ? "" : `${PENDING_LANE_A} (opt-out shortcode not registered)`);
const noBlock = noFront || (info.features.block_registered ? "" : `${PENDING_LANE_A} (opt-out block not registered)`);
let b;
let pages = {};

before(async () => {
	await mock.config({ namespace: "__ec", proxy: true });
	pages = await fixture("pages");
	b = await launch();
});
after(() => b?.close());

const withPage = async (theme, fn) => {
	const ctx = await b.context();
	if (theme) await ctx.addCookies([{ name: "cawp_test_theme", value: theme, url: WP }]);
	try {
		return await fn(await ctx.newPage());
	} finally {
		await ctx.close();
	}
};

describe("engine script through the plugin's tag", () => {
	for (const [label, theme] of [
		["block theme", ""],
		["classic theme", "cawp-classic"],
	]) {
		test(`page view with key and session, script loaded once (${label})`, async (t) => {
			if (noFront) return void pending(t, noFront);
			await fixture("configure", {});
			await mock.reset(true);
			await withPage(theme, async (page) => {
				const { view } = await loadCounted(page, `${WP}/`);
				assert.ok(view.api, "window API present");
				const scripts = (await mock.log()).filter((e) => e.route === "script");
				assert.equal(scripts.length, 1, "script requested once");
			});
		});
	}
});

describe("opt-out control", () => {
	for (const [label, theme] of [
		["block theme", ""],
		["classic theme", "cawp-classic"],
	]) {
		test(`shortcode (${label})`, async (t) => {
			if (noShortcode) return void pending(t, noShortcode);
			await fixture("configure", {});
			await mock.reset(true);
			await withPage(theme, (page) => optOutFlow(page, pages["optout-shortcode"]));
		});
		test(`block (${label})`, async (t) => {
			if (noBlock) return void pending(t, noBlock);
			assert.ok(pages["optout-block"], "block page created");
			await fixture("configure", {});
			await mock.reset(true);
			await withPage(theme, (page) => optOutFlow(page, pages["optout-block"]));
		});
	}
	test("custom labels from the shortcode attributes", async (t) => {
		if (noShortcode) return void pending(t, noShortcode);
		await fixture("configure", {});
		await mock.reset(true);
		await withPage("", (page) => optOutFlow(page, pages["optout-shortcode-custom"], { offLabel: "Pause counting", onLabel: "Resume counting" }));
	});
	test("custom namespace: the control follows the discovered prefix", async (t) => {
		if (noShortcode) return void pending(t, noShortcode);
		await mock.config({ namespace: "__xy" });
		try {
			await fixture("configure", {});
			await mock.reset(true);
			await withPage("", (page) => optOutFlow(page, pages["optout-shortcode"], { prefix: "data-xy-", ns: "__xy" }));
		} finally {
			await mock.config({ namespace: "__ec" });
		}
	});
});

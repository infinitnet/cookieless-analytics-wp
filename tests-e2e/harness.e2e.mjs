// Self test of the browser runner, independent of the plugin's own front end: a harness page prints the real
// engine tag and an opt-out button. Proves that default headless Chrome is ignored by the script, that the
// adjusted launch is counted, and that the mock records page views with the key and session id.
import assert from "node:assert/strict";
import { after, before, describe, test } from "node:test";
import { mock, requireRunner, WP } from "../tools/lib/site.mjs";
import { launch, launchDefault, NAV } from "./lib/browser.mjs";
import { loadCounted, optOutFlow } from "./lib/flows.mjs";

requireRunner();
const URL_SELF = `${WP}/?cawp_test_page=selftest`;
let b;

before(async () => {
	await mock.config({ namespace: "__ec", proxy: true });
	b = await launch();
});
after(() => b?.close());

describe("browser runner", () => {
	test("default headless Chrome is ignored by the engine script", async () => {
		const plain = await launchDefault();
		try {
			const page = await (await plain.newContext()).newPage();
			await mock.reset(true);
			await page.goto(URL_SELF, NAV);
			assert.equal(await page.evaluate(() => navigator.webdriver), true);
			await page.waitForTimeout(8000);
			assert.equal((await mock.hits()).length, 0, "no page view from default headless Chrome");
		} finally {
			await plain.close();
		}
	});

	test("adjusted launch passes the script checks; one script request, one page view", async () => {
		await mock.reset(true);
		const ctx = await b.context();
		try {
			const page = await ctx.newPage();
			const { view } = await loadCounted(page, URL_SELF);
			assert.ok(view.plugins > 0 && view.languages > 0 && !/HeadlessChrome/.test(view.ua), JSON.stringify(view));
			const scripts = (await mock.log()).filter((e) => e.route === "script");
			assert.equal(scripts.length, 1, "script requested once");
			assert.equal(new URLSearchParams(scripts[0].query).get("k"), "abcdefghij0123456789");
		} finally {
			await ctx.close();
		}
	});

	test("opt-out control toggles the engine flag and stops page views", async () => {
		await mock.reset(true);
		const ctx = await b.context();
		try {
			await optOutFlow(await ctx.newPage(), URL_SELF);
		} finally {
			await ctx.close();
		}
	});
});

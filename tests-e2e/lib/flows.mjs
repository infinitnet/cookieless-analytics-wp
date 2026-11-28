// Browser flows shared by the e2e suites.
import assert from "node:assert/strict";
import { mock } from "../../tools/lib/site.mjs";
import { NAV, scriptView } from "./browser.mjs";

const pageViews = (s, path) => s.hits.filter((h) => h.t === "pv" && (!path || h.u === path));

/**
 * Loads a page and waits for its page view at the mock engine. Returns the view of the script and the hit.
 * Every browser check starts with this, so a browser the script ignores can never pass a test.
 */
export async function loadCounted(page, url, { key = "abcdefghij0123456789", ns = "__ec" } = {}) {
	const path = new URL(url).pathname + new URL(url).search;
	const before = pageViews(await mock.state(), path).length;
	await page.goto(url, NAV);
	const s = await mock.waitFor((st) => pageViews(st, path).length > before && st);
	assert.ok(s, `no page view for ${path} reached the mock engine`);
	const hit = pageViews(s, path).at(-1);
	const view = await scriptView(page, ns);
	assert.equal(view.webdriver, false, "navigator.webdriver must be false");
	assert.equal(hit.k, key, "page view carries the client site key from ?k=");
	assert.equal(hit.sid, view.sid, "page view carries the window API session id");
	return { view, hit };
}

/**
 * Opt-out through a control on the page: click, flag stored, state painted, label switched; a reload then sends
 * nothing; a second click opts in again and the next load is counted.
 */
export async function optOutFlow(page, url, { prefix = "data-ec-", ns = "__ec", offLabel = "Stop counting my visits", onLabel = "Count my visits again" } = {}) {
	await loadCounted(page, url, { ns });
	const control = page.locator(`[${prefix}optout]`).first();
	assert.equal((await control.textContent()).trim(), offLabel, "label before the click");
	assert.equal(await control.getAttribute(`${prefix}optout-state`), "in");
	await control.click();
	await page.waitForFunction((sel) => document.querySelector(sel)?.getAttribute("aria-pressed") === "true", `[${prefix}optout]`, { timeout: 30_000 });
	assert.equal(await control.getAttribute(`${prefix}optout-state`), "out");
	assert.equal((await control.textContent()).trim(), onLabel, "label after the click");
	assert.ok(await page.evaluate((k) => !!localStorage.getItem(k), `${prefix}optout`), "opt-out flag stored");

	const path = new URL(url).pathname + new URL(url).search;
	const before = pageViews(await mock.state(), path).length;
	await page.reload(NAV);
	const view = await scriptView(page, ns);
	assert.equal(view.off, true, "window API reports off (engine 1.4.0)");
	// The negative wait: long enough for a page view and its first retry to arrive.
	await page.waitForTimeout(8000);
	assert.equal(pageViews(await mock.state(), path).length, before, "no page view while opted out");

	await page.locator(`[${prefix}optout]`).first().click();
	await page.waitForFunction((sel) => document.querySelector(sel)?.getAttribute("aria-pressed") === "false", `[${prefix}optout]`, { timeout: 30_000 });
	assert.ok(await page.evaluate((k) => !localStorage.getItem(k), `${prefix}optout`), "opt-out flag removed");
	await loadCounted(page, url, { ns });
}

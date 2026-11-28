// Settings page helpers. The plan fixes the control names ("Engine URL", "Client site key", "Test connection",
// "Tag source", "Proxy secret", "API key") and the option `cawp_settings`; everything else is found here, in one
// place, so the suite needs one edit if the markup changes.
import assert from "node:assert/strict";
import { writeFileSync } from "node:fs";
import { join } from "node:path";
import { ADMIN, OUT, WP } from "../../tools/lib/site.mjs";
import { NAV } from "./browser.mjs";

/** Logs in through the login form. */
export async function adminLogin(page, { user, pass } = ADMIN) {
	await page.goto(`${WP}/wp-login.php`, NAV);
	await page.fill("#user_login", user);
	await page.fill("#user_pass", pass);
	await Promise.all([page.waitForURL(/\/wp-admin\//, { timeout: 300_000 }), page.click("#wp-submit")]);
}

/** URL of the plugin's page under Settings, or an empty string. */
export async function findSettingsPage(page) {
	await page.goto(`${WP}/wp-admin/options-general.php`, NAV);
	// The Settings submenu link of a plugin page reads `admin.php?page=<slug>` or `options-general.php?page=<slug>`.
	const links = await page.$$eval('#adminmenu #menu-settings a[href*="page="], #adminmenu a[href*="options-general.php?page="]', (as) => as.map((a) => ({ href: a.href, text: a.textContent.trim() })));
	const hit = links.find((l) => /cookieless/i.test(l.text));
	if (!hit && OUT) writeFileSync(join(OUT, "admin-menu-not-found.html"), `<!-- ${page.url()} -->\n${await page.content()}`);
	return hit ? hit.href : "";
}

/** Opens a tab of the settings page when the page has tabs. */
export async function gotoTab(page, name) {
	const tab = page.locator(".nav-tab-wrapper a, [role=tab]", { hasText: new RegExp(`^\\s*${name}\\s*$`, "i") }).first();
	if (!(await tab.count())) return;
	const href = await tab.getAttribute("href");
	if (href && !href.startsWith("#")) await page.goto(new URL(href, page.url()).href, NAV);
	else await tab.click();
}

/** The input of a setting: by its option field name, else by its label. */
async function field(page, key, label) {
	for (const tab of [null, "Connection", "Script", "Store", "Privacy"]) {
		if (tab) await gotoTab(page, tab);
		// Secrets are write only inputs; a "Replace" style field may carry a suffix such as `_new`.
		const byName = page.locator(`[name$="[${key}]"], [name$="[${key}_new]"], [name="cawp_${key}"], [name="${key}"]`).first();
		if (await byName.count()) return byName;
		const byLabel = page.getByLabel(label).first();
		if (await byLabel.count()) return byLabel;
	}
	if (OUT) writeFileSync(join(OUT, `field-${key}-not-found.html`), `<!-- ${page.url()} -->\n${await page.content()}`);
	assert.fail(`settings field ${key} not found on ${page.url()}`);
}

export async function fill(page, key, label, value) {
	const input = await field(page, key, label);
	await input.fill(value);
}

/** Submits the settings form and waits for the answer. */
export async function save(page) {
	const button = page.locator('#submit, input[type=submit][name=submit], button[type=submit]', { hasText: /save/i }).or(page.locator("#submit")).first();
	await Promise.all([page.waitForLoadState("load", { timeout: 300_000 }), button.click()]);
	await page.waitForLoadState("load", { timeout: 300_000 });
}

/** Clicks a button by its visible name and waits for the page or the request it starts. */
async function press(page, name) {
	let button = page.getByRole("button", { name }).first();
	if (!(await button.count())) {
		for (const tab of ["Connection", "Script"]) {
			await gotoTab(page, tab);
			button = page.getByRole("button", { name }).first();
			if (await button.count()) break;
		}
	}
	assert.ok(await button.count(), `button ${name} not found`);
	await Promise.all([page.waitForLoadState("load", { timeout: 300_000 }), button.click()]);
	// An AJAX button paints its result into the page; give it a real condition instead of a sleep.
	await page.waitForFunction(() => !document.querySelector(".spinner.is-active"), null, { timeout: 120_000 }).catch(() => {});
	await page.waitForLoadState("networkidle", { timeout: 120_000 }).catch(() => {});
}

/** "Test connection", the one button that runs discovery, the API key check and the proxy check (plan 4.2). */
export async function checkConnection(page) {
	await press(page, /test connection/i);
}

/**
 * Waits while a repeated proxy check is still running (the page reloads itself when it is done). The check counts
 * only on a fully parsed page (the admin footer is there): during the reload the new document can be read while
 * WordPress still streams it, before the status table, and an empty result would be read as a failure.
 */
async function settle(page) {
	const end = Date.now() + 180_000;
	while (Date.now() < end) {
		await page.waitForLoadState("load", { timeout: 120_000 }).catch(() => {});
		const parsed = (await page.locator("#wpfooter").count()) > 0;
		if (parsed && !(await page.locator(".cawp-progress[data-cawp-recheck]").count())) return;
		await page.waitForTimeout(2000);
	}
}

/** Result of the proxy step: a status row labeled for the proxy secret, else a notice that mentions it. */
async function proxyResult(page) {
	const row = page.locator("table.cawp-status tr", { has: page.locator("th", { hasText: /proxy/i }) }).first();
	if (await row.count()) {
		const level = (await row.getAttribute("class")) ?? "";
		const text = (await row.innerText()).trim();
		return { ok: /\blevel-ok\b|cawp-level-ok/.test(level), text: `${level}: ${text}` };
	}
	const notice = page.locator(".notice, [role=status], [aria-live]").filter({ hasText: /connection|proxy|secret/i }).last();
	if (!(await notice.count())) {
		// Neither a status row nor a notice: say what the page was, so a failure can be told from a half loaded page.
		const body = await page.evaluate(() => (document.body ? document.body.innerText : "").replace(/\s+/g, " ").slice(-600)).catch((e) => String(e));
		return { ok: false, text: `no proxy row or notice at ${page.url()} (footer: ${await page.locator("#wpfooter").count()}): ${body}` };
	}
	const text = (await notice.innerText()).trim();
	return { ok: /success|passed|works|connected|\bok\b/i.test(text) && !/fail|denied|not |error|wrong/i.test(text), text };
}

/** Values the tag source control offers (select options or radio values). */
export async function tagSourceChoices(page) {
	for (const tab of [null, "Script", "Connection"]) {
		if (tab) await gotoTab(page, tab);
		const values = await page.$$eval('[name$="[tag_source]"]', (els) =>
			els.flatMap((el) => (el.tagName === "SELECT" ? [...el.options].filter((o) => !o.disabled).map((o) => o.value) : el.disabled ? [] : [el.value])),
		);
		if (values.length) return values;
	}
	return [];
}

/** Chooses the WordPress proxy, enters a proxy secret, saves, presses "Test connection" and reads the result. */
export async function testConnection(page, secret) {
	for (const tab of [null, "Script", "Connection"]) {
		if (tab) await gotoTab(page, tab);
		const select = page.locator('select[name$="[tag_source]"]');
		if (await select.count()) {
			await select.selectOption("proxy");
			break;
		}
		const radio = page.locator('input[name$="[tag_source]"][value="proxy"]');
		if (await radio.count()) {
			await radio.check();
			break;
		}
	}
	await fill(page, "proxy_secret", /proxy secret/i, secret);
	await save(page);
	await press(page, /test connection/i);
	await settle(page);
	return proxyResult(page);
}

#!/usr/bin/env node
// Takes the readme screenshots (.wordpress-org/screenshot-<n>.png, captions in readme.txt == Screenshots ==) on a
// real Playground server with WooCommerce and the mock engine (tools/run-tests.mjs --serve --wc), in headless
// Chrome at 1280 px wide:
//   1. Settings, Connection tab, after a real "Test connection" against the mock engine
//   2. Settings, Script tab
//   3. Settings, Status tab, after a real "Send test"
// The data is synthetic: the mock engine's test site key and API key (never shown by the page). The page shows the
// local addresses of the mock engine and of Playground; before each capture they are replaced in the page's text
// and field values by https://analytics.example.com and https://shop.example.com, and the plugin's own notice that the
// site is not served over https (true only for the local http test server) is removed. Nothing else on the page is
// changed.
//
// Usage: CAWP_CHROME=<chrome> CAWP_ENGINE_DIR=<engine checkout> node tools/wporg-assets/screenshots.mjs [--wp 7.1.5]
import { spawn } from "node:child_process";
import { readFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "../..");
const outDir = join(root, ".wordpress-org");
const args = process.argv.slice(2);
const wpArg = args.indexOf("--wp") >= 0 ? ["--wp", args[args.indexOf("--wp") + 1]] : [];

const server = spawn(process.execPath, [join(root, "tools/run-tests.mjs"), "--serve", "--wc", ...wpArg], { cwd: root, env: process.env, stdio: ["ignore", "pipe", "inherit"] });
let log = "";
const envFile = await new Promise((resolveEnv, reject) => {
	const timer = setTimeout(() => reject(new Error("the server did not start within 20 minutes")), 20 * 60_000);
	server.stdout.on("data", (chunk) => {
		const text = chunk.toString();
		process.stdout.write(text);
		log += text;
		const m = /environment for suites written to (\S+) \(deleted on stop\)/.exec(log);
		if (m) {
			clearTimeout(timer);
			resolveEnv(m[1]);
		}
	});
	server.on("exit", (code) => reject(new Error(`the server exited with ${code}`)));
});
for (const line of readFileSync(envFile, "utf8").split("\n")) {
	const m = /^export (\w+)=(.*)$/.exec(line);
	if (m) process.env[m[1]] = m[2];
}

let status = 1;
try {
	const { mock } = await import("../lib/site.mjs");
	const { adminLogin, checkConnection, fill, findSettingsPage, gotoTab, save } = await import("../../tests-e2e/lib/admin-ui.mjs");
	const { TEST_API_KEY, TEST_SITE_KEY } = await import("../mock-engine/mock-engine.mjs");
	const { launch, NAV } = await import("../../tests-e2e/lib/browser.mjs");
	const engine = process.env.CAWP_MOCK_URL;
	const site = process.env.CAWP_WP_URL;

	await mock.config({ namespace: "__ec", proxy: true });
	const b = await launch();
	try {
		const ctx = await b.context({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 1 });
		const page = await ctx.newPage();
		await adminLogin(page);
		const settingsUrl = await findSettingsPage(page);
		if (!settingsUrl) throw new Error("settings page not found");

		// Synthetic example.com addresses in place of the local ones, in text and in field values only.
		const neutral = () =>
			page.evaluate(
				({ pairs }) => {
					const swap = (s) => pairs.reduce((acc, [from, to]) => acc.split(from).join(to), s);
					const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
					for (let n = walker.nextNode(); n; n = walker.nextNode()) n.nodeValue = swap(n.nodeValue);
					for (const el of document.querySelectorAll("input, textarea")) if (typeof el.value === "string") el.value = swap(el.value);
					for (const el of document.querySelectorAll(".notice")) if (/does not use https/.test(el.textContent)) el.remove();
					const left = document.body.innerText.match(/127\.0\.0\.1|localhost/g);
					return left ? left.length : 0;
				},
				{ pairs: [[engine, "https://analytics.example.com"], [site, "https://shop.example.com"], [engine.replace(/^https?:\/\//, ""), "analytics.example.com"], [site.replace(/^https?:\/\//, ""), "shop.example.com"]] },
			);
		const shot = async (n) => {
			await page.waitForLoadState("load");
			await page.locator("#wpfooter").waitFor({ state: "attached", timeout: 120_000 });
			const left = await neutral();
			if (left) throw new Error(`screenshot ${n}: ${left} local addresses left on the page`);
			await page.mouse.move(0, 0);
			await page.screenshot({ path: join(outDir, `screenshot-${n}.png`), fullPage: true });
			console.log(`screenshot-${n}.png`);
		};

		// 1. Connection: save the engine URL, client site key and API key, then Test connection.
		await page.goto(settingsUrl, NAV);
		await gotoTab(page, "Connection");
		await fill(page, "engine_url", /engine url/i, engine);
		await fill(page, "site_key", /site key/i, TEST_SITE_KEY);
		await fill(page, "site_id", /site id/i, "shop");
		await fill(page, "api_key", /api key/i, TEST_API_KEY);
		await save(page);
		await page.goto(settingsUrl, NAV);
		await gotoTab(page, "Connection");
		await checkConnection(page);
		await shot(1);

		// 2. Script.
		await page.goto(settingsUrl, NAV);
		await gotoTab(page, "Script");
		await shot(2);

		// 3. Status, after Send test.
		await page.goto(settingsUrl, NAV);
		await gotoTab(page, "Status");
		const send = page.getByRole("button", { name: /send test/i });
		await Promise.all([page.waitForURL(/cawp_queue=/, { timeout: 120_000 }), send.click()]);
		if (!/cawp_queue=test_ok/.test(page.url())) throw new Error(`Send test did not pass: ${page.url()}`);
		await shot(3);
		status = 0;
	} finally {
		await b.close();
	}
} catch (e) {
	console.error(String(e?.stack || e));
} finally {
	server.kill("SIGTERM");
	await new Promise((r) => server.on("exit", r));
}
process.exit(status);

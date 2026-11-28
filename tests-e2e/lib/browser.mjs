// Headless Chrome that passes the engine script's automation checks (engine src/client/boot.ts): no
// `navigator.webdriver`, a desktop Chrome user agent without "HeadlessChrome", languages set, plugins present.
// Default headless Chrome reports `navigator.webdriver = true` and the script then sends nothing, which would make
// every "nothing was sent" assertion pass for the wrong reason; suites therefore assert a page view first.
import { existsSync } from "node:fs";
import { chromium } from "playwright-core";

/** Chrome or Chromium binary: CAWP_CHROME, CHROME_PATH, or the playwright-core download. */
export function chromePath() {
	for (const p of [process.env.CAWP_CHROME, process.env.CHROME_PATH]) if (p && existsSync(p)) return p;
	const own = chromium.executablePath();
	if (own && existsSync(own)) return own;
	throw new Error("No Chrome found: set CAWP_CHROME to a Chrome or Chromium binary.");
}

export const LAUNCH_ARGS = ["--disable-blink-features=AutomationControlled", "--no-sandbox", "--disable-dev-shm-usage"];

/** Browser whose pages the engine script counts. */
export async function launch() {
	const browser = await chromium.launch({ executablePath: chromePath(), headless: true, args: LAUNCH_ARGS });
	const major = browser.version().split(".")[0];
	const userAgent = `Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/${major}.0.0.0 Safari/537.36`;
	return {
		browser,
		userAgent,
		context: (opts = {}) => browser.newContext({ userAgent, locale: "en-US", viewport: { width: 1280, height: 900 }, ...opts }),
		close: () => browser.close(),
	};
}

/** Default headless Chrome, which the engine script ignores; used once to prove the launch flags matter. */
export async function launchDefault() {
	return chromium.launch({ executablePath: chromePath(), headless: true, args: ["--no-sandbox", "--disable-dev-shm-usage"] });
}

export const NAV = { waitUntil: "load", timeout: 300_000 };

/** What the engine script sees in a page. */
export function scriptView(page, ns = "__ec") {
	return page.evaluate((n) => {
		const api = window[n];
		return {
			webdriver: navigator.webdriver,
			ua: navigator.userAgent,
			languages: navigator.languages.length,
			plugins: navigator.plugins.length,
			api: !!api,
			sid: api ? api.sid : null,
			off: api ? api.off : null,
		};
	}, ns);
}

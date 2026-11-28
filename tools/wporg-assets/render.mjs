#!/usr/bin/env node
// Renders the WordPress.org listing icons and banners into .wordpress-org/ with headless Chrome (playwright-core):
// icon-256x256.png and icon-128x128.png from .wordpress-org/icon.svg, banner-772x250.png and banner-1544x500.png
// from tools/wporg-assets/banner.html (one layout, device scale 1 and 2). The SVG repeats the shapes and colors of
// the Cookieless Analytics companion icon (blue rounded square, white rising line, green check badge).
//
// Usage: CAWP_CHROME=<chrome binary> node tools/wporg-assets/render.mjs [--font-dir <dir with Inter-*.woff2>]
// Without --font-dir the banner falls back to the system sans-serif font. .wordpress-org/ is not part of the
// plugin ZIP (scripts/build-zip.py packs only the plugin directory).
import { existsSync, readFileSync } from "node:fs";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { chromium } from "playwright-core";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "../..");
const outDir = join(root, ".wordpress-org");
const args = process.argv.slice(2);
const fontArg = args.indexOf("--font-dir");
const fontDir = fontArg >= 0 ? resolve(args[fontArg + 1]) : "";
const chrome = process.env.CAWP_CHROME;
if (!chrome || !existsSync(chrome)) {
	console.error("set CAWP_CHROME to a Chrome or Chromium binary");
	process.exit(2);
}

const svg = readFileSync(join(outDir, "icon.svg"), "utf8");
const fontCss = fontDir
	? ["Regular:400", "Medium:500", "Bold:700"]
			.map((w) => w.split(":"))
			.filter(([name]) => existsSync(join(fontDir, `Inter-${name}.woff2`)))
			.map(([name, weight]) => `@font-face{font-family:Inter;font-weight:${weight};src:url(data:font/woff2;base64,${readFileSync(join(fontDir, `Inter-${name}.woff2`)).toString("base64")}) format("woff2");}`)
			.join("\n")
	: "";

const browser = await chromium.launch({ executablePath: chrome });
try {
	for (const size of [256, 128]) {
		const page = await browser.newPage({ viewport: { width: size, height: size }, deviceScaleFactor: 1 });
		await page.setContent(`<!doctype html><style>html,body{margin:0;background:transparent}svg{display:block;width:${size}px;height:${size}px}</style>${svg}`);
		await page.screenshot({ path: join(outDir, `icon-${size}x${size}.png`), omitBackground: true });
		await page.close();
	}
	const html = readFileSync(join(root, "tools/wporg-assets/banner.html"), "utf8").replace("/*FONTS*/", fontCss).replace("<!--ICON-->", svg);
	for (const scale of [1, 2]) {
		const page = await browser.newPage({ viewport: { width: 772, height: 250 }, deviceScaleFactor: scale });
		await page.setContent(html, { waitUntil: "load" });
		const fonts = await page.evaluate(async () => {
			await document.fonts.ready;
			return [...document.fonts].filter((f) => f.status === "loaded").map((f) => `${f.family} ${f.weight}`);
		});
		if (fontDir && !fonts.some((f) => f.startsWith("Inter"))) throw new Error("Inter did not load");
		await page.screenshot({ path: join(outDir, `banner-${772 * scale}x${250 * scale}.png`) });
		await page.close();
	}
} finally {
	await browser.close();
}
console.log("rendered icon-256x256.png, icon-128x128.png, banner-772x250.png, banner-1544x500.png");

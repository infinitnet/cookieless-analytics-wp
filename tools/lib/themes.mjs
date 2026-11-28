// Real classic store theme for the store suites: Storefront (WooCommerce's own classic theme), downloaded once
// through the ZIP cache (curl with retries, ZIP checked) and extracted once into the cache, then mounted into
// Playground. The minimal test theme `cawp-classic` declares no WooCommerce support, so WooCommerce renders its shop
// archive through a page there; Storefront renders the product archive from the main query as real shops do.
import { spawnSync } from "node:child_process";
import { existsSync, mkdirSync, renameSync, rmSync } from "node:fs";
import { join } from "node:path";
import { CACHE_DIR, cached } from "../../scripts/lib/zip-cache.mjs";

export const STOREFRONT_VERSION = "4.6.2";

/**
 * Host directory of the extracted theme (`<cache>/themes/<slug>-<version>/<slug>`), created on first use.
 *
 * @param {string} slug
 * @param {string} version
 * @returns {string}
 */
export function themeDir(slug = "storefront", version = STOREFRONT_VERSION) {
	const base = join(CACHE_DIR, "themes", `${slug}-${version}`);
	const dir = join(base, slug);
	if (existsSync(join(dir, "style.css"))) return dir;
	const zip = cached(`${slug}.${version}.zip`, `https://downloads.wordpress.org/theme/${slug}.${version}.zip`);
	const tmp = `${base}.part`;
	rmSync(tmp, { recursive: true, force: true });
	mkdirSync(tmp, { recursive: true });
	// Isolated Python, archive and target given as arguments; the theme's code only ever runs inside Playground.
	const r = spawnSync("python3", ["-I", "-m", "zipfile", "-e", zip, tmp], { stdio: "inherit" });
	if (r.status !== 0 || !existsSync(join(tmp, slug, "style.css"))) {
		rmSync(tmp, { recursive: true, force: true });
		throw new Error(`could not extract ${zip}`);
	}
	rmSync(base, { recursive: true, force: true });
	renameSync(tmp, base);
	return dir;
}

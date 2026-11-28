// Local ZIP cache for Playground runs (plugins, themes, WordPress builds).
//
// A download inside Playground has no retry and fails the whole run on one broken transfer, so ZIPs are fetched
// once with curl (5 retries, long timeout), checked with `python3 -m zipfile -t`, and kept under
// `.playground/cache/`. Mount CACHE_DIR into Playground and install from the mounted file.
//
//   import { CACHE_DIR, cached } from "./lib/zip-cache.mjs";
//   const file = cached(`storefront.${version}.zip`, `https://downloads.wordpress.org/theme/storefront.${version}.zip`);
import { spawnSync } from "node:child_process";
import { existsSync, mkdirSync, renameSync, rmSync } from "node:fs";
import { basename, dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

/** Repository root. */
export const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), "../..");

/** Default cache directory. */
export const CACHE_DIR = join(ROOT, ".playground", "cache");

/**
 * Downloads `url` into the cache as `name` unless it is there already, and returns the host path of the file.
 * Throws when the download fails or the file is not a valid ZIP; a partial file is never left in the cache.
 *
 * @param {string} name file name in the cache (no directories)
 * @param {string} url  download URL
 * @param {string} [dir] cache directory, default CACHE_DIR
 * @returns {string}
 */
export function cached(name, url, dir = CACHE_DIR) {
	if (basename(name) !== name || name.startsWith(".")) throw new Error(`invalid cache file name: ${name}`);
	mkdirSync(dir, { recursive: true });
	const file = join(dir, name);
	if (existsSync(file)) return file;
	const part = `${file}.part`;
	const r = spawnSync("curl", ["-fsSL", "--retry", "5", "--retry-all-errors", "--retry-delay", "5", "--connect-timeout", "30", "--max-time", "600", "-o", part, url], { stdio: "inherit" });
	const check = r.status === 0 ? spawnSync("python3", ["-I", "-m", "zipfile", "-t", part], { encoding: "utf8" }) : r;
	if (r.status !== 0 || check.status !== 0) {
		rmSync(part, { force: true });
		throw new Error(`download failed or not a valid ZIP: ${url}`);
	}
	renameSync(part, file);
	return file;
}

#!/usr/bin/env node
// Runs the official WordPress.org Plugin Check (slug plugin-check, from the local ZIP cache) in WordPress Playground
// (Node, WebAssembly, no Docker) against the contents of the release ZIP, with every check of every category
// (plugin_repo, security, performance, general, accessibility; the i18n checks belong to general), experimental
// checks included, in the mode for a new submission. Writes the JSON result and a text report to --out and exits
// non-zero when there is any error, any warning other than the allowed one below, or when the run itself failed.
// Allowed: the trademarks warning for "wp" in the slug. The wordpress.org rules forbid only a leading "wp-", and Plugin
// Check reports any "wp" in a slug as a warning that its own source calls allowed.
//
// Usage: node tools/plugin-check.mjs [--zip dist/cookieless-analytics-for-woocommerce.zip] [--wp 7.1.5] [--php 8.5]
//                                    [--plugin-check 2.2.0] [--out <dir>]
// One Playground at a time; at least 1.5 GB free disk; the temporary site directory is deleted on exit.
import { spawnSync } from "node:child_process";
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { basename, dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { cached } from "../scripts/lib/zip-cache.mjs";
import { assertDisk } from "./lib/host.mjs";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const SLUG = "cookieless-analytics-for-woocommerce";
const args = process.argv.slice(2);
const opt = (n, d) => {
	const i = args.indexOf(n);
	return i >= 0 && args[i + 1] ? args[i + 1] : d;
};
const php = opt("--php", "8.5");
const wp = opt("--wp", "7.1.5");
const pcVersion = opt("--plugin-check", "2.2.0");
const zip = resolve(root, opt("--zip", `dist/${SLUG}.zip`));
const outDir = resolve(opt("--out", join(root, ".playground", "plugin-check")));
const ALLOWED = [
	(m) => m.code === "trademarked_term" && m.file === `${SLUG}.php` && m.message.includes(`Your plugin slug - "${SLUG}" - contains the restricted term "wp"`),
];
const allowed = (m) => ALLOWED.some((test) => test(m));
const wpZip = /^\d+\.\d+(\.\d+)?$/.test(wp) ? `https://downloads.wordpress.org/release/wordpress-${wp}.zip` : wp;
if (!existsSync(zip)) {
	console.error(`no ZIP at ${zip}; run npm run zip first`);
	process.exit(2);
}
const scratch = process.env.TMPDIR || tmpdir();
console.log(`disk: ${assertDisk(scratch, "before the run")} GB free`);
const pcZip = cached(`plugin-check.${pcVersion}.zip`, `https://downloads.wordpress.org/plugin/plugin-check.${pcVersion}.zip`);

const work = mkdtempSync(join(scratch, "cawp-plugin-check-"));
let status = 1;
try {
	const ext = join(work, "plugin");
	const out = join(work, "out");
	mkdirSync(ext);
	mkdirSync(out);
	const unzip = spawnSync("python3", ["-I", "-m", "zipfile", "-e", zip, ext], { stdio: "inherit" });
	if (unzip.status !== 0) throw new Error("could not extract the ZIP");
	const steps = [
		{ step: "installPlugin", pluginData: { resource: "vfs", path: `/cawp-cache/${basename(pcZip)}` }, options: { activate: true } },
		{ step: "activatePlugin", pluginPath: `${SLUG}/${SLUG}.php` },
		{ step: "runPHP", code: "<?php require '/wordpress/wp-load.php'; require '/cawp-pc/run.php';" },
	];
	const bp = join(work, "blueprint.json");
	writeFileSync(bp, JSON.stringify({ preferredVersions: { php, wp: wpZip }, features: { networking: false }, steps }));
	const r = spawnSync(
		process.execPath,
		[
			join(root, "node_modules/@wp-playground/cli/wp-playground.js"),
			"run-blueprint",
			`--php=${php}`,
			`--wp=${wpZip}`,
			`--blueprint=${bp}`,
			`--mount=${join(ext, SLUG)}:/wordpress/wp-content/plugins/${SLUG}`,
			`--mount=${join(root, "tools/plugin-check")}:/cawp-pc`,
			`--mount=${dirname(pcZip)}:/cawp-cache`,
			`--mount=${out}:/cawp-out`,
		],
		{ cwd: root, env: { ...process.env, TMPDIR: work }, stdio: ["ignore", "inherit", "inherit"], timeout: 30 * 60_000 },
	);
	if (r.status !== 0) throw new Error(`Playground exited with ${r.status ?? r.signal}`);
	const result = JSON.parse(readFileSync(join(out, "plugin-check.json"), "utf8"));
	mkdirSync(outDir, { recursive: true });
	const tag = `wp-${result.wp}`;
	writeFileSync(join(outDir, `plugin-check-${tag}.json`), JSON.stringify(result, null, "\t"));
	const byCat = {};
	for (const [slug, c] of Object.entries(result.checks)) for (const cat of c.categories) (byCat[cat] ??= []).push(slug + (c.runtime ? " (runtime)" : ""));
	const lines = [
		`Plugin Check ${result.plugin_check}, mode new, experimental checks included`,
		`WordPress ${result.wp}, PHP ${result.php}, plugin ${SLUG} ${result.plugin_version} from ${basename(zip)}, active: ${result.active}`,
		`checks run: ${Object.keys(result.checks).length}`,
		...Object.entries(byCat).map(([cat, list]) => `  ${cat}: ${list.length}: ${list.join(", ")}`),
		`errors: ${result.errors.length}, warnings: ${result.warnings.length} (allowed: ${result.warnings.filter(allowed).length})`,
		...[...result.errors, ...result.warnings].map((m) => `  ${m.type}${"WARNING" === m.type && allowed(m) ? " (allowed)" : ""} ${m.file}:${m.line}:${m.column} ${m.code} ${m.message}`),
	];
	if (result.exception) lines.push(`EXCEPTION ${result.exception}`);
	writeFileSync(join(outDir, `plugin-check-${tag}.txt`), lines.join("\n") + "\n");
	console.log(lines.join("\n"));
	const ok = !result.exception && result.active && Object.keys(result.checks).length > 0 && result.errors.length === 0 && result.warnings.every(allowed);
	console.log(ok ? "PASS" : "FAIL");
	status = ok ? 0 : 1;
} catch (e) {
	console.error(String(e?.stack || e));
} finally {
	rmSync(work, { recursive: true, force: true });
}
process.exit(status);

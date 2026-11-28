#!/usr/bin/env node
// Validates cookieless-analytics-for-woocommerce/readme.txt with the wordpress.org readme parser and validator (the classes the
// wordpress.org readme validator page runs), fetched from the wordpress.org meta repository at a pinned commit into
// .playground/cache/, and run in WordPress Playground (Node, WebAssembly, no Docker). Each Contributors name is
// checked on profiles.wordpress.org first. Also checks the readme against the plugin header: Requires at least,
// Requires PHP and Stable tag must match the header and the version constant, and the short description must be at
// most 150 characters. Exits non-zero on any validator error or warning, a missing profile or a mismatch.
//
// Usage: node tools/wporg-readme-check.mjs [--out <dir>] [--wp 7.1.5] [--php 8.5]
import { spawnSync } from "node:child_process";
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { assertDisk } from "./lib/host.mjs";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const SLUG = "cookieless-analytics-for-woocommerce";
const COMMIT = "3b2b38e90f8c57311a46d64024fab80b018e42f6";
const META = `https://raw.githubusercontent.com/WordPress/wordpress.org/${COMMIT}/wordpress.org/public_html/wp-content/plugins/plugin-directory`;
const MARKDOWN = "https://github.com/michelf/php-markdown/archive/refs/tags/1.9.1.zip";
const args = process.argv.slice(2);
const opt = (n, d) => {
	const i = args.indexOf(n);
	return i >= 0 && args[i + 1] ? args[i + 1] : d;
};
const php = opt("--php", "8.5");
const wp = opt("--wp", "7.1.5");
const outDir = resolve(opt("--out", join(root, ".playground", "readme-check")));
const wpZip = /^\d+\.\d+(\.\d+)?$/.test(wp) ? `https://downloads.wordpress.org/release/wordpress-${wp}.zip` : wp;

const curl = (url, file) => {
	const r = spawnSync("curl", ["-fsSL", "--retry", "5", "--retry-all-errors", "-o", file, url], { stdio: "inherit" });
	if (r.status !== 0) throw new Error(`download failed: ${url}`);
};
const lib = join(root, ".playground", "cache", `readme-parser-${COMMIT.slice(0, 12)}`);
if (!existsSync(join(lib, "php-markdown-1.9.1"))) {
	mkdirSync(lib, { recursive: true });
	for (const f of ["readme/class-parser.php", "readme/class-validator.php", "class-markdown.php", "class-trademarks.php"]) curl(`${META}/${f}`, join(lib, f.split("/").pop()));
	curl(MARKDOWN, join(lib, "markdown.zip"));
	if (spawnSync("python3", ["-I", "-m", "zipfile", "-e", join(lib, "markdown.zip"), lib], { stdio: "inherit" }).status !== 0) throw new Error("markdown zip");
}

const readme = readFileSync(join(root, SLUG, "readme.txt"), "utf8");
const main = readFileSync(join(root, SLUG, `${SLUG}.php`), "utf8");
const field = (text, name) => new RegExp(`^(?:\\s*\\*\\s*)?${name}:\\s*(.+?)\\s*$`, "mi").exec(text)?.[1] ?? "";
const problems = [];
const contributors = field(readme, "Contributors").split(",").map((s) => s.trim()).filter(Boolean);
for (const login of contributors) {
	const r = spawnSync("curl", ["-s", "-o", "/dev/null", "-w", "%{http_code}", `https://profiles.wordpress.org/${encodeURIComponent(login)}/`], { encoding: "utf8" });
	console.log(`profile ${login}: HTTP ${r.stdout}`);
	if (r.stdout !== "200") problems.push(`no wordpress.org profile for contributor ${login}`);
}
const title = /^===\s*(.+?)\s*===\s*$/m.exec(readme)?.[1] ?? "";
const pairs = [
	["Plugin name (readme title / Plugin Name header)", title, field(main, "Plugin Name")],
	["Requires at least", field(readme, "Requires at least"), field(main, "Requires at least")],
	["Requires PHP", field(readme, "Requires PHP"), field(main, "Requires PHP")],
	["Stable tag / Version", field(readme, "Stable tag"), field(main, "Version")],
	["Stable tag / VERSION constant", field(readme, "Stable tag"), /^const VERSION\s*=\s*'([^']+)'/m.exec(main)?.[1] ?? ""],
];
for (const [name, a, b] of pairs) {
	console.log(`${name}: readme ${a}, plugin ${b}`);
	if (!a || a !== b) problems.push(`${name} differs: readme ${a}, plugin ${b}`);
}
if (field(main, "Tested up to")) problems.push("Tested up to belongs in the readme only");

console.log(`disk: ${assertDisk(process.env.TMPDIR || tmpdir())} GB free`);
const work = mkdtempSync(join(process.env.TMPDIR || tmpdir(), "cawp-readme-"));
let status = 1;
try {
	const inDir = join(work, "in");
	const out = join(work, "out");
	mkdirSync(inDir);
	mkdirSync(out);
	writeFileSync(join(inDir, "readme.txt"), readme);
	writeFileSync(join(inDir, "contributors.txt"), contributors.filter((c) => !problems.some((p) => p.endsWith(` ${c}`))).join("\n"));
	const bp = join(work, "blueprint.json");
	writeFileSync(bp, JSON.stringify({ preferredVersions: { php, wp: wpZip }, features: { networking: false }, steps: [{ step: "runPHP", code: "<?php require '/wordpress/wp-load.php'; require '/cawp-tool/validate.php';" }] }));
	const r = spawnSync(
		process.execPath,
		[join(root, "node_modules/@wp-playground/cli/wp-playground.js"), "run-blueprint", `--php=${php}`, `--wp=${wpZip}`, `--blueprint=${bp}`, `--mount=${lib}:/cawp-rp`, `--mount=${inDir}:/cawp-readme`, `--mount=${join(root, "tools/wporg-readme")}:/cawp-tool`, `--mount=${out}:/cawp-out`],
		{ cwd: root, env: { ...process.env, TMPDIR: work }, stdio: ["ignore", "inherit", "inherit"], timeout: 20 * 60_000 },
	);
	if (existsSync(join(out, "error.txt"))) throw new Error(`PHP: ${readFileSync(join(out, "error.txt"), "utf8")}`);
	if (r.status !== 0) throw new Error(`Playground exited with ${r.status ?? r.signal}`);
	const result = JSON.parse(readFileSync(join(out, "readme-check.json"), "utf8"));
	const p = result.parsed;
	if (p.short_length > 150) problems.push(`short description is ${p.short_length} characters`);
	if (p.tags.length > 5) problems.push(`${p.tags.length} tags`);
	// The parser stores the name HTML-escaped (the plugins API shows `&amp;`); decoded it must equal the header.
	const decoded = p.name.replace(/&(amp|#0*38);/g, "&").replace(/&(quot|#0*34);/g, '"').replace(/&(#0*39|apos);/g, "'");
	if (decoded !== field(main, "Plugin Name")) problems.push(`parsed name ${p.name} does not decode to the header name`);
	const lines = [
		`wordpress.org readme validator (meta commit ${COMMIT}), WordPress ${result.wp}`,
		`name: ${p.name}`,
		`short description (${p.short_length} characters): ${p.short_description}`,
		`tags: ${p.tags.join(", ")}; requires ${p.requires}; tested ${p.tested}; requires PHP ${p.requires_php}; stable tag ${p.stable_tag}`,
		`license: ${p.license} (${p.license_uri}); contributors: ${p.contributors.join(", ")}`,
		`sections: ${p.sections.join(", ")}; screenshots: ${Object.keys(p.screenshots).length}`,
		...["errors", "warnings", "notes"].map((l) => `${l}: ${(result.messages[l] ?? []).length}`),
		...["errors", "warnings", "notes"].flatMap((l) => (result.messages[l] ?? []).map((m) => `  ${l.slice(0, -1).toUpperCase()} ${m.code}: ${m.message}`)),
		`other checks: ${problems.length ? problems.join("; ") : "none failed"}`,
	];
	mkdirSync(outDir, { recursive: true });
	writeFileSync(join(outDir, "readme-check.json"), JSON.stringify({ ...result, problems }, null, "\t"));
	writeFileSync(join(outDir, "readme-check.txt"), lines.join("\n") + "\n");
	console.log(lines.join("\n"));
	const ok = !(result.messages.errors ?? []).length && !(result.messages.warnings ?? []).length && !problems.length;
	console.log(ok ? "PASS" : "FAIL");
	status = ok ? 0 : 1;
} catch (e) {
	console.error(String(e?.stack || e));
} finally {
	rmSync(work, { recursive: true, force: true });
}
process.exit(status);

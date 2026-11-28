#!/usr/bin/env node
// Writes cookieless-analytics-for-woocommerce/languages/cookieless-analytics-for-woocommerce.pot with `wp i18n make-pot`, run by a WordPress
// Playground blueprint (Node, WebAssembly, no Docker). WP-CLI is downloaded once into .playground/cache, checked
// against its published SHA-512, and mounted into Playground, so the run downloads nothing else.
//
// Usage: node scripts/make-pot.mjs [--check]
//   --check  write to a scratch file and fail when the committed .pot lacks a string of the source or holds one
//            the source no longer has
import { createHash } from "node:crypto";
import { spawnSync } from "node:child_process";
import { copyFileSync, existsSync, mkdirSync, mkdtempSync, readFileSync, renameSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { CACHE_DIR, ROOT } from "./lib/zip-cache.mjs";

const WP_CLI = "2.12.0";
const SLUG = "cookieless-analytics-for-woocommerce";
const POT = join(ROOT, SLUG, "languages", `${SLUG}.pot`);

function curl(url, file) {
	const r = spawnSync("curl", ["-fsSL", "--retry", "5", "--retry-all-errors", "--retry-delay", "5", "--connect-timeout", "30", "--max-time", "600", "-o", file, url], { stdio: "inherit" });
	if (r.status !== 0) throw new Error(`download failed: ${url}`);
}

/** File name of WP-CLI in the cache, downloaded and checked on first use. */
function wpCli() {
	mkdirSync(CACHE_DIR, { recursive: true });
	const name = `wp-cli-${WP_CLI}.phar`;
	const phar = join(CACHE_DIR, name);
	if (existsSync(phar)) return name;
	const url = `https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI}/${name}`;
	const part = `${phar}.part`;
	const sum = `${phar}.sha512`;
	try {
		curl(url, part);
		curl(`${url}.sha512`, sum);
		const want = readFileSync(sum, "utf8").trim().split(/\s+/)[0];
		const got = createHash("sha512").update(readFileSync(part)).digest("hex");
		if (want !== got) throw new Error(`wp-cli ${WP_CLI}: SHA-512 mismatch`);
		renameSync(part, phar);
	} finally {
		rmSync(part, { force: true });
		rmSync(sum, { force: true });
	}
	return name;
}

/** Message ids of a .pot file (msgctxt joined with \u0004), sorted. */
export function potIds(text) {
	const out = new Set();
	for (const block of text.split(/\n\n+/)) {
		const ctx = /^msgctxt "(.*)"$/m.exec(block)?.[1];
		const id = /^msgid "(.*)"((?:\n".*")*)/m.exec(block);
		if (!id) continue;
		const full = id[1] + [...id[2].matchAll(/^"(.*)"$/gm)].map((m) => m[1]).join("");
		if (full) out.add(ctx ? `${ctx}\u0004${full}` : full);
	}
	return [...out].sort();
}

/**
 * The placeholder checks of the make-pot audit: a string with a printf placeholder needs a `translators:` comment,
 * and a string with more than one placeholder must number them.
 */
export function audit(text) {
	const problems = [];
	for (const block of text.split(/\n\n+/).slice(1)) {
		const id = /^msgid "(.*)"((?:\n".*")*)/m.exec(block);
		if (!id) continue;
		const full = id[1] + [...id[2].matchAll(/^"(.*)"$/gm)].map((m) => m[1]).join("");
		const found = full.match(/%(?:\d+\$)?[sdf]/g) ?? [];
		if (found.length && !/^#\. translators:/m.test(block)) problems.push(`no translators comment: ${full}`);
		if (found.length > 1 && found.some((p) => !p.includes("$"))) problems.push(`placeholders not numbered: ${full}`);
	}
	return problems;
}

const check = process.argv.includes("--check");
if (!/max-old-space-size/.test(process.env.NODE_OPTIONS || "")) process.env.NODE_OPTIONS = `${process.env.NODE_OPTIONS || ""} --max-old-space-size=512`.trim();
const work = mkdtempSync(join(process.env.TMPDIR || tmpdir(), "cawp-pot-"));
const out = join(work, "out");
mkdirSync(out);
// A failure sets the exit code and returns, so the scratch directory is always deleted below.
const main = () => {
	const cli = wpCli();
	const headers = JSON.stringify({ "Report-Msgid-Bugs-To": "https://github.com/infinitnet/cookieless-analytics-wp/issues", "Language-Team": "" });
	const command = [
		"wp i18n make-pot",
		`/wordpress/wp-content/plugins/${SLUG}`,
		`/cawp-out/${SLUG}.pot`,
		`--slug=${SLUG}`,
		`--domain=${SLUG}`,
		"--exclude=tests",
		`--package-name="Cookieless Analytics for WooCommerce"`,
		`--headers='${headers}'`,
	].join(" ");
	const bp = join(work, "blueprint.json");
	writeFileSync(
		bp,
		JSON.stringify({
			preferredVersions: { php: "8.5", wp: "https://downloads.wordpress.org/release/wordpress-7.1.5.zip" },
			// make-pot reads the current i18n schema of block.json from develop.svn.wordpress.org.
			features: { networking: true },
			steps: [
				{ step: "wp-cli", command, wpCliPath: `/cawp-cache/${cli}` },
				// run-blueprint does not show the audit warnings of make-pot, so audit() below repeats the placeholder
				// checks on the written file; this step fails the run when no file was written.
				{ step: "runPHP", code: `<?php if ( ! is_file( '/cawp-out/${SLUG}.pot' ) ) { throw new Exception( 'make-pot wrote no file' ); }` },
			],
		}),
	);
	const r = spawnSync(
		process.execPath,
		[
			join(ROOT, "node_modules/@wp-playground/cli/wp-playground.js"),
			"run-blueprint",
			"--php=8.5",
			"--wp=https://downloads.wordpress.org/release/wordpress-7.1.5.zip",
			`--blueprint=${bp}`,
			`--mount=${join(ROOT, SLUG)}:/wordpress/wp-content/plugins/${SLUG}`,
			`--mount=${out}:/cawp-out`,
			`--mount=${CACHE_DIR}:/cawp-cache`,
			// The host's certificate authorities, for that one HTTPS request of make-pot.
			...(existsSync("/etc/ssl/certs") ? ["--mount=/etc/ssl/certs:/etc/ssl/certs"] : []),
		],
		{ cwd: ROOT, env: { ...process.env, TMPDIR: work }, encoding: "utf8", timeout: 20 * 60_000 },
	);
	process.stdout.write((r.stdout || "").replace(/^The default worker count.*\n/m, ""));
	process.stderr.write(r.stderr || "");
	const made = join(out, `${SLUG}.pot`);
	if (r.status !== 0 || !existsSync(made)) {
		console.error(`make-pot failed (exit ${r.status ?? r.signal})`);
		return 1;
	}
	const text = readFileSync(made, "utf8");
	const problems = audit(text);
	if (problems.length) {
		for (const p of problems) console.error(p);
		return 1;
	}
	const strings = potIds(text);
	if (check) {
		const committed = existsSync(POT) ? potIds(readFileSync(POT, "utf8")) : [];
		const missing = strings.filter((s) => !committed.includes(s));
		const stale = committed.filter((s) => !strings.includes(s));
		if (missing.length || stale.length) {
			console.error(`languages/${SLUG}.pot is out of date: ${missing.length} missing, ${stale.length} stale; run node scripts/make-pot.mjs`);
			for (const s of [...missing.map((x) => `+ ${x}`), ...stale.map((x) => `- ${x}`)].slice(0, 20)) console.error(`  ${s}`);
			return 1;
		}
		console.log(`languages/${SLUG}.pot is current: ${strings.length} strings`);
	} else {
		mkdirSync(join(ROOT, SLUG, "languages"), { recursive: true });
		copyFileSync(made, POT);
		console.log(`wrote languages/${SLUG}.pot: ${strings.length} strings`);
	}
	return 0;
};
try {
	process.exitCode = main();
} finally {
	rmSync(work, { recursive: true, force: true });
}

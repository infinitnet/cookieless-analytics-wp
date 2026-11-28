#!/usr/bin/env node
// Checks in WordPress Playground (Node, WebAssembly, no Docker) where the plugin's translations are loaded from. The
// plugin makes no load_plugin_textdomain() call: translations from translate.wordpress.org land in
// wp-content/languages/plugins/, which WordPress loads just in time, and the plugin ships no translation files of its
// own (languages/ holds only the .pot). Four cases, each with a de_DE file:
//   wp-lang, network-wp-lang   wp-content/languages/plugins/, activated on the site and network activated: must be
//                              translated (the path every wordpress.org translation takes)
//   plugin                     the plugin's languages/ directory, activated on the site: must be translated (WordPress
//                              registers the Domain Path of a plugin activated on the site, wp-settings.php)
//   network-plugin             the plugin's languages/ directory, network activated: reported only (WordPress 7.1
//                              registers no Domain Path for a network activated plugin, 7.2 does)
//
// Usage: node scripts/playground-i18n.mjs [--php 8.5] [--wp 7.1.5]
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { assertDisk } from "../tools/lib/host.mjs";
import { ROOT } from "./lib/zip-cache.mjs";

const SLUG = "cookieless-analytics-for-woocommerce";
const args = process.argv.slice(2);
const opt = (name, fallback) => {
	const i = args.indexOf(name);
	return i >= 0 && args[i + 1] ? args[i + 1] : fallback;
};
const php = opt("--php", "8.5");
const wp = opt("--wp", "7.1.5");
const wpZip = /^\d+\.\d+(\.\d+)?$/.test(wp) ? `https://downloads.wordpress.org/release/wordpress-${wp}.zip` : wp;
if (!/max-old-space-size/.test(process.env.NODE_OPTIONS || "")) process.env.NODE_OPTIONS = `${process.env.NODE_OPTIONS || ""} --max-old-space-size=512`.trim();
const scratch = process.env.TMPDIR || tmpdir();
console.log(`disk: ${assertDisk(scratch, "before the run")} GB free`);

/** A de_DE translation file in the PHP format of WordPress 6.5 and newer. */
const l10n = (tag) =>
	`<?php\nreturn array( 'domain' => '${SLUG}', 'language' => 'de_DE', 'messages' => array( 'Stop counting my visits' => 'Nicht mehr zählen (${tag})', "block title\\4Visit counting opt-out" => 'Zähl-Widerspruch (${tag})' ) );\n`;

function step(label) {
	const data = JSON.stringify({ label });
	return {
		step: "runPHP",
		code: `<?php $cawp_i18n = json_decode( '${data}', true ); $wp_filter = array( 'locale' => array( 10 => array( 'cawp' => array( 'function' => static fn() => 'de_DE', 'accepted_args' => 1 ) ) ) ); require '/wordpress/wp-load.php'; require '/wordpress/wp-content/plugins/${SLUG}/tests/playground/i18n/textdomain-check.php';`,
	};
}

const results = {};
for (const where of ["plugin", "wp-lang", "network-plugin", "network-wp-lang"]) {
	const work = mkdtempSync(join(scratch, "cawp-i18n-"));
	try {
		const out = join(work, "out");
		const langs = join(work, "langs");
		mkdirSync(out);
		mkdirSync(langs);
		writeFileSync(join(langs, `${SLUG}-de_DE.l10n.php`), l10n(where));
		const network = where.startsWith("network-");
		const target = where.endsWith("wp-lang") ? "/wordpress/wp-content/languages/plugins" : `/wordpress/wp-content/plugins/${SLUG}/languages`;
		const activate =
			network
				? [
						{ step: "enableMultisite" },
						{ step: "runPHP", code: `<?php require '/wordpress/wp-load.php'; require_once ABSPATH . 'wp-admin/includes/plugin.php'; activate_plugin( '${SLUG}/${SLUG}.php', '', true );` },
					]
				: [{ step: "activatePlugin", pluginPath: `${SLUG}/${SLUG}.php` }];
		const bp = join(work, "blueprint.json");
		writeFileSync(
			bp,
			JSON.stringify({
				preferredVersions: { php, wp: wpZip },
				features: { networking: false },
				steps: [...activate, step(where)],
			}),
		);
		const r = spawnSync(
			process.execPath,
			[
				join(ROOT, "node_modules/@wp-playground/cli/wp-playground.js"),
				"run-blueprint",
				`--php=${php}`,
				`--wp=${wpZip}`,
				`--blueprint=${bp}`,
				`--mount=${join(ROOT, SLUG)}:/wordpress/wp-content/plugins/${SLUG}`,
				`--mount=${langs}:${target}`,
				`--mount=${out}:/cawp-out`,
				// A network needs a site URL without a port; nothing is served.
				...(network ? ["--site-url=http://cawp.example.com"] : []),
			],
			{ cwd: ROOT, env: { ...process.env, TMPDIR: work }, stdio: ["ignore", "inherit", "inherit"], timeout: 20 * 60_000 },
		);
		assert.equal(r.status, 0, `Playground exited with ${r.status ?? r.signal}`);
		results[where] = JSON.parse(readFileSync(join(out, `${where}.json`), "utf8"));
	} finally {
		rmSync(work, { recursive: true, force: true });
	}
}

for (const [label, r] of Object.entries(results)) {
	console.log(`${label}: locale ${r.locale}, network ${r.network}, string "${r.translated}", block title "${r.block}" (WordPress ${r.wp}, PHP ${r.php})`);
}
const translated = (label) => results[label].translated.startsWith("Nicht mehr") && results[label].block.startsWith("Zähl-Widerspruch");
assert.equal(results["network-wp-lang"].network, true, "network activated in the network case");
assert.equal(results["network-plugin"].network, true, "network activated in the network case");
assert.ok(translated("wp-lang"), "wp-content/languages/plugins/, activated on the site");
assert.ok(translated("network-wp-lang"), "wp-content/languages/plugins/, network activated");
assert.ok(translated("plugin"), "own languages/ directory, activated on the site");
console.log(`own languages/ directory, network activated: ${translated("network-plugin") ? "translated" : "not translated (no Domain Path registration in this WordPress version)"}`);
console.log("PASS");

#!/usr/bin/env node
// Conformance of the plugin's visitor address and country rules with the real engine code (engine 1.4.0,
// `forwardedFacts()` in src/core/recorder.ts). The engine source is bundled read-only with the engine's own esbuild
// into a temporary directory; nothing in the engine repository is written. The plugin side runs
// Proxy\ClientAddress on the native PHP.
//
// Every address the plugin would forward in X-EC-Client-IP must be accepted by the engine as exactly that address,
// and every plain address the plugin refuses as "not a visitor" must be refused by the engine too. Fixed cases plus
// a seeded random sample of IPv4, IPv6, IPv4-mapped (both notations) and IPv4-compatible forms.
//
// Usage: CAWP_ENGINE_DIR=/path/to/engine PHP_BIN=php [PHP_LD_LIBRARY_PATH=...] node .../engine-conformance.mjs
import { spawnSync } from "node:child_process";
import { mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath, pathToFileURL } from "node:url";

const plugin = resolve(dirname(fileURLToPath(import.meta.url)), "../../..");
const engine = process.env.CAWP_ENGINE_DIR;
if (!engine) {
	console.error("set CAWP_ENGINE_DIR to the engine repository (read only)");
	process.exit(2);
}
const php = process.env.PHP_BIN || "php";
const env = { ...process.env, ...(process.env.PHP_LD_LIBRARY_PATH ? { LD_LIBRARY_PATH: process.env.PHP_LD_LIBRARY_PATH } : {}) };
const dir = mkdtempSync(join(process.env.TMPDIR || tmpdir(), "cawp-engine-conformance-"));

try {
	writeFileSync(join(dir, "entry.ts"), `export { forwardedFacts } from ${JSON.stringify(join(engine, "src/core/recorder.ts"))};\n`);
	const build = spawnSync(join(engine, "node_modules/.bin/esbuild"), [join(dir, "entry.ts"), "--bundle", "--format=esm", "--platform=node", `--outfile=${join(dir, "engine.mjs")}`, "--external:cloudflare:*", "--external:emdash", "--external:emdash/*", "--external:pg", "--log-level=error"], { cwd: engine, encoding: "utf8" });
	if (build.status !== 0) throw new Error(`esbuild failed: ${build.stderr}`);
	const { forwardedFacts } = await import(pathToFileURL(join(dir, "engine.mjs")).href);

	// Cases: fixed ones and a seeded random sample.
	let seed = 1234567;
	const rnd = (n) => ((seed = (seed * 1103515245 + 12345) % 2147483648), seed % n);
	const v4 = () => [rnd(256), rnd(256), rnd(256), rnd(256)].join(".");
	const hex = () => rnd(65536).toString(16);
	const fixed = ["203.0.113.7", "10.1.2.3", "2001:db8::1", "2001:DB8:0:0:0:0:0:1", "::ffff:203.0.113.7", "::ffff:cb00:7107", "0:0:0:0:0:ffff:203.0.113.7", "0000:0000:0000:0000:0000:ffff:255.255.255.255", "127.0.0.1", "127.9.9.9", "::1", "0.0.0.0", "::", "::ffff:127.0.0.1", "::ffff:7f00:1", "0:0:0:0:0:0:0:1", "fe80::1", "fe80::1%eth0", "[2001:db8::1]", "203.0.113.7:443", "203.0.113.7, 198.51.100.1", "fd00::abcd", "::ffff:0.0.0.0", "1.2.3", "256.1.1.1", "::1.2.3.4", "::0.0.0.1", "::0.0.1.0", "64:ff9b::203.0.113.7", "64:ff9b::cb00:7107", "::ffff:0:203.0.113.7"];
	const random = [];
	for (let i = 0; i < 400; i++) {
		const kind = rnd(6);
		if (kind === 0) random.push(v4());
		else if (kind === 1) random.push(Array.from({ length: 8 }, hex).join(":"));
		else if (kind === 2) random.push(`::ffff:${v4()}`);
		else if (kind === 3) random.push(`::ffff:${hex()}:${hex()}`);
		else if (kind === 4) random.push(`::${v4()}`);
		else random.push(`${hex()}:${hex()}::${hex()}`);
	}
	random.push(...Array.from({ length: 20 }, () => `127.${rnd(256)}.${rnd(256)}.${rnd(256)}`), ...Array.from({ length: 20 }, () => `::ffff:127.${rnd(256)}.${rnd(256)}.${rnd(256)}`));
	const inputs = [...fixed, ...random];
	const countries = ["DE", "de", " fi ", "XX", "xx", "T1", "DEU", "", "A1", "Zz"];

	writeFileSync(
		join(dir, "cases.php"),
		`<?php
declare( strict_types=1 );
require ${JSON.stringify(join(plugin, "src/Proxy/ClientAddress.php"))};
use Infinitnet\\CookielessAnalyticsWP\\Proxy\\ClientAddress;
$in  = json_decode( (string) file_get_contents( 'php://stdin' ), true );
$out = array( 'ip' => array(), 'country' => array() );
foreach ( $in['ip'] as $v ) {
	$r           = ClientAddress::derive( $v, array(), '', array() );
	$out['ip'][] = array( 'in' => $v, 'ip' => $r['ip'], 'reason' => $r['reason'] );
}
foreach ( $in['country'] as $c ) {
	$out['country'][] = array( 'in' => $c, 'out' => ClientAddress::country( $c ) );
}
echo json_encode( $out );
`,
	);
	const r = spawnSync(php, [join(dir, "cases.php")], { input: JSON.stringify({ ip: inputs, country: countries }), env, encoding: "utf8" });
	if (r.status !== 0) throw new Error(`php failed: ${r.stderr}`);
	const out = JSON.parse(r.stdout);

	const facts = (ip, country) => forwardedFacts(new Headers({ "x-ec-client-ip": ip, ...(country !== undefined ? { "x-ec-country": country } : {}) }));
	const bad = [];
	let forwardedCount = 0;
	for (const c of out.ip) {
		if (c.ip) {
			forwardedCount++;
			const e = facts(c.ip);
			if (!e || e.ip !== c.ip) bad.push(`plugin forwards ${c.ip} (from ${c.in}); engine: ${e ? e.ip : "refused"}`);
		} else if (c.reason === "not_visitor" && facts(c.in) !== null) {
			bad.push(`plugin refuses ${c.in} as not a visitor; the engine accepts it`);
		}
	}
	for (const c of out.country) {
		const e = facts("203.0.113.7", c.in)?.country ?? "";
		if (e !== c.out) bad.push(`country ${JSON.stringify(c.in)}: plugin ${JSON.stringify(c.out)}, engine ${JSON.stringify(e)}`);
	}
	console.log(`${out.ip.length} addresses (${forwardedCount} forwarded by the plugin), ${out.country.length} countries checked against the engine's forwardedFacts()`);
	for (const b of bad) console.log(`MISMATCH ${b}`);
	console.log(bad.length ? `${bad.length} mismatches` : "all agree");
	process.exitCode = bad.length ? 1 : 0;
} finally {
	rmSync(dir, { recursive: true, force: true });
}

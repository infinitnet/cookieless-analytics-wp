#!/usr/bin/env node
// Starts WordPress Playground (Node, WebAssembly, no Docker) with this plugin and WooCommerce, or runs the
// activation smoke check and exits.
//
// Usage: node scripts/playground.mjs [--min] [--smoke] [--no-wc] [--php 8.5] [--wp 7.1.5] [--wc 11.3.1]
//                                    [--port 9400] [--mount /host:/vfs]... [--run /vfs/setup.php]... [--out <dir>]
//                                    [--no-login] [--define NAME value]...
//   (default)  server on http://127.0.0.1:<port> until Ctrl+C, logged in as the administrator
//   --no-login server without Playground's auto-login. With auto-login every request that lacks the cookie
//              `playground_auto_login_already_happened` is logged in as the administrator, so a visitor is never a
//              visitor; test servers use --no-login and log in through wp-login.php when they need a user
//   --define   a PHP string constant for every request, passed to the CLI (for example WP_ENVIRONMENT_TYPE local)
//   --smoke    activation smoke check: installs WooCommerce, activates the plugin, writes <out>/smoke.json,
//              exits non-zero when a check fails
//   --run      a PHP file (path inside Playground, from a --mount) required after activation, for fixtures
//   --min      the minimum versions from the plugin header: PHP 8.1, WordPress 7.0, WooCommerce 11.2.0
//
// Every run uses its own temporary directory under $TMPDIR and deletes it on exit, so no Playground site is
// left on disk. Node runs with --max-old-space-size=512 unless NODE_OPTIONS already sets a limit. The peak
// resident memory of the whole process tree is reported when the run ends.
import { spawn } from "node:child_process";
import { mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { basename, join, resolve } from "node:path";
import { CACHE_DIR as cache, cached as download, ROOT as root } from "./lib/zip-cache.mjs";

const SLUG = "cookieless-analytics-for-woocommerce";
const LATEST = { php: "8.5", wp: "7.1.5", wc: "11.3.1" };
const MINIMUM = { php: "8.1", wp: "7.0", wc: "11.2.0" };

const args = process.argv.slice(2);
const flag = (name) => args.includes(name);
const opt = (name, fallback) => {
	const i = args.indexOf(name);
	return i >= 0 && args[i + 1] ? args[i + 1] : fallback;
};
const many = (name) => args.flatMap((a, i) => (a === name && args[i + 1] ? [args[i + 1]] : []));
// `--define NAME value`: two values per flag.
const defines = args.flatMap((a, i) => (a === "--define" ? [[args[i + 1], args[i + 2]]] : []));
for (const [name, value] of defines) {
	if (!/^[A-Za-z_][A-Za-z0-9_]*$/.test(name || "") || value === undefined) {
		console.error("usage: --define NAME value");
		process.exit(2);
	}
}

const base = flag("--min") ? MINIMUM : LATEST;
const php = opt("--php", base.php);
const wp = opt("--wp", base.wp);
const wc = flag("--no-wc") ? "" : opt("--wc", base.wc);
const port = opt("--port", "9400");
const smoke = flag("--smoke");
const out = resolve(opt("--out", join(root, ".playground", smoke ? `smoke-${php}` : "server")));
mkdirSync(out, { recursive: true });

const wpZip = /^\d+\.\d+(\.\d+)?$/.test(wp) ? `https://downloads.wordpress.org/release/wordpress-${wp}.zip` : wp;
const work = mkdtempSync(join(process.env.TMPDIR || tmpdir(), "cawp-playground-"));

// Plugin ZIPs are downloaded once into a local cache with retries and a long timeout (scripts/lib/zip-cache.mjs),
// then installed from the mounted cache: a download inside Playground has no retry and fails the whole run on one
// broken transfer.
mkdirSync(cache, { recursive: true });
const cached = (name, url) => `/cawp-cache/${basename(download(name, url))}`;

const steps = [];
if (wc) {
	steps.push({
		step: "installPlugin",
		pluginData: { resource: "vfs", path: cached(`woocommerce.${wc}.zip`, `https://downloads.wordpress.org/plugin/woocommerce.${wc}.zip`) },
		options: { activate: true },
	});
}
steps.push({ step: "activatePlugin", pluginPath: `${SLUG}/${SLUG}.php` });
for (const file of [...many("--run"), ...(smoke ? ["/cawp-tools/smoke.php"] : [])]) {
	steps.push({ step: "runPHP", code: `<?php require '/wordpress/wp-load.php'; require ${JSON.stringify(file)};` });
}
const blueprint = {
	$schema: "https://playground.wordpress.net/blueprint-schema.json",
	// Without preferredVersions a blueprint resets WordPress to "latest" and ignores --wp.
	preferredVersions: { php, wp: wpZip },
	features: { networking: true },
	steps,
};
const bpFile = join(work, "blueprint.json");
writeFileSync(bpFile, JSON.stringify(blueprint, null, "\t"));

const cli = join(root, "node_modules/@wp-playground/cli/wp-playground.js");
const cliArgs = [
	cli,
	smoke ? "run-blueprint" : "server",
	`--php=${php}`,
	`--wp=${wpZip}`,
	`--blueprint=${bpFile}`,
	`--mount=${join(root, SLUG)}:/wordpress/wp-content/plugins/${SLUG}`,
	`--mount=${join(root, "scripts/playground")}:/cawp-tools`,
	`--mount=${out}:/cawp-out`,
	`--mount=${cache}:/cawp-cache`,
	...many("--mount").map((m) => `--mount=${m}`),
	...defines.flatMap(([name, value]) => ["--define", name, value]),
];
// run-blueprint has no --workers option; the server runs one worker to keep memory down.
if (!smoke) cliArgs.push(`--port=${port}`, "--workers=1");
if (!smoke && !flag("--no-login")) cliArgs.push("--login");

const env = { ...process.env, TMPDIR: work };
if (!/max-old-space-size/.test(env.NODE_OPTIONS || "")) env.NODE_OPTIONS = `${env.NODE_OPTIONS || ""} --max-old-space-size=512`.trim();

// Peak resident memory of the child and all its descendants, sampled once per second.
const rssTree = (pid) => {
	let kb = 0;
	const walk = (p) => {
		try {
			const status = readFileSync(`/proc/${p}/status`, "utf8");
			kb += Number(/^VmRSS:\s+(\d+)/m.exec(status)?.[1] || 0);
			for (const t of readdirSync(`/proc/${p}/task`)) {
				for (const c of readFileSync(`/proc/${p}/task/${t}/children`, "utf8").split(/\s+/).filter(Boolean)) walk(c);
			}
		} catch {
			// Process ended between two reads.
		}
	};
	walk(pid);
	return Math.round(kb / 1024);
};

let cleaned = false;
const cleanup = () => {
	if (cleaned) return;
	cleaned = true;
	rmSync(work, { recursive: true, force: true });
};

console.log(`Playground: PHP ${php}, WordPress ${wp}, WooCommerce ${wc || "none"}, ${smoke ? "smoke run" : `server on port ${port}${flag("--no-login") ? ", no auto-login" : ""}`}`);
const child = spawn(process.execPath, cliArgs, { cwd: root, env, stdio: "inherit" });
let peak = 0;
const sampler = setInterval(() => {
	peak = Math.max(peak, rssTree(child.pid));
}, 1000);
for (const sig of ["SIGINT", "SIGTERM"]) process.on(sig, () => child.kill(sig));

child.on("exit", (code, signal) => {
	clearInterval(sampler);
	cleanup();
	console.log(`Playground exited (${signal || code}); peak resident memory of the process tree: ${peak} MB`);
	let status = code ?? 1;
	if (smoke) {
		let result = null;
		try {
			result = JSON.parse(readFileSync(join(out, "smoke.json"), "utf8"));
		} catch {
			console.error(`smoke: no result in ${out}/smoke.json`);
			status = 1;
		}
		if (result) {
			result.peak_rss_mb = peak;
			writeFileSync(join(out, "smoke.json"), JSON.stringify(result, null, "\t"));
			console.log(JSON.stringify(result, null, 2));
			if (!result.ok) status = 1;
		}
	}
	process.exit(status);
});
process.on("exit", cleanup);

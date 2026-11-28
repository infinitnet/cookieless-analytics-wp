#!/usr/bin/env node
// Runs the Playground and browser suites against one Playground server and the mock engine.
//
// Usage: node tools/run-tests.mjs [--playground] [--e2e] [--wc [version]] [--strict] [--keep]
//                                 [--php 8.5] [--wp 7.1.5] [--only <file substring[,substring]>] [--grep <regex>]
//   (default)     both groups: cookieless-analytics-for-woocommerce/tests/playground/*.test.mjs and tests-e2e/*.e2e.mjs
//   --wc          install WooCommerce from the local ZIP cache (default: none, the front end and admin suites
//                 do not need it)
//   --strict      pending tests fail (use once lanes A and B are merged)
//   --keep        keep the run directory's logs (the Playground directory is always deleted)
//   --grep        run only tests whose name matches (node --test-name-pattern), for example one scenario
//   --serve       start the mock and Playground exactly as for a run, print the environment, run no suite and
//                 wait for Ctrl+C (or SIGTERM to this process); for writing suites and browser selectors
//
// Environment: CAWP_ENGINE_DIR or CAWP_ENGINE_PKG (the real page script, see tools/mock-engine/README.md),
// CAWP_CHROME (Chrome or Chromium binary for the e2e group; default: the playwright-core download).
//
// Rules kept here: one Playground at a time, one worker, Node heap 512 MB, at least 1.5 GB free disk before
// the start, every temporary directory deleted at the end, suites one at a time with generous timeouts.
import { spawn } from "node:child_process";
import { randomBytes } from "node:crypto";
import { cpSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { assertDisk, freePort } from "./lib/host.mjs";
import { startPlayground } from "./lib/playground-server.mjs";
import { themeDir } from "./lib/themes.mjs";
import { createMockEngine } from "./mock-engine/mock-engine.mjs";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const SLUG = "cookieless-analytics-for-woocommerce";
const args = process.argv.slice(2);
const flag = (n) => args.includes(n);
const opt = (n, fallback) => {
	const i = args.indexOf(n);
	return i >= 0 && args[i + 1] && !args[i + 1].startsWith("--") ? args[i + 1] : fallback;
};

const groups = flag("--playground") || flag("--e2e") ? { playground: flag("--playground"), e2e: flag("--e2e") } : { playground: true, e2e: true };
const wc = flag("--wc") ? opt("--wc", "") || "11.3.1" : false;
const only = opt("--only", "");

if (!/max-old-space-size/.test(process.env.NODE_OPTIONS || "")) process.env.NODE_OPTIONS = `${process.env.NODE_OPTIONS || ""} --max-old-space-size=512`.trim();

const scratch = process.env.TMPDIR || tmpdir();
console.log(`disk: ${assertDisk(scratch, "before the run")} GB free on ${scratch}`);

const files = [];
const pick = (dir, suffix) => {
	if (!existsSync(dir)) return;
	const wanted = only ? only.split(",").filter(Boolean) : [];
	for (const f of readdirSync(dir).sort()) if (f.endsWith(suffix) && (!wanted.length || wanted.some((w) => f.includes(w)))) files.push(join(dir, f));
};
if (groups.playground) pick(join(root, SLUG, "tests/playground"), ".test.mjs");
if (groups.e2e) pick(join(root, "tests-e2e"), ".e2e.mjs");
if (!files.length && !flag("--serve")) {
	console.error("no suite files selected");
	process.exit(2);
}

const runDir = mkdtempSync(join(scratch, "cawp-run-"));
const shared = join(runDir, "run");
const outDir = join(runDir, "out");
mkdirSync(shared, { recursive: true });
mkdirSync(outDir, { recursive: true });
const token = randomBytes(24).toString("hex");
writeFileSync(join(shared, "token"), token);

let mock;
let pg;
let status = 1;
const cleanup = async () => {
	if (pg) {
		const { left } = await pg.stop();
		if (left.length) console.error(`WARNING: Playground left ${left.join(", ")} in its temporary directory (deleted now)`);
		pg = null;
	}
	if (mock) {
		await mock.close();
		mock = null;
	}
	const results = join(root, ".playground", "test-results", new Date().toISOString().replace(/[:.]/g, "-"));
	if (flag("--keep") || status !== 0) {
		mkdirSync(results, { recursive: true });
		for (const f of ["playground.log", "out"]) if (existsSync(join(runDir, f))) cpSync(join(runDir, f), join(results, f), { recursive: true });
		console.log(`logs kept in ${results}`);
	}
	rmSync(runDir, { recursive: true, force: true });
};
for (const sig of ["SIGINT", "SIGTERM"]) {
	process.on(sig, async () => {
		await cleanup();
		process.exit(130);
	});
}

try {
	mock = createMockEngine({ quiet: true });
	const mockPort = await freePort(8787);
	const mockUrl = await mock.listen(mockPort);
	writeFileSync(join(shared, "mock-url"), mockUrl);
	console.log(`mock engine ${mockUrl}: engine ${mock.engine.version ?? "unknown"}, page script from ${mock.engine.source}`);

	const port = await freePort(9400);
	const pluginTests = join(root, SLUG, "tests/playground");
	console.log(`starting Playground on port ${port} (WooCommerce: ${wc || "none"}); this takes a few minutes`);
	pg = await startPlayground({
		root,
		port,
		runDir,
		outDir,
		wc,
		php: opt("--php", undefined),
		wp: opt("--wp", undefined),
		mounts: [
			`${join(pluginTests, "mu")}:/wordpress/wp-content/mu-plugins`,
			`${join(pluginTests, "themes/cawp-classic")}:/wordpress/wp-content/themes/cawp-classic`,
			`${shared}:/cawp-run`,
			// With WooCommerce: Storefront, the classic theme of the store suites.
			...(wc ? [`${themeDir("storefront")}:/wordpress/wp-content/themes/storefront`] : []),
		],
		runs: [`/wordpress/wp-content/plugins/${SLUG}/tests/playground/setup.php`],
	});
	const setup = existsSync(join(outDir, "setup.json")) ? JSON.parse(readFileSync(join(outDir, "setup.json"), "utf8")) : null;
	const probe = await (await fetch(`${pg.url}/?cawp_test=probe`, { headers: { "x-cawp-test": token } })).json();
	console.log(`runtime: PHP ${probe.versions.php}, WordPress ${probe.versions.wp}, WooCommerce ${probe.versions.wc ?? "none"}, theme ${probe.versions.theme} (block theme: ${probe.versions.block})`);
	console.log(`plugin parts present: ${Object.entries(probe.features).map(([k, v]) => `${k}=${typeof v === "boolean" ? (v ? "yes" : "no") : v || "-"}`).join(", ")}`);
	if (setup) console.log(`setup: users ${JSON.stringify(setup.users)}, themes ${setup.themes.join(", ")}`);
	console.log(`disk: ${assertDisk(scratch, "with Playground running")} GB free`);

	const env = { ...process.env, CAWP_WP_URL: pg.url, CAWP_MOCK_URL: mockUrl, CAWP_TEST_TOKEN: token, CAWP_OUT: outDir, CAWP_STRICT: flag("--strict") ? "1" : "0" };
	if (flag("--serve")) {
		// Inside the run directory, which the cleanup deletes on every way out.
		const envFile = join(runDir, "serve.env");
		writeFileSync(envFile, ["CAWP_WP_URL", "CAWP_MOCK_URL", "CAWP_TEST_TOKEN", "CAWP_OUT"].map((k) => `export ${k}=${env[k]}`).join("\n") + "\n");
		console.log(`serving; environment for suites written to ${envFile} (deleted on stop). Stop with Ctrl+C or SIGTERM to pid ${process.pid}.`);
		await new Promise((r) => {
			process.once("SIGINT", r);
			process.once("SIGTERM", r);
		});
		rmSync(envFile, { force: true });
		status = 0;
		throw Object.assign(new Error("served"), { served: true });
	}
	const grep = opt("--grep", "");
	const testArgs = ["--test", "--test-concurrency=1", "--test-timeout=900000", "--test-reporter=spec", ...(grep ? [`--test-name-pattern=${grep}`] : []), ...files];
	console.log(`suites: ${files.map((f) => f.slice(root.length + 1)).join(", ")}`);
	const child = spawn(process.execPath, testArgs, { cwd: root, env, stdio: "inherit" });
	status = await new Promise((r) => child.on("exit", (code) => r(code ?? 1)));
} catch (err) {
	if (!err?.served) {
		console.error(String(err?.stack || err));
		status = 1;
	}
} finally {
	await cleanup();
}
console.log(`disk after the run: ${assertDisk(scratch, "after the run")} GB free`);
process.exit(status);

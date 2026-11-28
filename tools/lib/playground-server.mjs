// Starts one Playground server through scripts/playground.mjs (Node, WebAssembly, no Docker) and stops it by pid.
//
// scripts/playground.mjs creates its own `cawp-playground-*` directory under TMPDIR and deletes it on exit. The
// server is started with TMPDIR set to a directory of this run, so after the stop that directory must be empty;
// stop() checks it and deletes it, and reports anything that was left.
import { spawn } from "node:child_process";
import { createWriteStream, existsSync, mkdirSync, readdirSync, rmSync } from "node:fs";
import { join } from "node:path";
import { sleep, waitExit } from "./host.mjs";

/**
 * @param {object} o
 * @param {string} o.root     repository root
 * @param {number} o.port     server port
 * @param {string} o.runDir   directory of this run (tmp/ and logs go there)
 * @param {string} o.outDir   mounted as /cawp-out
 * @param {string[]} o.mounts extra `host:vfs` mounts
 * @param {string[]} o.runs   PHP files (Playground paths) required after activation
 * @param {string|false} o.wc WooCommerce version, or false for none
 * @param {string} [o.php]
 * @param {string} [o.wp]
 */
export async function startPlayground(o) {
	const tmp = join(o.runDir, "tmp");
	mkdirSync(tmp, { recursive: true });
	const logFile = join(o.runDir, "playground.log");
	const log = createWriteStream(logFile);
	// No auto-login (visitors must stay visitors) and environment type `local` (the plugin accepts the mock engine on
	// 127.0.0.1 only there).
	const args = [join(o.root, "scripts/playground.mjs"), "--port", String(o.port), "--out", o.outDir, "--no-login", "--define", "WP_ENVIRONMENT_TYPE", "local"];
	if (o.wc === false) args.push("--no-wc");
	else if (o.wc) args.push("--wc", o.wc);
	if (o.php) args.push("--php", o.php);
	if (o.wp) args.push("--wp", o.wp);
	for (const m of o.mounts ?? []) args.push("--mount", m);
	for (const r of o.runs ?? []) args.push("--run", r);
	const env = { ...process.env, TMPDIR: tmp };
	if (!/max-old-space-size/.test(env.NODE_OPTIONS || "")) env.NODE_OPTIONS = `${env.NODE_OPTIONS || ""} --max-old-space-size=512`.trim();
	const child = spawn(process.execPath, args, { cwd: o.root, env, stdio: ["ignore", "pipe", "pipe"] });
	let text = "";
	const onData = (d) => {
		log.write(d);
		text += d.toString();
		if (text.length > 200000) text = text.slice(-100000);
	};
	child.stdout.on("data", onData);
	child.stderr.on("data", onData);
	const url = `http://127.0.0.1:${o.port}`;

	async function stop() {
		if (child.exitCode === null && child.signalCode === null) {
			child.kill("SIGINT");
			if ((await waitExit(child, 120000)) === null && child.exitCode === null) {
				child.kill("SIGTERM");
				await waitExit(child, 30000);
			}
		}
		log.end();
		const left = existsSync(tmp) ? readdirSync(tmp) : [];
		rmSync(tmp, { recursive: true, force: true });
		return { left, logFile };
	}

	// Real wait condition: the server prints "Ready!" once WordPress and the blueprint are done.
	const end = Date.now() + 15 * 60_000;
	while (!/Ready!/.test(text)) {
		if (child.exitCode !== null || child.signalCode !== null) {
			await stop();
			throw new Error(`Playground exited before it was ready; see ${logFile}\n${text.slice(-2000)}`);
		}
		if (Date.now() > end) {
			await stop();
			throw new Error(`Playground not ready after 15 minutes; see ${logFile}`);
		}
		await sleep(1000);
	}
	// The first request after "Ready!" can fail while the worker warms up: wait for a 200 from the site.
	const end200 = Date.now() + 5 * 60_000;
	for (;;) {
		try {
			const r = await fetch(`${url}/`, { signal: AbortSignal.timeout(120_000) });
			await r.arrayBuffer();
			if (r.status === 200) break;
		} catch {
			// Worker still starting.
		}
		if (Date.now() > end200) {
			await stop();
			throw new Error(`Playground answered no 200 within 5 minutes; see ${logFile}`);
		}
		await sleep(2000);
	}
	return { url, child, stop, logFile, output: () => text };
}

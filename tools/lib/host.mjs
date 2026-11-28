// Host checks of the test runners: free disk, free ports, a child process stopped by its own pid.
import { statfsSync } from "node:fs";
import { createServer } from "node:net";

export const MIN_FREE_BYTES = 1.5 * 1024 ** 3;

/** Free bytes for unprivileged users on the file system that holds `path`. */
export function freeBytes(path) {
	const s = statfsSync(path);
	return Number(s.bavail) * Number(s.bsize);
}

/** Throws when less than 1.5 GB is free: a full disk kills the run and leaves Playground directories behind. */
export function assertDisk(path, label = "") {
	const free = freeBytes(path);
	const gb = (free / 1024 ** 3).toFixed(1);
	if (free < MIN_FREE_BYTES) throw new Error(`only ${gb} GB free on ${path}${label ? ` (${label})` : ""}; at least 1.5 GB is needed, aborting`);
	return gb;
}

/** Whether a TCP port on 127.0.0.1 is free. */
export function portFree(port) {
	return new Promise((resolve) => {
		const s = createServer();
		s.once("error", () => resolve(false));
		s.listen(port, "127.0.0.1", () => s.close(() => resolve(true)));
	});
}

/** The first free port from `start` on. */
export async function freePort(start) {
	for (let p = start; p < start + 200; p++) if (await portFree(p)) return p;
	throw new Error(`no free port from ${start}`);
}

/** Waits for a child process to exit; resolves to its exit code, or null after the timeout. */
export function waitExit(child, ms) {
	if (child.exitCode !== null || child.signalCode !== null) return Promise.resolve(child.exitCode);
	return new Promise((resolve) => {
		const timer = setTimeout(() => resolve(null), ms);
		child.once("exit", (code) => {
			clearTimeout(timer);
			resolve(code);
		});
	});
}

export const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

/** Polls `fn` until it returns a truthy value or the time is up; returns that value or null. */
export async function waitFor(fn, { timeout = 30000, interval = 500 } = {}) {
	const end = Date.now() + timeout;
	for (;;) {
		const v = await fn();
		if (v) return v;
		if (Date.now() > end) return null;
		await sleep(interval);
	}
}

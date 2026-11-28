#!/usr/bin/env node
// Starts the mock engine on 127.0.0.1 until Ctrl+C.
//
// Usage: node tools/mock-engine/cli.mjs [--port 8787] [--no-proxy] [--namespace __ec] [--rate 60]
//   Needs CAWP_ENGINE_DIR (engine checkout) or CAWP_ENGINE_PKG (installed engine package), see engine-source.mjs.
import { createMockEngine } from "./mock-engine.mjs";

const args = process.argv.slice(2);
const opt = (name, fallback) => {
	const i = args.indexOf(name);
	return i >= 0 && args[i + 1] ? args[i + 1] : fallback;
};

const config = {};
if (args.includes("--no-proxy")) config.proxy = false;
if (opt("--namespace")) config.namespace = opt("--namespace");
if (opt("--rate")) config.agentRateLimitPerMinute = Number(opt("--rate"));

const mock = createMockEngine({ config });
const url = await mock.listen(Number(opt("--port", "8787")));
console.log(`mock engine on ${url}: engine ${mock.engine.version ?? "unknown"} script from ${mock.engine.source}, proxy capability ${mock.config.proxy ? "on" : "off"}`);
for (const sig of ["SIGINT", "SIGTERM"]) process.on(sig, () => mock.close().then(() => process.exit(0)));

// Loads the real engine artifacts the mock serves: the page script, the OpenAPI document of the agent API, the
// user agent list of the bot check and the currency list. Nothing is copied into this repository and no engine
// path is written here: the location comes from the environment.
//
//   CAWP_ENGINE_DIR  a checkout of the engine repository (read only). The page script is read from
//                    src/client/generated.ts, the OpenAPI document from docs/openapi.json, the lists from src/data/.
//   CAWP_ENGINE_PKG  an installed engine package directory (dist/ only). The page script is read from the bundle.
//
// Without either, the installed npm package `@infinitnet/cookieless-analytics` is tried from node_modules.
import { existsSync, readdirSync, readFileSync } from "node:fs";
import { createRequire } from "node:module";
import { join, resolve } from "node:path";

const SCRIPT_START = '"(function(){';

/** Reads a double quoted JavaScript string literal that starts at `start` (the opening quote). */
function readStringLiteral(text, start) {
	let i = start + 1;
	while (i < text.length) {
		const c = text[i];
		if (c === "\\") {
			i += 2;
			continue;
		}
		if (c === '"') break;
		i++;
	}
	if (i >= text.length) return null;
	const literal = text.slice(start, i + 1);
	try {
		return JSON.parse(literal);
	} catch {
		return null;
	}
}

function scriptFromGenerated(file) {
	const text = readFileSync(file, "utf8");
	const at = text.indexOf("export const PAGE_SCRIPT");
	if (at < 0) return null;
	const start = text.indexOf('"', at);
	const body = start < 0 ? null : readStringLiteral(text, start);
	return body && body.includes("__CFG__") ? body : null;
}

function scriptFromDist(dir) {
	if (!existsSync(dir)) return null;
	for (const name of readdirSync(dir).filter((n) => n.endsWith(".mjs") || n.endsWith(".js"))) {
		const text = readFileSync(join(dir, name), "utf8");
		let from = 0;
		for (;;) {
			const start = text.indexOf(SCRIPT_START, from);
			if (start < 0) break;
			const body = readStringLiteral(text, start);
			if (body && body.includes("__CFG__") && body.includes("optout")) return { body, file: join(dir, name) };
			from = start + 1;
		}
	}
	return null;
}

function readJson(file) {
	try {
		return JSON.parse(readFileSync(file, "utf8"));
	} catch {
		return null;
	}
}

function packageDir(root) {
	try {
		const req = createRequire(join(root, "package.json"));
		return resolve(req.resolve("@infinitnet/cookieless-analytics/package.json"), "..");
	} catch {
		return null;
	}
}

/**
 * Finds the engine artifacts.
 *
 * @param {{ engineDir?: string, enginePkg?: string, root?: string }} opts
 * @returns {{ pageScript: string, source: string, version: string | null, openapi: object | null, agents: object[] | null, currencies: object[] | null }}
 */
export function loadEngine(opts = {}) {
	const engineDir = opts.engineDir ?? process.env.CAWP_ENGINE_DIR ?? "";
	const pkgDir = opts.enginePkg ?? process.env.CAWP_ENGINE_PKG ?? (engineDir ? "" : packageDir(opts.root ?? process.cwd()) ?? "");
	const tried = [];
	for (const dir of [engineDir, pkgDir].filter(Boolean)) {
		const pkg = readJson(join(dir, "package.json"));
		const generated = join(dir, "src/client/generated.ts");
		let pageScript = null;
		let source = "";
		if (existsSync(generated)) {
			pageScript = scriptFromGenerated(generated);
			source = generated;
		}
		if (!pageScript) {
			const found = scriptFromDist(join(dir, "dist"));
			if (found) {
				pageScript = found.body;
				source = found.file;
			}
		}
		tried.push(dir);
		if (!pageScript) continue;
		const agents = readJson(join(dir, "src/data/agents.json"));
		const currencies = readJson(join(dir, "src/data/currencies.json"));
		return {
			pageScript,
			source,
			version: pkg?.version ?? null,
			openapi: readJson(join(dir, "docs/openapi.json")),
			agents: Array.isArray(agents) ? agents : null,
			currencies: Array.isArray(currencies) ? currencies : null,
		};
	}
	throw new Error(
		`The real engine page script was not found (tried: ${tried.join(", ") || "nothing"}). Set CAWP_ENGINE_DIR to a checkout of the engine repository or CAWP_ENGINE_PKG to an installed engine package.`,
	);
}

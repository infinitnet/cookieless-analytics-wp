#!/usr/bin/env node
// Source level mutation checks: applies one deliberate break from tools/mutations.json to a scratch copy of the
// repository, runs the suite that must catch it on Playground (WooCommerce on), and reports whether it went red.
//
// Usage: node tools/mutate.mjs [--list] [--id <id[,id]>] [--dry] [--keep-going]
//   --list   show the mutations and whether their anchor is present in this checkout, run nothing
//   --dry    check anchors only (same as --list, exit 1 when an anchor is missing)
//   --id     run only these mutations (default: every mutation whose anchor is present)
//
// A mutation whose anchor matches nothing is reported as pending (the guarded code is not merged or changed),
// never as caught. A run counts as caught only when the suite reports at least one failing test; a harness crash
// (no test result) counts as an error, not as caught. One Playground at a time; the scratch copy and every
// Playground directory are deleted after each mutation; at least 1.5 GB free disk is required before each run.
import { spawn } from "node:child_process";
import { cpSync, existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, statSync, symlinkSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, relative, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { assertDisk } from "./lib/host.mjs";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const SLUG = "cookieless-analytics-for-woocommerce";
const args = process.argv.slice(2);
const flag = (n) => args.includes(n);
const opt = (n, d) => {
	const i = args.indexOf(n);
	return i >= 0 && args[i + 1] && !args[i + 1].startsWith("--") ? args[i + 1] : d;
};
const { mutations } = JSON.parse(readFileSync(join(root, "tools/mutations.json"), "utf8"));
const wanted = opt("--id", "").split(",").filter(Boolean);

function phpFiles(dir) {
	if (!existsSync(dir)) return [];
	const out = [];
	for (const f of readdirSync(dir)) {
		const p = join(dir, f);
		if (statSync(p).isDirectory()) out.push(...phpFiles(p));
		else if (f.endsWith(".php")) out.push(p);
	}
	return out.sort();
}

/** Files under the mutation's directory where the anchor matches, with the match count. */
function anchors(m, base = join(root, SLUG)) {
	const re = new RegExp(m.find, `g${m.flags ?? ""}`);
	return phpFiles(join(base, m.dir))
		.map((f) => ({ file: relative(base, f), count: (readFileSync(f, "utf8").match(re) ?? []).length }))
		.filter((x) => x.count > 0);
}

const selected = mutations.filter((m) => !wanted.length || wanted.includes(m.id));
const plan = selected.map((m) => ({ ...m, hits: anchors(m) }));
for (const m of plan) {
	const where = m.hits.length ? m.hits.map((h) => `${h.file} (${h.count})`).join(", ") : "anchor not found: PENDING (code not merged or changed)";
	console.log(`${m.id.padEnd(26)} ${where}`);
}
if (flag("--list") || flag("--dry")) process.exit(flag("--dry") && plan.some((m) => !m.hits.length) ? 1 : 0);

const results = [];
for (const m of plan) {
	if (!m.hits.length) {
		results.push({ id: m.id, result: "pending", detail: `anchor ${m.find} not found under ${m.dir}` });
		continue;
	}
	const scratch = process.env.TMPDIR || tmpdir();
	assertDisk(scratch, `before mutation ${m.id}`);
	const copy = mkdtempSync(join(scratch, "cawp-mutant-"));
	let result;
	try {
		for (const part of ["package.json", "scripts", "tools", "tests-e2e", SLUG]) cpSync(join(root, part), join(copy, part), { recursive: true, dereference: false, filter: (src) => !src.includes(`${SLUG}/vendor`) });
		symlinkSync(join(root, "node_modules"), join(copy, "node_modules"));
		mkdirSync(join(copy, ".playground"), { recursive: true });
		symlinkSync(join(root, ".playground", "cache"), join(copy, ".playground", "cache"));
		const re = new RegExp(m.find, `g${m.flags ?? ""}`);
		for (const h of m.hits) {
			const f = join(copy, SLUG, h.file);
			writeFileSync(f, readFileSync(f, "utf8").replace(re, m.replace));
		}
		const runArgs = [join(copy, "tools/run-tests.mjs"), "--playground", "--wc", "--only", m.suite, ...(m.cases ? ["--grep", m.cases] : [])];
		console.log(`\n== ${m.id}: ${m.guards}\n   node ${runArgs.slice(1).join(" ")}`);
		const out = await new Promise((resolveRun) => {
			let text = "";
			const child = spawn(process.execPath, runArgs, { cwd: copy, env: { ...process.env, ...(m.env ?? {}), CAWP_STRICT: "0" }, stdio: ["ignore", "pipe", "pipe"] });
			const onData = (d) => {
				process.stdout.write(d);
				text += d.toString();
			};
			child.stdout.on("data", onData);
			child.stderr.on("data", onData);
			child.on("exit", (code) => resolveRun({ code, text }));
		});
		const fail = Number((/ℹ fail (\d+)/.exec(out.text) ?? [])[1] ?? -1);
		const pass = Number((/ℹ pass (\d+)/.exec(out.text) ?? [])[1] ?? -1);
		const todo = Number((/ℹ todo (\d+)/.exec(out.text) ?? [])[1] ?? -1);
		if (fail > 0) result = { id: m.id, result: "caught", detail: `${fail} failing, ${pass} passing` };
		else if (fail === 0 && pass > 0) result = { id: m.id, result: "survived", detail: `${pass} passing, ${todo} pending: the suite did not notice the break` };
		else if (fail === 0 && pass === 0) result = { id: m.id, result: "pending", detail: `no test ran (${todo} pending): the suite's checks need unmerged code` };
		else result = { id: m.id, result: "error", detail: `no test result, exit ${out.code}` };
	} finally {
		rmSync(copy, { recursive: true, force: true });
	}
	console.log(`== ${m.id}: ${result.result} (${result.detail})`);
	results.push(result);
}
const summary = join(root, ".playground", "mutations.json");
mkdirSync(dirname(summary), { recursive: true });
writeFileSync(summary, JSON.stringify({ at: new Date().toISOString(), results }, null, 2));
console.log("\nsummary:");
for (const r of results) console.log(`  ${r.id.padEnd(26)} ${r.result.padEnd(9)} ${r.detail}`);
process.exit(results.some((r) => r.result === "survived" || r.result === "error") ? 1 : 0);

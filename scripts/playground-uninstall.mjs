#!/usr/bin/env node
// Uninstall and network checks in WordPress Playground (Node, WebAssembly, no Docker): seeds every kind of plugin
// data, deactivates, runs WordPress's own uninstall_plugin() (which includes uninstall.php) and reads what is left
// with SQL. Steps live in cookieless-analytics-for-woocommerce/tests/playground/uninstall/uninstall-steps.php; each blueprint
// runPHP step is its own request, so the uninstall request does not have the plugin loaded.
//
// Usage: node scripts/playground-uninstall.mjs [--run single-on|single-off|multisite] [--php 8.5] [--wp 7.1.5]
//                                               [--wc 11.3.1]
//   single-on   single site, setting left at its default (on), HPOS with compatibility mode (both order storages)
//   single-off  single site, setting off, HPOS with compatibility mode
//   multisite   subdirectory network: site 1 default (on, HPOS with compatibility mode), site 2 off (legacy order
//               storage, WooCommerce activated on that site only), site 3 on without WooCommerce; per site and
//               network activation; uninstall from the main site
//   (default)   all three, one after the other (one Playground at a time)
//
// Every run has its own temporary directory under $TMPDIR and deletes it; results go to .playground/uninstall/.
import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync, existsSync } from "node:fs";
import { tmpdir } from "node:os";
import { basename, join } from "node:path";
import { assertDisk } from "../tools/lib/host.mjs";
import { CACHE_DIR, cached, ROOT } from "./lib/zip-cache.mjs";

const SLUG = "cookieless-analytics-for-woocommerce";
const FILE = `${SLUG}/${SLUG}.php`;
const STEPS = `/wordpress/wp-content/plugins/${SLUG}/tests/playground/uninstall/uninstall-steps.php`;
const KEYS = { 1: "aaaaaaaaaa0123456789", 2: "bbbbbbbbbb0123456789", 3: "cccccccccc0123456789" };
const PLUGIN_OPTIONS = ["cawp_api_key", "cawp_contract", "cawp_outbox_version", "cawp_proxy_check", "cawp_proxy_secret", "cawp_queue", "cawp_ref_secret", "cawp_settings"];
const FOREIGN = ["_transient_cawpother", "_transient_timeout_cawpother", "cawpother"];

const args = process.argv.slice(2);
const opt = (name, fallback) => {
	const i = args.indexOf(name);
	return i >= 0 && args[i + 1] ? args[i + 1] : fallback;
};
const php = opt("--php", "8.5");
const wp = opt("--wp", "7.1.5");
const wc = opt("--wc", "11.3.1");
const runs = opt("--run", "") ? [opt("--run", "")] : ["single-on", "single-off", "multisite"];
const wpZip = /^\d+\.\d+(\.\d+)?$/.test(wp) ? `https://downloads.wordpress.org/release/wordpress-${wp}.zip` : wp;
if (!/max-old-space-size/.test(process.env.NODE_OPTIONS || "")) process.env.NODE_OPTIONS = `${process.env.NODE_OPTIONS || ""} --max-old-space-size=512`.trim();
const scratch = process.env.TMPDIR || tmpdir();
const outRoot = join(ROOT, ".playground", "uninstall");
mkdirSync(outRoot, { recursive: true });
const wcZip = `/cawp-cache/${basename(cached(`woocommerce.${wc}.zip`, `https://downloads.wordpress.org/plugin/woocommerce.${wc}.zip`))}`;

/** A runPHP step that runs one step of uninstall-steps.php, booted as site `site` of the network (0: main site). */
function step(run, name, label, stepArgs = {}, site = 0) {
	const data = JSON.stringify({ run, name, label, args: stepArgs }).replace(/\\/g, "\\\\").replace(/'/g, "\\'");
	const boot = site
		? `$cawp_s = json_decode( file_get_contents( '/cawp-out/sites.json' ), true ); $_SERVER['HTTP_HOST'] = $cawp_s['domain']; $_SERVER['REQUEST_URI'] = $cawp_s['sites'][${site}];`
		: "";
	return { step: "runPHP", code: `<?php ${boot} require '/wordpress/wp-load.php'; $cawp_step = json_decode( '${data}', true ); require '${STEPS}';` };
}

function blueprint(run) {
	const s = (...a) => step(run, ...a);
	const wcStep = { step: "installPlugin", pluginData: { resource: "vfs", path: wcZip }, options: { activate: true } };
	if (run === "multisite") {
		return [
			{ step: "enableMultisite" },
			wcStep,
			s("sites", "sites"),
			s("activate", "activate-site3", { file: FILE }, 3),
			s("boot", "site2-before-network", {}, 2),
			s("activate", "activate-network", { file: FILE, network: true }),
			s("activate", "wc-site2", { file: "woocommerce/woocommerce.php" }, 2),
			s("boot", "boot-site2", {}, 2),
			s("storage", "storage-site1", { mode: "hpos-sync" }, 1),
			s("storage", "storage-site2", { mode: "posts" }, 2),
			s("seed", "seed-site1", { remove: null, site_key: KEYS[1] }, 1),
			s("seed", "seed-site2", { remove: false, site_key: KEYS[2] }, 2),
			s("seed", "seed-site3", { remove: true, site_key: KEYS[3] }, 3),
			s("boot", "boot-site2-seeded", {}, 2),
			s("snapshot", "pre"),
			s("deactivate", "deactivate", { network: true }),
			s("snapshot", "deactivated"),
			s("uninstall", "uninstall"),
			s("snapshot", "post"),
		];
	}
	return [
		wcStep,
		{ step: "activatePlugin", pluginPath: FILE },
		s("storage", "storage", { mode: "hpos-sync" }),
		s("boot", "boot"),
		s("seed", "seed", { remove: run === "single-off" ? false : null, site_key: KEYS[1] }),
		s("snapshot", "pre"),
		s("deactivate", "deactivate"),
		s("snapshot", "deactivated"),
		s("uninstall", "uninstall"),
		s("snapshot", "post"),
		s("activate", "reactivate", { file: FILE }),
		s("boot", "after-reinstall"),
	];
}

const count = (rows, key) => Number((rows ?? []).find((r) => r.meta_key === key)?.n ?? 0);
const actions = (snap, hook, status) => Number((snap.actions ?? []).find((r) => r.hook === hook && r.status === status)?.n ?? 0);
const noNotices = (res) => {
	for (const [label, entry] of Object.entries(res)) {
		assert.deepEqual(entry.notices, [], `${label}: no notice, warning or deprecation from plugin files`);
		assert.ok(!entry.result?.exception, `${label}: ${entry.result?.exception}`);
		assert.ok(!entry.result?.error, `${label}: ${entry.result?.error}`);
	}
};

/** A site seeded with every kind of data, before uninstall. */
function assertSeeded(pre, { woo, hposMeta, postsMeta }) {
	for (const o of [...PLUGIN_OPTIONS.filter((x) => woo || x !== "cawp_outbox_version"), "cawp_lock_flush", "_transient_cawp_last_check", `_transient_cawp_v_${"ab".repeat(16)}`, ...FOREIGN]) assert.ok(pre.options.includes(o), `seeded: ${o} on ${pre.prefix}`);
	assert.deepEqual([...new Set(pre.cron)].sort(), ["cawp_cleanup", "cawp_flush"], "seeded: WP-Cron fallback events");
	if (!woo) return;
	assert.equal(pre.outbox, true, "seeded: outbox table");
	assert.ok(actions(pre, "cawp_flush", "pending") >= 1 && actions(pre, "cawp_cleanup", "pending") === 1, "seeded: pending actions");
	assert.equal(actions(pre, "cawp_flush", "complete"), 1, "seeded: a past action");
	assert.equal(pre.group, 1, "seeded: action group");
	assert.equal(count(pre.meta.hpos, "_cawp_reported"), hposMeta, "seeded: HPOS order meta");
	assert.equal(count(pre.meta.posts, "_cawp_reported"), postsMeta, "seeded: post meta");
	assert.equal(count(pre.meta.hpos, "_cawp_objected"), hposMeta, "seeded: HPOS objection meta");
	assert.equal(count(pre.meta.posts, "_cawp_objected"), postsMeta, "seeded: objection post meta");
}

/** After deactivation (on a network: network wide): no scheduled job of the plugin is left on the site. */
function assertDeactivated(site, { woo }) {
	assert.deepEqual(site.cron, [], `${site.prefix}: WP-Cron fallback events removed on deactivation`);
	if (woo) assert.equal(actions(site, "cawp_flush", "pending") + actions(site, "cawp_cleanup", "pending"), 0, `${site.prefix}: no pending action of the queue after deactivation`);
}

/** After uninstall with "Remove all plugin data on uninstall" on. */
function assertRemoved(post, { woo }) {
	assert.deepEqual(post.options, FOREIGN, `${post.prefix}: only foreign options stay`);
	assert.deepEqual(post.cron, [], `${post.prefix}: WP-Cron fallback cleared`);
	assert.equal(post.outbox, false, `${post.prefix}: outbox table dropped`);
	if (!woo) {
		assert.equal(post.actions, undefined, `${post.prefix}: no Action Scheduler table on this site`);
		return;
	}
	assert.deepEqual(post.actions.map((r) => r.hook), ["example_other_hook"], `${post.prefix}: only foreign actions stay`);
	assert.equal(post.logs, 0, `${post.prefix}: no log of the queue's actions`);
	assert.equal(post.orphan_logs, 0, `${post.prefix}: no orphaned logs`);
	assert.equal(post.group, 0, `${post.prefix}: action group removed`);
	assert.equal(count(post.meta.hpos, "_cawp_reported"), 0, `${post.prefix}: HPOS order meta removed`);
	assert.equal(count(post.meta.posts, "_cawp_reported"), 0, `${post.prefix}: post meta removed`);
	assert.equal(count(post.meta.hpos, "_cawp_objected") + count(post.meta.posts, "_cawp_objected"), 0, `${post.prefix}: objection meta removed`);
	assert.equal(count(post.meta.posts, "_other_meta") + count(post.meta.hpos, "_other_meta") > 0, true, `${post.prefix}: foreign order meta kept`);
}

/** After uninstall with the setting off. */
function assertKept(pre, post, { hposMeta, postsMeta }) {
	assert.deepEqual(post.options, [...PLUGIN_OPTIONS, ...FOREIGN].sort(), `${post.prefix}: settings kept; locks and transients removed`);
	assert.deepEqual(post.settings, pre.settings, `${post.prefix}: settings unchanged`);
	assert.equal(post.ref, pre.ref, `${post.prefix}: order reference secret unchanged`);
	assert.deepEqual(post.cron, [], `${post.prefix}: WP-Cron fallback cleared`);
	assert.equal(post.outbox, true, `${post.prefix}: outbox table kept`);
	assert.equal(actions(post, "cawp_flush", "pending") + actions(post, "cawp_cleanup", "pending"), 0, `${post.prefix}: no pending action of the queue`);
	assert.equal(actions(post, "cawp_flush", "complete"), 1, `${post.prefix}: past action kept`);
	assert.equal(post.group, 1, `${post.prefix}: action group kept`);
	assert.equal(count(post.meta.hpos, "_cawp_reported"), hposMeta, `${post.prefix}: HPOS order meta kept`);
	assert.equal(count(post.meta.posts, "_cawp_reported"), postsMeta, `${post.prefix}: post meta kept`);
	assert.equal(count(post.meta.hpos, "_cawp_objected"), hposMeta, `${post.prefix}: HPOS objection meta kept`);
	assert.equal(count(post.meta.posts, "_cawp_objected"), postsMeta, `${post.prefix}: objection post meta kept`);
}

function check(run, res) {
	noNotices(res);
	const u = res.uninstall.result;
	assert.equal(u.plugin_loaded_before, false, "the uninstall request does not have the plugin loaded");
	assert.equal(u.active_before, false, "the plugin was deactivated before uninstall");
	if (run !== "multisite") {
		const boot = res.boot.result;
		assert.equal(boot.hpos, true, "HPOS on");
		assert.equal(boot.sync, "yes", "compatibility mode on");
		assert.equal(boot.outbox, true, "outbox table created on first use");
		const pre = res.pre.result["1"];
		const post = res.post.result["1"];
		assertSeeded(pre, { woo: true, hposMeta: 2, postsMeta: 2 });
		assertDeactivated(res.deactivated.result["1"], { woo: true });
		const again = res["after-reinstall"].result;
		if (run === "single-on") {
			assertRemoved(post, { woo: true });
			assert.notEqual(res.reactivate.result.ref, pre.ref, "a reinstall starts with a new order reference secret");
			assert.equal(again.site_key, "", "a reinstall starts unconfigured");
			assert.equal(again.outbox, true, "a reinstall creates the outbox table again");
		} else {
			assertKept(pre, post, { hposMeta: 2, postsMeta: 2 });
			assert.equal(res.reactivate.result.ref, pre.ref, "a reinstall keeps the order reference secret");
			assert.equal(again.site_key, KEYS[1], "a reinstall finds the settings");
			assert.equal(again.outbox, true, "a reinstall finds the outbox table");
		}
		return;
	}
	const ids = Object.keys(res.sites.result.sites).sort();
	assert.deepEqual(ids, ["1", "2", "3"], "three sites");
	assert.ok(res["activate-site3"].result.ref, "per site activation on site 3 created its order reference secret");
	assert.equal(res["site2-before-network"].result.active, false, "not active on site 2 before the network activation");
	assert.equal(res["site2-before-network"].result.ref, null, "site 2 has no secret of site 3");
	const b2 = res["boot-site2"].result;
	assert.equal(b2.blog_id, 2, "booted as site 2");
	assert.equal(b2.network_active, true, "network activated");
	assert.ok(b2.wc, "WooCommerce on site 2");
	assert.equal(b2.woo, "active", "store module active on site 2");
	assert.equal(b2.outbox, true, "site 2's outbox table created on first use");
	assert.equal(b2.prefix, "wp_2_", "site 2 tables");
	assert.equal(res["boot-site2-seeded"].result.site_key, KEYS[2], "site 2 reads its own settings");
	assert.equal(res["storage-site1"].result.mode, "hpos-sync");
	const pre = res.pre.result;
	const post = res.post.result;
	assert.deepEqual([pre["1"].settings.site_key, pre["2"].settings.site_key, pre["3"].settings.site_key], [KEYS[1], KEYS[2], KEYS[3]], "settings per site");
	assert.equal(new Set([pre["1"].ref, pre["2"].ref, pre["3"].ref]).size, 3, "an order reference secret per site");
	assertSeeded(pre["1"], { woo: true, hposMeta: 2, postsMeta: 2 });
	assertSeeded(pre["2"], { woo: true, hposMeta: 0, postsMeta: 2 });
	assertSeeded(pre["3"], { woo: false });
	const off = res.deactivated.result;
	assertDeactivated(off["1"], { woo: true });
	assertDeactivated(off["2"], { woo: true });
	assertDeactivated(off["3"], { woo: false });
	assertRemoved(post["1"], { woo: true });
	assertKept(pre["2"], post["2"], { hposMeta: 0, postsMeta: 2 });
	assertRemoved(post["3"], { woo: false });
	assert.equal(u.blog_after, 1, "uninstall ends on the site it started on");
}

let failed = 0;
for (const run of runs) {
	console.log(`disk: ${assertDisk(scratch, `before ${run}`)} GB free on ${scratch}`);
	const work = mkdtempSync(join(scratch, "cawp-uninstall-"));
	const out = join(outRoot, run);
	rmSync(out, { recursive: true, force: true });
	mkdirSync(out, { recursive: true });
	const bp = join(work, "blueprint.json");
	writeFileSync(bp, JSON.stringify({ preferredVersions: { php, wp: wpZip }, features: { networking: false }, steps: blueprint(run) }, null, "\t"));
	const cli = [
		join(ROOT, "node_modules/@wp-playground/cli/wp-playground.js"),
		"run-blueprint",
		`--php=${php}`,
		`--wp=${wpZip}`,
		`--blueprint=${bp}`,
		`--mount=${join(ROOT, SLUG)}:/wordpress/wp-content/plugins/${SLUG}`,
		`--mount=${out}:/cawp-out`,
		`--mount=${CACHE_DIR}:/cawp-cache`,
		// Multisite needs a site URL without a port; nothing is served, so a synthetic host is enough.
		...(run === "multisite" ? ["--site-url=http://cawp.example.com"] : []),
	];
	console.log(`${run}: Playground run-blueprint, PHP ${php}, WordPress ${wp}, WooCommerce ${wc}`);
	const started = Date.now();
	const r = spawnSync(process.execPath, cli, { cwd: ROOT, env: { ...process.env, TMPDIR: work }, stdio: "inherit", timeout: 40 * 60_000 });
	rmSync(work, { recursive: true, force: true });
	const file = join(out, `${run}.json`);
	try {
		assert.equal(r.status, 0, `Playground exited with ${r.status ?? r.signal}`);
		assert.ok(existsSync(file), `no result in ${file}`);
		const res = JSON.parse(readFileSync(file, "utf8"));
		const versions = Object.values(res)[0];
		check(run, res);
		console.log(`PASS ${run} (PHP ${versions.php}, WordPress ${versions.wp}; ${Object.keys(res).length} steps; ${Math.round((Date.now() - started) / 1000)} s)`);
	} catch (err) {
		failed++;
		console.error(`FAIL ${run}: ${err.message}\nresult file: ${file}`);
	}
}
console.log(`disk after: ${assertDisk(scratch, "after")} GB free`);
process.exit(failed ? 1 : 0);

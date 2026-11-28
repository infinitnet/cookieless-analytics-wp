#!/usr/bin/env node
// Runs the PHP checks with one PHP binary.
//
// Usage: node scripts/php.mjs <syntax|lint|test> [extra args]
//   syntax  php -l on every tracked PHP file of the plugin
//   lint    PHPCS with phpcs.xml.dist (WordPress Coding Standards, PHPCompatibilityWP)
//   test    PHPUnit unit suite (phpunit.xml.dist)
// Environment:
//   PHP_BIN              PHP binary (default: php on PATH)
//   PHP_LD_LIBRARY_PATH  library path for that binary only, for a self built PHP with its own libraries
//   CAWP_TEST_MYSQL_SOCKET, CAWP_TEST_MYSQL_USER  MariaDB socket and user for the outbox and lock SQL tests (passed
//                        through; without them those tests are skipped)
//   CAWP_TEST_MYSQL_REQUIRED=1  fail instead of skip when no MariaDB connection exists (release checks)
import { execFileSync, spawnSync } from "node:child_process";
import { dirname, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..");
const php = process.env.PHP_BIN || "php";
const env = { ...process.env };
if (process.env.PHP_LD_LIBRARY_PATH) env.LD_LIBRARY_PATH = process.env.PHP_LD_LIBRARY_PATH;

const run = (args) => {
	const r = spawnSync(php, args, { cwd: root, env, stdio: "inherit" });
	if (r.error) throw r.error;
	return r.status ?? 1;
};

const [cmd, ...rest] = process.argv.slice(2);
let status = 0;
if (cmd === "syntax") {
	const files = execFileSync("git", ["ls-files", "-z", "--", "cookieless-analytics-for-woocommerce/*.php", "cookieless-analytics-for-woocommerce/**/*.php"], { cwd: root, encoding: "utf8" })
		.split("\0")
		.filter(Boolean);
	for (const f of files) {
		const r = spawnSync(php, ["-d", "error_reporting=-1", "-l", f], { cwd: root, env, encoding: "utf8" });
		if (r.status !== 0) {
			process.stderr.write(r.stdout + r.stderr);
			status = 1;
		}
	}
	console.log(`php -l: ${files.length} files, ${status ? "errors" : "clean"}`);
} else if (cmd === "lint") {
	status = run(["-d", "error_reporting=-1", "vendor/bin/phpcs", ...rest]);
} else if (cmd === "test") {
	status = run(["vendor/bin/phpunit", ...rest]);
} else {
	console.error("usage: node scripts/php.mjs <syntax|lint|test>");
	status = 2;
}
process.exit(status);

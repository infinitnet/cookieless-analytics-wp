// Runs the PHP assertion suites inside the Playground site (one request each, through the token checked test
// endpoint of the harness) and reports every check as a test of its own: pass, fail, or pending with its reason.
import assert from "node:assert/strict";
import { describe, test } from "node:test";
import { pending, probe, requireRunner, suite } from "../../../tools/lib/site.mjs";
import { TEST_API_KEY, TEST_PROXY_SECRET, TEST_SITE_KEY } from "../../../tools/mock-engine/mock-engine.mjs";

const SUITES = [
	{ name: "core-engine" },
	{ name: "frontend-optout" },
	// The settings are registered on `admin_init`, so this suite runs in the admin context.
	{ name: "admin-settings", admin: true },
];

requireRunner();
test("PHP fixtures use the mock engine's synthetic identities", async () => {
	assert.deepEqual((await probe()).constants, { site_key: TEST_SITE_KEY, proxy_secret: TEST_PROXY_SECRET, api_key: TEST_API_KEY });
});
for (const { name, admin } of SUITES) {
	const result = await suite(name, { admin });
	describe(`php suite ${name} (PHP ${result.versions?.php}, WordPress ${result.versions?.wp})`, () => {
		test("suite produced results", () => assert.ok(Array.isArray(result.results) && result.results.length > 0, JSON.stringify(result).slice(0, 400)));
		for (const r of result.results ?? []) {
			test(r.name, (t) => {
				if (r.status === "pending") return void pending(t, r.detail);
				assert.equal(r.status, "pass", r.detail);
			});
		}
	});
}

#!/usr/bin/env node
// Mutation spot checks of the proxy's unit tests: each entry breaks one guarded line of src/Proxy/ in a scratch copy
// of the repository and runs the proxy unit tests there; the mutation counts as caught only when PHPUnit reports a
// failure or an error. The checkout itself is never edited.
//
// Usage (from the repository root):
//   PHP_BIN=/path/to/php [PHP_LD_LIBRARY_PATH=...] node infinitnet-cookieless-analytics/tests/unit/Proxy/mutate-proxy.mjs [--id a,b]
import { spawnSync } from "node:child_process";
import { cpSync, existsSync, mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "../../../..");
const SLUG = "infinitnet-cookieless-analytics";
const php = process.env.PHP_BIN || "php";
const env = { ...process.env };
if (process.env.PHP_LD_LIBRARY_PATH) env.LD_LIBRARY_PATH = process.env.PHP_LD_LIBRARY_PATH;

const M = (id, guards, file, find, replace) => ({ id, guards, file: `src/Proxy/${file}`, find, replace });
const MUTATIONS = [
	// Address derivation.
	M("ip-trust-any-connection", "the trusted header is read only from a connection in the trusted ranges", "ClientAddress.php", "'' !== $ip_header && array() !== $trusted && self::in_ranges( $remote, $trusted )", "'' !== $ip_header"),
	M("ip-list-from-the-left", "a list header is read from the right, skipping trusted hops", "ClientAddress.php", "for ( $i = count( $hops ) - 1; $i >= 0; $i-- ) {", "for ( $i = 0; $i < count( $hops ); $i++ ) {"),
	M("ip-loopback-forwarded", "loopback addresses are never forwarded", "ClientAddress.php", "return ! self::in_range( $ip, '127.0.0.0/8' );", "return true;"),
	M("ip-mapped-kept-as-ipv6", "an IPv4-mapped address is forwarded as IPv4", "ClientAddress.php", "if ( str_repeat( \"\\0\", 10 ) . \"\\xff\\xff\" === substr( $packed, 0, 12 ) ) {", "if ( false ) {"),
	// The character check in normalize() is a second guard: FILTER_VALIDATE_IP already refuses lists, brackets and
	// zone ids, so removing it is an equivalent mutation and is not listed. A hop's port and brackets are removed:
	M("ip-bracket-port-forwarded", "one plain address only: brackets and port are removed from a hop", "ClientAddress.php", "return str_contains( $m[1], ':' ) ? self::normalize( $m[1] ) : '';", "return $entry;"),
	M("ip-bad-hop-skipped", "an unreadable hop ends the walk without an address", "ClientAddress.php", "return self::result( '', true, self::BAD_HEADER );\n\t\t\t}\n\t\t\t$client = $hop;", "continue;\n\t\t\t}\n\t\t\t$client = $hop;"),
	M("ip-compatible-dotted", "the IPv4-compatible form is forwarded in hex groups, which the engine reads", "ClientAddress.php", "if ( str_repeat( \"\\0\", 12 ) === substr( $packed, 0, 12 ) ) {", "if ( false ) {"),
	// Header allowlist.
	M("allowlist-slashed-values", "headers reach the engine verbatim: WordPress's slashes on $_SERVER are removed", "ProxyRequest.php", "( $slashed ? stripslashes( $value ) : $value )", "$value"),
	M("allowlist-header-forms", "a visitor header of another form than the engine reads is not forwarded", "EventRoute.php", "return isset( $forms[ $name ] ) && 1 === preg_match( $forms[ $name ], $value ) ? $value : '';", "return $value;"),
	M("body-forwarded-raw", "the browser body is rebuilt from checked fields, never forwarded as received", "EventRoute.php", "$body = EventBody::clean( $body, $this->config->site_key );", "$body = $body;"),
	M("body-path-charset", "a path with markup characters is rejected, not forwarded", "EventBody.php", "if ( 1 !== preg_match( '/^[A-Za-z0-9\\-._~!$&()*+,;=:@\\/?%]+$/D', $value ) ) {", "if ( false ) {"),
	M("body-referrer-scheme", "a referrer that is not an http or https URL is rejected", "EventBody.php", "&& 1 === preg_match( '#^https?://#i', $value )", "&& true"),
	M("allowlist-no-visitor-agent", "the visitor's user agent is forwarded (the WordPress one is a bot)", "EventRoute.php", "'user-agent'          => $agent,", ""),
	M("allowlist-country-untrusted", "the country header is read only from a trusted proxy", "EventRoute.php", "if ( $trusted && '' !== $this->config->country_header ) {", "if ( '' !== $this->config->country_header ) {"),
	M("allowlist-header-injection", "a header value with a line break is not forwarded", "EventRoute.php", "1 !== preg_match( '/[\\x00-\\x08\\x0A-\\x1F\\x7F]/', $value )", "true"),
	// No open relay, SSRF and loop guards.
	M("relay-follows-redirects", "the forward never follows a redirect", "EventRoute.php", "'redirection'         => 0,", "'redirection'         => 5,"),
	M("relay-foreign-origin", "a post from another origin is not forwarded", "EventRoute.php", "if ( $request->has( 'origin' ) && $request->header( 'origin' ) !== $this->config->site_origin ) {", "if ( false ) {"),
	M("relay-cross-site", "a cross-site fetch is not forwarded", "EventRoute.php", "if ( $request->has( 'sec-fetch-site' ) && 'same-origin' !== $request->header( 'sec-fetch-site' ) ) {", "if ( false ) {"),
	M("relay-other-site-key", "only the configured site key is forwarded", "EventRoute.php", "return $key === $site_key && Limits::is_site_key( $site_key ) ? (string) $data['t'] : 'wrong_key';", "return (string) $data['t'];"),
	M("relay-loop", "a post that already carries proxy headers is not forwarded", "EventRoute.php", "if ( $request->has( Contract::HEADER_PROXY_KEY ) || $request->has( Contract::HEADER_CLIENT_IP ) ) {", "if ( false ) {"),
	M("relay-self-target", "the engine origin may not be the site itself", "ProxyConfig.php", "} elseif ( self::same_host( $engine, $home['origin'] ) ) {", "} elseif ( false ) {"),
	M("relay-subdirectory", "a subdirectory install never activates the proxy", "ProxyConfig.php", "} elseif ( '/' !== $home['path'] ) {", "} elseif ( false ) {"),
	M("relay-size-off-by-one", "bodies up to exactly 8,192 bytes, nothing larger", "EventRoute.php", "if ( strlen( $body ) > Limits::PROXY_BODY_MAX ) {", "if ( strlen( $body ) > Limits::PROXY_BODY_MAX + 1 ) {"),
	M("relay-inactive-forwards", "nothing is forwarded while the proxy is not in effect", "EventRoute.php", "if ( ! $this->config->active() ) {\n\t\t\treturn $this->drop( self::NOT_ACTIVE );", "if ( false ) {\n\t\t\treturn $this->drop( self::NOT_ACTIVE );"),
	// Rate limits and breaker.
	M("rate-visitor-off", "per visitor token bucket", "EventRoute.php", "if ( ! $this->take_visitor( $address['ip'], $now ) ) {", "if ( false ) {"),
	M("rate-site-off", "per site token bucket", "EventRoute.php", "if ( $wait > 0 ) {", "if ( false ) {"),
	M("rate-bucket-uncapped", "a bucket never holds more than its capacity", "TokenBucket.php", "$tokens  = min( $this->capacity, max( 0.0, (float) $state['t'] ) + $elapsed * $this->rate );", "$tokens  = max( 0.0, (float) $state['t'] ) + $elapsed * $this->rate;"),
	M("rate-visitor-key-is-address", "the visitor address is never stored, only its daily HMAC", "EventRoute.php", "'v_' . substr( hash_hmac( 'sha256', $ip, ( $this->day_key )( (int) floor( $now / 86400 ) ) ), 0, 24 );", "'v_' . $ip;"),
	M("breaker-never-opens", "the breaker opens after THRESHOLD failures", "Breaker.php", "if ( $s['f'] >= self::THRESHOLD ) {", "if ( false ) {"),
	M("breaker-ignored", "an open breaker stops forwarding", "EventRoute.php", "if ( ! $allowed ) {\n\t\t\treturn $this->drop( self::BREAKER_OPEN );", "if ( false ) {\n\t\t\treturn $this->drop( self::BREAKER_OPEN );"),
	M("breaker-no-backoff", "a failed probe opens the circuit for longer", "Breaker.php", "$s['opens'] = min( $s['opens'] + 1, 16 );", "$s['opens'] = 1;"),
];

const wanted = (() => {
	const i = process.argv.indexOf("--id");
	return i > 0 ? process.argv[i + 1].split(",") : [];
})();

const results = [];
for (const m of MUTATIONS.filter((x) => !wanted.length || wanted.includes(x.id))) {
	const source = readFileSync(join(root, SLUG, m.file), "utf8");
	const hits = source.split(m.find).length - 1;
	if (hits !== 1) {
		results.push({ id: m.id, result: `ANCHOR ${hits === 0 ? "MISSING" : `AMBIGUOUS (${hits})`}` });
		continue;
	}
	const scratch = mkdtempSync(join(process.env.TMPDIR || tmpdir(), "cawp-mutate-proxy-"));
	try {
		cpSync(join(root, SLUG), join(scratch, SLUG), { recursive: true, filter: (p) => !p.includes("/node_modules") });
		cpSync(join(root, "phpunit.xml.dist"), join(scratch, "phpunit.xml.dist"));
		symlinkSync(resolve(root, "vendor"), join(scratch, "vendor"));
		writeFileSync(join(scratch, SLUG, m.file), source.replace(m.find, m.replace));
		const r = spawnSync(php, ["vendor/bin/phpunit", "--no-progress", "--filter", "Tests\\\\Unit\\\\Proxy\\\\"], { cwd: scratch, env, encoding: "utf8", timeout: 300_000 });
		const out = `${r.stdout}\n${r.stderr}`;
		const caught = r.status !== 0 && /FAILURES!|ERRORS!/.test(out);
		const failing = (out.match(/^\d+\) (.+)$/gm) ?? []).map((l) => l.replace(/^\d+\) Infinitnet\\CookielessAnalyticsWP\\Tests\\Unit\\Proxy\\/, "")).slice(0, 3);
		results.push({ id: m.id, result: caught ? "caught" : r.status === 0 ? "SURVIVED" : "ERROR (no test result)", by: failing.join("; ") });
	} finally {
		rmSync(scratch, { recursive: true, force: true });
	}
}
for (const r of results) console.log(`${r.id.padEnd(30)} ${r.result}${r.by ? `  <- ${r.by}` : ""}`);
const bad = results.filter((r) => r.result !== "caught");
console.log(`${results.length - bad.length}/${results.length} caught`);
process.exit(bad.length ? 1 : 0);

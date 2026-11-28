# Mock engine

A local stand-in for a Cookieless Analytics install, for the Playground and browser suites. It serves the real page script and follows the engine's rules for every route the plugin calls. No live engine install is used in tests.

## Engine source

The mock reads the engine's own artifacts; nothing is copied into this repository and no engine path is written in a committed file.

| Variable | Meaning |
|---|---|
| `CAWP_ENGINE_DIR` | A checkout of the engine repository, read only. Page script from `src/client/generated.ts`, OpenAPI document from `docs/openapi.json`, user agent list and currency list from `src/data/`. |
| `CAWP_ENGINE_PKG` | An installed engine package directory. Page script from the bundle in `dist/`. |

Without either, the npm package `@infinitnet/cookieless-analytics` is looked up in `node_modules`. Without a page script the mock refuses to start: a suite must never pass on a fake script.

## Routes

| Route | Rules |
|---|---|
| `GET .../contract` | `v`, `pluginId`, `collectPath`, `scriptPath`, `namespace`; `proxy: true` unless the config sets `proxy: false` (then the field is missing, as on engine 1.3.2). `Cache-Control: public, max-age=60`. |
| `GET/HEAD <scriptPath>` | The page script with its configuration (namespace, attribute prefix, flags). `ETag`, 304 on a match, `Cache-Control: public, max-age=3600`. |
| `POST <collectPath>` | Bot check (engine user agent list), body validation, body limit 8,192 bytes (413), key and origin rule, paused site. Proxy mode: `X-EC-Proxy-Key` must be the site's secret (else 204, drop `proxy_auth`), `X-EC-Client-IP` required and not loopback or unspecified (else 204, drop `invalid`), `X-EC-Country` two letters other than `XX`, per site ceiling answered 503 with `Retry-After`. A page view opens a session the keyed endpoint can attach to. |
| `GET .../proxy/check?k=` | 200 `{"v":1,"ok":true}` for the site's secret, one 403 `{"v":1,"ok":false}` for everything else. `Cache-Control: private, no-store`. Writes nothing. |
| `POST .../agent/v1/events` | `X-Api-Key` (`<8>.<43>`), 404 `{}` for a missing, unknown or revoked key; per key sliding window, 429 with `Retry-After`; scope `write:events` (404); key site restriction (404); `site_not_allowed` and `unknown_site` (400); body of 1 to 20 events (400 `invalid_body`); every per item reason of `src/core/agent-events.ts`; orders idempotent by `site|name|oid` (a repeat replaces amount and currency), refunds by `rid`, partial refunds add up, voids need a stored order, a refund or void never sees an order stored in the same call; session attach by `sid`. |
| `GET .../agent/v1/openapi.json` | Any valid key; the engine's own document. |

## Control API (tests only)

| Route | Use |
|---|---|
| `GET /__mock/log?since=<seq>&path=<path>` | Recorded requests with headers, body, status and drop reason. |
| `GET /__mock/state` | Config, stored page hits, keyed events, orders with refunds, sessions, and the engine's currency codes (`engine.currencyCodes`). |
| `POST /__mock/reset` | Clears everything; `{"keepConfig":true}` keeps the config. |
| `POST /__mock/config` | Merges config: `proxy`, `namespace`, `collectPath`, `scriptPath`, `agentRateLimitPerMinute`, `proxyRateLimitPerMinute`, `allowHttpOrigins`, `sessionTtlSeconds`, `clockOffset`, `sites`, `keys`, `siteId`, `remoteSites`, `defaultCurrency`. |
| `POST /__mock/faults` | `{"route":"events","responses":[{"status":503},{"status":429,"headers":{"retry-after":"7"}},{"hangup":true},{"delayMs":20000,"status":200}]}`; answered in order before the normal handling. Routes: `contract`, `script`, `in`, `proxy-check`, `events`, `openapi`. With `"after":true` the request is handled and stored first and only the answer is replaced (a lost answer: the engine kept the order, the caller sees 503 or a hang up), so a retry has to be idempotent. |
| `POST /__mock/sessions` | `{"sid":"<20>","site":"shop","ageSeconds":90000}` seeds a session for attach tests. |

## Known simplifications

- Origins: Playground serves plain `http`, so the mock accepts `http` origins of listed hosts unless `allowHttpOrigins` is false. The real engine accepts only `https` origins on keyed browser posts.
- Sessions: every page view's session id can be attached for `sessionTtlSeconds` (one day, the alias lifetime). The engine keeps a visit's first document for 7 days; the plugin never relies on that.
- Rate limits are per mock process, like the engine's per isolate counters.
- No privacy signal, opt-out or reload handling on the server side: the page script does that itself.

## Synthetic test identities

Exported from `mock-engine.mjs`: site key `abcdefghij0123456789`, site id `shop`, hosts `shop.example.com`, `127.0.0.1`, `localhost`, a proxy secret, a `write:events` key limited to `shop` and a `read:analytics` key. None of them is a real credential.

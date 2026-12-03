# Where the page script loads from

The Infinitnet Cookieless Analytics plugin prints one script tag. The **Tag source** setting (Settings, Cookieless Analytics, Script tab) decides where the visitor's browser loads that script from and where it posts its page views to. There are three choices. This guide explains each one, what you have to set up, and how to check that it works.

The plugin connects WordPress to a [Cookieless Analytics](https://infinitnet.io/cookieless-analytics/) install that you run (the engine). The reference for every setting is [setup.md](setup.md).

## Which one should I choose?

| | Setup | Browser talks to | Needs |
|---|---|---|---|
| **The engine (default)** | None | The engine's host | Nothing |
| **This site, through my edge rule** | A small server rule on your domain | Your own domain | Engine 1.4.0 or newer, the site's proxy secret, a Cloudflare Worker or another server in front of your site |
| **This site, through WordPress** | Three fields in the plugin | Your own domain | Engine 1.4.0 or newer, the site's proxy secret, a site at the root of its domain |

Start with the engine. Choose one of the other two only if you want the script and the events to come from your own domain. Content blockers block a script and an endpoint on a third-party host more easily than ones on your own host. The price is extra setup, and with the WordPress proxy an extra PHP request for every page view.

All three count the same way and store the same data in the same engine. Page caches do not affect counting in any of them.

## The engine (default)

The browser loads the script from the engine and posts its events there. No WordPress request is involved.

Nothing to set up. If your site sends a content security policy, allow the engine's host in `script-src` and `connect-src`, and `connect-src 'self'` for the store code's call back to WordPress.

## This site, through my edge rule

### How the edge rule works

With this choice the tag points at your own domain:

```html
<script defer src="https://example.com/_/e.js?k=abcdefghij0123456789" ...></script>
```

The script then posts its page views to `https://example.com/_/e`. Both addresses are on your domain, but nothing on your WordPress site answers them. A rule in front of your site (the "edge rule") does: it passes the script request and the event post on to the engine.

The plugin only changes where the tag points. The rule is yours to build, and it has one job beyond passing requests on: it must tell the engine the visitor's real address. A request that arrives through your edge carries your edge's address, not the visitor's. Without the visitor's address the engine cannot tell visitors apart, and everyone with the same browser, system and device class merges into one visitor. The engine solves this with a **proxy secret**: your rule sends the secret and the visitor's address in two headers, and the engine trusts the address only from a caller that holds the secret. The engine side is described in its [client sites guide](https://github.com/infinitnet/cookieless-analytics/blob/main/docs/client-sites.md), section "A server proxy on the site's own host".

The two paths are shown on the Script tab. The defaults are `/_/e.js` for the script and `/_/e` for the events. Use the paths the tab shows.

### Set up the edge rule

You need engine 1.4.0 or newer and a site that is registered in the engine with every host name it answers on.

1. **Create the proxy secret.** In the engine admin, open Definitions, Sites, select Proxy secret for the site and create one. The engine shows it once. Keep it on the server, never in a page.
2. **Build the rule.** The example below is a Cloudflare Worker. Any server can do the same: the rule must follow the list of headers under "What the rule must send".
3. **Point your domain's two paths at the rule.** For the Worker below: in Cloudflare, add a Worker route `example.com/_/*` for your zone, with the Worker attached.
4. **Choose the tag source.** In WordPress, open Settings, Cookieless Analytics, Script tab, choose **This site, through my edge rule** and save.

A Cloudflare Worker for a site on a Cloudflare zone (replace `ENGINE_ORIGIN` and set the secret with `wrangler secret put EC_PROXY_KEY`):

```js
// Answers /_/e.js and /_/e on your own domain and passes them on to the engine.
const SCRIPT_PATH = "/_/e.js";
const EVENT_PATH = "/_/e";

const pick = (from, names) => {
  const out = new Headers();
  for (const name of names) {
    const value = from.get(name);
    if (value !== null) out.set(name, value);
  }
  return out;
};

export default {
  async fetch(request, env) {
    const url = new URL(request.url);

    // The script: pass the conditional request on and return the answer's status and caching headers.
    if (url.pathname === SCRIPT_PATH && (request.method === "GET" || request.method === "HEAD")) {
      const upstream = await fetch(env.ENGINE_ORIGIN + SCRIPT_PATH + url.search, {
        method: request.method,
        headers: pick(request.headers, ["if-none-match"]),
      });
      return new Response(upstream.body, {
        status: upstream.status,
        headers: pick(upstream.headers, ["content-type", "cache-control", "etag"]),
      });
    }

    // The events: add the secret and the visitor's address, never copy an X-EC-* header from the browser.
    if (url.pathname === EVENT_PATH && request.method === "POST") {
      const headers = pick(request.headers, [
        "content-type", "origin", "user-agent", "accept-language", "sec-gpc", "dnt",
        "sec-ch-ua-mobile", "sec-ch-ua-platform",
      ]);
      headers.set("x-ec-proxy-key", env.EC_PROXY_KEY);
      headers.set("x-ec-client-ip", request.headers.get("cf-connecting-ip") ?? "");
      const country = request.headers.get("cf-ipcountry") ?? "";
      if (/^[A-Z]{2}$/.test(country) && country !== "XX" && country !== "T1") headers.set("x-ec-country", country);

      const upstream = await fetch(env.ENGINE_ORIGIN + EVENT_PATH, { method: "POST", headers, body: request.body });
      return new Response(null, { status: upstream.status, headers: pick(upstream.headers, ["retry-after"]) });
    }

    // Any other path under the route goes to your site as usual.
    return fetch(request);
  },
};
```

#### What the rule must send

For every event post (these are the engine's rules, taken from its client sites guide):

| Header | Value |
|---|---|
| `X-EC-Proxy-Key` | The site's proxy secret. |
| `X-EC-Client-IP` | The visitor's address as your own connection saw it: one IPv4 or IPv6 address, never taken from a header the visitor can set. |
| `X-EC-Country` | Optional: the visitor's country as two letters. |
| `Origin` | The `Origin` the browser sent, unchanged. It must name a host registered for the site. |
| `User-Agent` | The visitor's. A rule that sends its own is answered as a robot. |
| `Accept-Language`, `Sec-GPC`, `DNT`, `Sec-CH-UA-Mobile`, `Sec-CH-UA-Platform` | The visitor's, when present. |

The post goes to the engine's event path with the browser's body unchanged. The rule returns the engine's status (204 or 503) and its `Retry-After` header to the browser unchanged, so the script's retries work. For the script request, pass `If-None-Match` on and return the status, `content-type`, `cache-control` and `etag` unchanged.

### Check the edge rule

1. Open your site and look at the requests in the browser's network tab. `/_/e.js` should answer 200 from your own domain, and the post to `/_/e` should answer 204.
2. In the engine admin, open the Data page. The visit should appear, and "Not recorded" should show no `proxy_auth` or `invalid` entries.
3. Open the site on two devices on different networks, for example a phone on mobile data and a computer on another connection. The reports should show two visitors. One visitor means the address does not reach the engine: check the `X-EC-Client-IP` header. Switch the tag source back to the engine while you fix it.

## This site, through WordPress

### How the WordPress proxy works

WordPress itself plays the edge rule. It serves the engine's script from your own domain and forwards each page view to the engine with the proxy secret and the visitor's address. The browser never contacts the engine.

Every page view then costs your site at least two PHP requests that no page cache can serve, and one outbound call per event post. It works only for a site at the root of its domain, whose web server passes unknown paths to WordPress (pretty permalinks on Apache, `try_files $uri $uri/ /index.php?$args` on nginx). The reference with every limit is [setup.md, section 5.3](setup.md#53-this-site-through-wordpress-engine-140).

### Set up the WordPress proxy

1. In the engine admin, open Definitions, Sites, select Proxy secret for the site and create one. The engine shows it once.
2. In WordPress, open Settings, Cookieless Analytics, Connection tab, and run **Test connection**. The choice **This site, through WordPress** appears on the Script tab only after the engine answered that it has proxy mode (engine 1.4.0 or newer).
3. On the Script tab, paste the secret into **Proxy secret**, choose **This site, through WordPress**, and save.
4. Run **Test connection** again. The proxy check can answer 403 for up to a minute after the secret was created. The plugin repeats the check for you and shows the progress.
5. The Status tab shows where the tag loads from now. If it still says the engine, it also says why.

The plugin repeats the engine checks once a day. A refused secret or a lost proxy capability switches the tag back to the engine.

### The visitor's address behind a CDN

By default the plugin takes the visitor's address from the connection. Behind a CDN or a reverse proxy that address is the CDN's, so set these on the Script tab:

- **Trusted address header:** the header your CDN sets with the visitor's address, for example `cf-connecting-ip` on Cloudflare, or `x-forwarded-for` for a local reverse proxy.
- **Trusted proxy ranges:** the address ranges of that CDN or proxy. The header is read only when the connection comes from one of them. For a local reverse proxy use `127.0.0.1/32`.
- **Trusted country header (optional):** the header with the visitor's country as two letters, for example `cf-ipcountry`.

Without a visitor address the plugin drops the post with a 204 and shows a notice in the admin. It never stores the address.

## When something does not work

| What you see | Likely cause |
|---|---|
| The tag source still says the engine on the Status tab | The proxy choice needs engine 1.4.0 or newer, a proxy secret, a site at the root of its domain, and a passing Test connection. The Status tab names the reason. |
| `/_/e` answers 204 but nothing is counted | The `Origin` host is not registered for the site in the engine (Definitions, Sites), or the proxy secret is wrong. The engine drops these posts with the same 204. Its Data page lists them under "Not recorded". |
| Visitors merge | The visitor's address does not reach the engine: check `X-EC-Client-IP` in your rule, or the trusted address header and proxy ranges in the plugin. |
| Test connection says 403 right after creating the secret | Normal for up to a minute. Run it again. |
| The script or the events are blocked | A security plugin or firewall rule blocks the REST route `/wp-json/cawp/v1/s` or the event path. Allow both. |
| Page views are not counted behind a CDN | The CDN caches or blocks the event post. Let `POST /_/e` pass uncached. |

More: [setup.md](setup.md) for every setting, the engine's [client sites guide](https://github.com/infinitnet/cookieless-analytics/blob/main/docs/client-sites.md) for its side of a proxy.

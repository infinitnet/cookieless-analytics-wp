// A shopper over plain HTTP: a cookie jar and the WooCommerce requests a browser makes (classic AJAX, form posts,
// Store API, classic and block checkout, the plugin's sync call). The store suites use it where a real browser adds
// nothing but time; the browser suites in tests-e2e/ cover the same flows with Chrome.
import { TOKEN, WP } from "./site.mjs";

export const DESKTOP_UA = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/146.0.0.0 Safari/537.36";
export const STORE_API = "/wp-json/wc/store/v1";

export const BILLING = {
	first_name: "Test",
	last_name: "Buyer",
	address_1: "1 Example Street",
	city: "Example City",
	state: "CA",
	postcode: "90001",
	country: "US",
	email: "buyer@example.com",
	phone: "",
};

const decode = (s) => s.replace(/&amp;/g, "&").replace(/&#038;/g, "&").replace(/&quot;/g, '"');

export class Shopper {
	/**
	 * @param {object} [o]
	 * @param {string} [o.ua]      user agent (default: a desktop Chrome)
	 * @param {object} [o.headers] headers sent with every request (for example `sec-gpc: 1`)
	 * @param {string} [o.theme]   theme slug for the harness theme switch
	 * @param {boolean} [o.headless] send the Store API `Cart-Token` like a headless client. The Cart and Checkout
	 *   blocks in a browser send only the nonce and the session cookie, so the default is false.
	 */
	constructor({ ua = DESKTOP_UA, headers = {}, theme = "", headless = false } = {}) {
		this.ua = ua;
		this.headless = headless;
		this.headers = headers;
		this.jar = new Map();
		this.storeNonce = "";
		this.cartToken = "";
		this.last = null;
		if (theme) this.jar.set("cawp_test_theme", theme);
	}

	cookie() {
		return [...this.jar].map(([k, v]) => `${k}=${v}`).join("; ");
	}

	/** Whether a WooCommerce session cookie exists. */
	hasSession() {
		return [...this.jar.keys()].some((k) => k.startsWith("wp_woocommerce_session_"));
	}

	keep(res) {
		for (const c of res.headers.getSetCookie?.() ?? []) {
			const [pair, ...attrs] = c.split(";");
			const i = pair.indexOf("=");
			const name = pair.slice(0, i).trim();
			const value = pair.slice(i + 1).trim();
			const expired = attrs.some((a) => /^\s*expires=/i.test(a) && Date.parse(a.split("=")[1]) < Date.now()) || attrs.some((a) => /^\s*max-age=0/i.test(a));
			if (expired || value === "" || value === "deleted") this.jar.delete(name);
			else this.jar.set(name, value);
		}
		const nonce = res.headers.get("nonce");
		if (nonce) this.storeNonce = nonce;
		const token = res.headers.get("cart-token");
		if (token) this.cartToken = token;
	}

	/**
	 * One request. Follows redirects by hand so cookies set on the way are kept.
	 *
	 * @returns {Promise<{status: number, headers: Headers, text: string, url: string, json: () => any, setCookies: string[], redirects: string[]}>}
	 */
	async req(path, { method = "GET", body, headers = {}, form, json, follow = true, timeout = 300_000 } = {}) {
		let url = path.startsWith("http") ? path : WP + path;
		const redirects = [];
		const setCookies = [];
		let init = { method, headers: { "user-agent": this.ua, ...this.headers, ...headers } };
		if (form) {
			init.body = new URLSearchParams(form).toString();
			init.headers["content-type"] = "application/x-www-form-urlencoded";
		} else if (json !== undefined) {
			init.body = JSON.stringify(json);
			init.headers["content-type"] = "application/json";
		} else if (body !== undefined) init.body = body;
		for (let hop = 0; hop < 10; hop++) {
			const c = this.cookie();
			if (c) init.headers.cookie = c;
			const res = await fetch(url, { ...init, redirect: "manual", signal: AbortSignal.timeout(timeout) });
			setCookies.push(...(res.headers.getSetCookie?.() ?? []));
			this.keep(res);
			const loc = res.headers.get("location");
			if (follow && loc && res.status >= 300 && res.status < 400) {
				await res.arrayBuffer();
				redirects.push(loc);
				url = new URL(loc, url).href;
				init = { method: "GET", headers: { "user-agent": this.ua, ...this.headers } };
				continue;
			}
			const text = await res.text();
			const out = {
				status: res.status,
				headers: res.headers,
				text,
				url,
				setCookies,
				redirects,
				json: () => JSON.parse(text),
			};
			this.last = out;
			return out;
		}
		throw new Error(`too many redirects from ${path}`);
	}

	/** Classic AJAX add to cart (the loop button): `?wc-ajax=add_to_cart`. */
	async ajaxAdd(productId, quantity = 1, extra = {}) {
		const r = await this.req("/?wc-ajax=add_to_cart", { method: "POST", form: { product_id: String(productId), quantity: String(quantity), ...extra } });
		if (r.status !== 200) throw new Error(`add_to_cart answered ${r.status}: ${r.text.slice(0, 300)}`);
		const data = r.json();
		if (data?.error) throw new Error(`add_to_cart refused: ${r.text.slice(0, 300)}`);
		return data;
	}

	/** Classic form post on a product page (`add-to-cart=<id>`), which reloads the page. */
	async formAdd(productUrl, productId, quantity = 1, extra = {}) {
		return this.req(productUrl, { method: "POST", form: { "add-to-cart": String(productId), quantity: String(quantity), ...extra } });
	}

	/** Classic AJAX removal (`?wc-ajax=remove_from_cart`), as the classic mini cart widget does. */
	async ajaxRemove(cartItemKey) {
		return this.req("/?wc-ajax=remove_from_cart", { method: "POST", form: { cart_item_key: cartItemKey } });
	}

	/** Nonces the classic cart and checkout scripts read from the page. */
	static pageNonces(html) {
		const pick = (re) => (re.exec(html) ?? [])[1] ?? "";
		return {
			applyCoupon: pick(/"apply_coupon_nonce":"([a-f0-9]+)"/),
			removeCoupon: pick(/"remove_coupon_nonce":"([a-f0-9]+)"/),
			checkout: pick(/name="woocommerce-process-checkout-nonce"\s+value="([a-f0-9]+)"/) || pick(/id="woocommerce-process-checkout-nonce"[^>]*value="([a-f0-9]+)"/),
			updateOrderReview: pick(/"update_order_review_nonce":"([a-f0-9]+)"/),
			cart: pick(/name="woocommerce-cart-nonce"\s+value="([a-f0-9]+)"/),
		};
	}

	/** Cart item links of a classic cart page: remove links with their key and nonce. */
	static removeLinks(html) {
		const out = [];
		const re = /href="([^"]*[?&](?:amp;|#038;)?remove_item=([a-f0-9]+)[^"]*)"/g;
		for (let m = re.exec(html); m; m = re.exec(html)) out.push({ href: decode(m[1]), key: m[2] });
		return out;
	}

	/** The undo link printed after a removal on the classic cart page. */
	static undoLink(html) {
		const m = /href="([^"]*[?&](?:amp;|#038;)?undo_item=[a-f0-9]+[^"]*)"/.exec(html);
		return m ? decode(m[1]) : "";
	}

	async applyCouponAjax(code, nonce) {
		return this.req("/?wc-ajax=apply_coupon", { method: "POST", form: { coupon_code: code, security: nonce } });
	}

	async removeCouponAjax(code, nonce) {
		return this.req("/?wc-ajax=remove_coupon", { method: "POST", form: { coupon: code, security: nonce } });
	}

	/** Store API request with the nonce and the session cookie the blocks send (plus the cart token when headless). */
	async store(path, { method = "GET", json, headers = {} } = {}) {
		if (!this.storeNonce && !(method === "GET" && path === "/cart")) await this.store("/cart");
		const h = { ...headers };
		if (this.storeNonce) h.nonce = this.storeNonce;
		if (this.headless && this.cartToken) h["cart-token"] = this.cartToken;
		const r = await this.req(`${STORE_API}${path}`, { method, json, headers: h });
		return r;
	}

	async storeAdd(id, quantity = 1, variation = []) {
		const r = await this.store("/cart/add-item", { method: "POST", json: { id, quantity, ...(variation.length ? { variation } : {}) } });
		if (r.status >= 300) throw new Error(`Store API add-item answered ${r.status}: ${r.text.slice(0, 300)}`);
		return r.json();
	}

	async storeCart() {
		const r = await this.store("/cart");
		return r.json();
	}

	async storeUpdate(key, quantity) {
		return this.store("/cart/update-item", { method: "POST", json: { key, quantity } });
	}

	async storeRemove(key) {
		return this.store("/cart/remove-item", { method: "POST", json: { key } });
	}

	async storeCoupon(code, remove = false) {
		return this.store(remove ? "/cart/remove-coupon" : "/cart/apply-coupon", { method: "POST", json: { code } });
	}

	/**
	 * Classic checkout through `?wc-ajax=checkout`, with the nonce from the checkout page.
	 *
	 * @returns {Promise<{orderId: number, redirect: string, result: object, headers: object}>}
	 */
	async checkoutClassic({ checkoutUrl, payment = "cod", shippingMethod = "", billing = {}, headers = {} } = {}) {
		const page = await this.req(checkoutUrl);
		const { checkout } = Shopper.pageNonces(page.text);
		if (!checkout) throw new Error(`no checkout nonce on ${checkoutUrl} (status ${page.status}): ${page.text.slice(0, 300)}`);
		const b = { ...BILLING, ...billing };
		const form = {
			...Object.fromEntries(Object.entries(b).map(([k, v]) => [`billing_${k}`, v])),
			ship_to_different_address: "0",
			order_comments: "",
			payment_method: payment,
			"woocommerce-process-checkout-nonce": checkout,
			_wp_http_referer: "/?wc-ajax=update_order_review",
		};
		if (shippingMethod) form["shipping_method[0]"] = shippingMethod;
		const r = await this.req("/?wc-ajax=checkout", { method: "POST", form, headers });
		let result;
		try {
			result = r.json();
		} catch {
			throw new Error(`checkout answered ${r.status} without JSON: ${r.text.slice(0, 400)}`);
		}
		if (result.result !== "success") throw new Error(`checkout failed: ${JSON.stringify(result).slice(0, 600)}`);
		const id = Number((/order-received\/(\d+)/.exec(result.redirect) ?? /[?&]order-received=(\d+)/.exec(result.redirect) ?? [])[1] ?? result.order_id ?? 0);
		return { orderId: id, redirect: result.redirect, result };
	}

	/** Checkout block path: `POST /wc/store/v1/checkout`. */
	async checkoutStoreApi({ payment = "cod", billing = {}, headers = {} } = {}) {
		const b = { ...BILLING, ...billing };
		const address = { first_name: b.first_name, last_name: b.last_name, address_1: b.address_1, address_2: "", city: b.city, state: b.state, postcode: b.postcode, country: b.country, phone: b.phone, company: "" };
		const r = await this.store("/checkout", { method: "POST", json: { billing_address: { ...address, email: b.email }, shipping_address: address, payment_method: payment, payment_data: [] }, headers });
		let result;
		try {
			result = r.json();
		} catch {
			throw new Error(`Store API checkout answered ${r.status} without JSON: ${r.text.slice(0, 400)}`);
		}
		if (r.status !== 200 || !result.order_id) throw new Error(`Store API checkout failed (${r.status}): ${JSON.stringify(result).slice(0, 600)}`);
		return { orderId: Number(result.order_id), redirect: result.payment_result?.redirect_url ?? "", result };
	}

	/**
	 * What the page script does: a sync call with the session id, then an acknowledgement of every event it got
	 * (`{"a":[ids]}`), so the next call starts empty. Returns the events.
	 */
	async drain(body = { s: "abcdefghij0123456789" }, opts = {}) {
		const r = await this.sync(body, opts);
		const events = syncEvents(r.data);
		const ids = events.map((e) => e.id).filter(Boolean);
		if (ids.length) await this.sync({ a: ids });
		return events;
	}

	/**
	 * A nonce of an action for this shopper (the logged in user, or the visitor), from the test endpoint. The page
	 * prints the sync nonce in the endpoint URL; asking the endpoint avoids a page load, which would hand out the
	 * waiting cart events.
	 *
	 * @param {string} action
	 */
	async nonce(action) {
		// A nonce lives for hours and depends on the logged in user only; one request per user and action is enough,
		// so a loop of calls is not slowed down by it.
		const who = (this.cookie().match(/wordpress_logged_in[^=]*=[^;]*/) ?? [""])[0];
		this.nonces ??= new Map();
		const key = `${action}|${who}`;
		if (!this.nonces.has(key)) {
			const r = await this.req("/?cawp_test=fixture&name=nonce", { method: "POST", body: JSON.stringify({ action }), headers: { "x-cawp-test": TOKEN } });
			this.nonces.set(key, JSON.parse(r.text).nonce);
		}
		return this.nonces.get(key);
	}

	/**
	 * The plugin's sync call: `POST /?wc-ajax=cawp_sync&_wpnonce=...`, `text/plain`, same origin by default.
	 *
	 * @param {object|string} body `{s: sid}` or `{o: 1}`, or a raw string
	 * @param {object} [o]
	 * @param {object} [o.headers] extra or replacing headers (`origin`, `sec-fetch-site`, `user-agent`, `sec-gpc`)
	 * @param {string|null} [o.nonce] replaces the nonce; `null` sends none
	 */
	async sync(body, { headers = {}, nonce } = {}) {
		const n = nonce === undefined ? await this.nonce("cawp_sync") : nonce;
		const r = await this.req(`/?wc-ajax=cawp_sync${n === null ? "" : `&_wpnonce=${encodeURIComponent(n)}`}`, {
			method: "POST",
			body: typeof body === "string" ? body : JSON.stringify(body),
			headers: { "content-type": "text/plain;charset=UTF-8", origin: new URL(WP).origin, "sec-fetch-site": "same-origin", ...headers },
		});
		let data = null;
		try {
			data = JSON.parse(r.text);
		} catch {
			data = null;
		}
		return { ...r, data };
	}
}

/**
 * The events a page pushes to the engine queue in its footer block: `[name, props, firstNavigation]` items of
 * every `(function(w,q,e){...})(window,"<queue>",[...])` block, in page order.
 */
export function footerEvents(html, queue = "__ecq") {
	const out = [];
	const re = /\}\)\(window,("[^"]*"),(\[[\s\S]*?\])\);/g;
	for (let m = re.exec(html); m; m = re.exec(html)) {
		let q;
		let list;
		try {
			q = JSON.parse(m[1]);
			list = JSON.parse(m[2]);
		} catch {
			continue;
		}
		if (q !== queue || !Array.isArray(list)) continue;
		for (const e of list) if (Array.isArray(e)) out.push({ name: e[0], props: e[1] ?? {}, first: e[2] === 1 });
	}
	return out;
}

/**
 * Events in a sync answer: `{"e":[[id, name, props], ...]}` (lane A's endpoint); `[name, props]` pairs and
 * `{name, props}` objects are read too, so a format change shows up as a failed assertion, not as a crash.
 *
 * @returns {Array<{id: string|null, name: string, props: object}>}
 */
export function syncEvents(data) {
	const out = [];
	const isProps = (v) => v === undefined || v === null || (typeof v === "object" && !Array.isArray(v));
	const walk = (v) => {
		if (Array.isArray(v)) {
			if (v.length === 3 && typeof v[0] === "string" && typeof v[1] === "string" && isProps(v[2])) return void out.push({ id: v[0], name: v[1], props: v[2] ?? {} });
			if (v.length >= 1 && v.length <= 2 && typeof v[0] === "string" && isProps(v[1])) return void out.push({ id: null, name: v[0], props: v[1] ?? {} });
			for (const x of v) walk(x);
		} else if (v && typeof v === "object") {
			if (typeof v.name === "string" && (v.props || v.p)) out.push({ id: v.id ?? null, name: v.name, props: v.props ?? v.p });
			else for (const x of Object.values(v)) walk(x);
		}
	};
	walk(data);
	return out;
}

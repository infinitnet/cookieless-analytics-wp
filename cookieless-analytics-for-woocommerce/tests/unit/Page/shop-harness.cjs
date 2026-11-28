// Runs the inline store code (assets/front/shop.js, as FrontCode prints it) against a stub window and reports
// what it sent. Input on stdin: {"code": "...", "scenario": "..."}. Output: JSON. Used by FrontCodeTest.
"use strict";

const SID = "abcdefghij0123456789";

function env(opts) {
	const timers = [];
	const posts = [];
	const events = [];
	const listeners = {};
	const docListeners = {};
	const responses = (opts.responses || []).slice();
	const state = { cart: opts.cart || { items: [], coupons: [] }, observer: null, subscribe: null, observed: null };
	const w = {
		location: { href: "https://shop.example.com/cart/", origin: "https://shop.example.com" },
		setTimeout(fn) {
			timers.push(fn);
			return timers.length;
		},
		clearTimeout(id) {
			if (id) timers[id - 1] = null;
		},
		fetch(url, init) {
			posts.push({ url, body: init.body, via: "fetch", method: init.method, type: init.headers["Content-Type"], keepalive: init.keepalive === true });
			if (opts.hold) {
				return new Promise((resolve) => {
					state.release = () => resolve({ ok: true, json: () => Promise.resolve(responses.shift() || {}) });
				});
			}
			// The server answers an acknowledgment with an empty object.
			const r = init.body.indexOf('{"a":') === 0 ? {} : responses.shift() || {};
			return Promise.resolve({ ok: true, json: () => Promise.resolve(r) });
		},
		navigator: {},
		localStorage: {
			getItem(k) {
				return Object.prototype.hasOwnProperty.call(opts.storage || {}, k) ? opts.storage[k] : null;
			},
		},
		PerformanceObserver: class {
			constructor(cb) {
				state.observer = cb;
			}
			observe(o) {
				state.observed = o;
			}
		},
	};
	if (opts.jquery) {
		w.jQuery = () => ({
			on(names, fn) {
				for (const n of names.split(" ")) listeners["jq:" + n] = fn;
			},
		});
	}
	if (opts.store) {
		w.wp = {
			data: {
				select: (key) => (key === "wc/store/cart" ? { getCartData: () => state.cart } : undefined),
				subscribe(fn, key) {
					state.subscribe = fn;
					state.subscribeKey = key;
				},
			},
		};
		// WooCommerce warns when inline code reads this global without declaring the data store dependency.
		w.wc = {
			get wcBlocksData() {
				state.blocksGlobalRead = true;
				return { CART_STORE_KEY: "wc/store/cart" };
			},
		};
	}
	const d = {
		readyState: opts.loading ? "loading" : "complete",
		body: {
			addEventListener(n, fn) {
				listeners[n] = fn;
			},
		},
		addEventListener(n, fn) {
			docListeners[n] = fn;
		},
	};
	const api = { v: 1, sid: opts.sid === undefined ? SID : opts.sid, event: (n, p) => events.push([n, p]) };
	if (opts.off !== undefined) api.off = opts.off;
	const engine = () => {
		const q = w.__ecq;
		const run = (x) => {
			if (typeof x === "function") x(api);
		};
		w.__ecq = { push: run };
		if (q && q.forEach) q.forEach(run);
	};
	const flush = async () => {
		for (let round = 0; round < 20; round++) {
			for (let i = 0; i < 5; i++) await new Promise((r) => setImmediate(r));
			const next = timers.map((t, i) => [t, i]).filter(([t]) => t);
			if (!next.length) continue;
			for (const [t, i] of next) {
				timers[i] = null;
				t();
			}
		}
	};
	return { w, d, api, posts, events, listeners, docListeners, state, engine, flush };
}

function load(e, code) {
	new Function("window", "document", code)(e.w, e.d);
}

const bodies = (e) => e.posts.map((p) => p.via + ":" + p.body);

const scenarios = {
	async load_sync(code) {
		const e = env({});
		e.engine();
		load(e, code);
		await e.flush();
		return { posts: bodies(e), first: e.posts[0] || null };
	},
	async off_flag(code) {
		const e = env({ off: true });
		e.engine();
		load(e, code);
		await e.flush();
		return bodies(e);
	},
	async counted_flag_wins_over_storage(code) {
		const e = env({ off: false, storage: { "data-ec-optout": "1" } });
		e.engine();
		load(e, code);
		await e.flush();
		return bodies(e);
	},
	async old_engine_storage(code) {
		const set = env({ storage: { "data-ec-optout": "1" } });
		set.engine();
		load(set, code);
		await set.flush();
		const unset = env({});
		unset.engine();
		load(unset, code);
		await unset.flush();
		return { set: bodies(set), unset: bodies(unset) };
	},
	async storage_throws(code) {
		const e = env({});
		e.w.localStorage = {
			getItem() {
				throw new Error("denied");
			},
		};
		e.engine();
		load(e, code);
		await e.flush();
		return bodies(e);
	},
	async no_sid_yet(code) {
		const e = env({ sid: "" });
		e.engine();
		load(e, code);
		await e.flush();
		return bodies(e);
	},
	async events_and_ack(code) {
		const entry = ["00000001", "add_to_cart", { id: 12, qty: 1 }];
		const e = env({ jquery: true, responses: [{ e: [entry] }, { e: [entry, ["00000002", "apply_coupon", { type: "percent" }]] }] });
		e.engine();
		load(e, code);
		await e.flush();
		e.listeners["jq:added_to_cart"]();
		await e.flush();
		return { posts: bodies(e), events: e.events };
	},
	async engine_later(code) {
		const e = env({ jquery: true });
		load(e, code);
		e.listeners["jq:added_to_cart"]();
		await e.flush();
		const before = bodies(e);
		e.engine();
		await e.flush();
		return { before, after: bodies(e) };
	},
	async debounce(code) {
		const e = env({ jquery: true });
		e.engine();
		load(e, code);
		e.listeners["jq:added_to_cart"]();
		e.listeners["jq:updated_cart_totals"]();
		e.listeners["wc-blocks_added_to_cart"]();
		await e.flush();
		return bodies(e);
	},
	async busy(code) {
		const e = env({ jquery: true, hold: true });
		e.engine();
		load(e, code);
		e.listeners["jq:added_to_cart"]();
		await e.flush();
		const first = bodies(e).length;
		e.listeners["jq:removed_from_cart"]();
		await e.flush();
		const during = bodies(e).length;
		e.state.release();
		await e.flush();
		const after = bodies(e).length;
		e.state.release();
		await e.flush();
		return { first, during, after };
	},
	async listeners(code) {
		const e = env({ jquery: true, store: true });
		e.engine();
		load(e, code);
		await e.flush();
		return {
			events: Object.keys(e.listeners).sort(),
			observed: e.state.observed,
			subscribed: typeof e.state.subscribe === "function",
			key: e.state.subscribeKey || null,
			blocksGlobalRead: !!e.state.blocksGlobalRead,
			posts: bodies(e),
		};
	},
	async loading_document(code) {
		const e = env({ jquery: true, loading: true });
		e.engine();
		load(e, code);
		const before = Object.keys(e.listeners).length;
		if (e.docListeners.DOMContentLoaded) e.docListeners.DOMContentLoaded();
		return { before, after: Object.keys(e.listeners).sort() };
	},
	async observer(code) {
		const urls = [
			"https://shop.example.com/?wc-ajax=add_to_cart",
			"https://shop.example.com/?wc-ajax=remove_from_cart",
			"https://shop.example.com/?wc-ajax=apply_coupon",
			"https://shop.example.com/?wc-ajax=remove_coupon",
			"https://shop.example.com/?wc-ajax=update_order_review",
			"https://shop.example.com/?wc-ajax=get_refreshed_fragments",
			"https://shop.example.com/?wc-ajax=cawp_sync",
			"https://shop.example.com/wp-json/wc/store/v1/batch",
			"https://shop.example.com/wp-json/wc/store/v1/cart/add-item",
			"https://shop.example.com/wp-json/wc/store/v1/cart/remove-item?key=x",
			"https://shop.example.com/wp-json/wc/store/v1/cart/update-item",
			"https://shop.example.com/wp-json/wc/store/v1/cart/apply-coupon",
			"https://shop.example.com/wp-json/wc/store/v1/cart/remove-coupon",
			"https://shop.example.com/wp-json/wc/store/v1/cart",
			"https://shop.example.com/wp-json/wc/store/v1/cart/items",
			"https://shop.example.com/wp-json/wc/store/v1/cart/select-shipping-rate",
			"https://shop.example.com/wp-json/wc/store/v1/cart/add-item-extra",
			"https://shop.example.com/wp-json/wc/store/cart/add-item",
			"https://shop.example.com/?rest_route=/wc/store/v1/batch",
			"https://shop.example.com/?rest_route=%2Fwc%2Fstore%2Fv1%2Fcart%2Fremove-item",
			"https://shop.example.com/?rest_route=/wc/store/v1/cart",
			"https://shop.example.com/wp%2Djson/wc/store/v1/batch",
			"https://cdn.example.com/wp-json/wc/store/v1/batch",
			"not a url ::",
		];
		const out = {};
		for (const url of urls) {
			for (const type of ["fetch", "xmlhttprequest", "script"]) {
				const e = env({});
				e.engine();
				load(e, code);
				e.state.observer({ getEntries: () => [{ name: url, initiatorType: type }] });
				await e.flush();
				out[type + " " + url] = e.posts.length > 0;
			}
		}
		return out;
	},
	async store_changes(code) {
		const e = env({ store: true, cart: { items: [{ key: "a", quantity: 1 }], coupons: [] } });
		e.engine();
		load(e, code);
		e.state.subscribe();
		await e.flush();
		const initial = e.posts.length;
		e.state.subscribe();
		await e.flush();
		const same = e.posts.length;
		e.state.cart = { items: [{ key: "a", quantity: 2 }], coupons: [] };
		e.state.subscribe();
		await e.flush();
		const qty = e.posts.length;
		e.state.cart = { items: [{ key: "a", quantity: 2 }], coupons: [{ code: "save10" }] };
		e.state.subscribe();
		await e.flush();
		const coupon = e.posts.length;
		e.state.cart = { items: [], coupons: [{ code: "save10" }] };
		e.state.subscribe();
		await e.flush();
		return { initial, same, qty, coupon, removed: e.posts.length };
	},
	async store_missing(code) {
		const e = env({ jquery: true });
		e.w.wp = { data: { select: () => undefined, subscribe: () => { throw new Error("must not subscribe"); } } };
		e.w.wc = { wcBlocksData: {} };
		e.engine();
		load(e, code);
		await e.flush();
		const thrower = env({});
		thrower.w.wp = { data: { select: () => { throw new Error("no store"); }, subscribe: () => { throw new Error("must not subscribe"); } } };
		thrower.w.wc = { wcBlocksData: {} };
		thrower.engine();
		load(thrower, code);
		return "ok";
	},
	async no_fetch(code) {
		const e = env({});
		delete e.w.fetch;
		e.engine();
		load(e, code);
		await e.flush();
		return bodies(e);
	},
	async failed_answer(code) {
		const e = env({ jquery: true });
		e.w.fetch = (url, init) => {
			e.posts.push({ url, body: init.body, via: "fetch" });
			return Promise.reject(new Error("offline"));
		};
		e.engine();
		load(e, code);
		await e.flush();
		e.listeners["jq:added_to_cart"]();
		await e.flush();
		return { posts: bodies(e), events: e.events };
	},
	async keepalive(code) {
		const e = env({ responses: [{ e: [["00000001", "add_to_cart", {}]] }] });
		e.engine();
		load(e, code);
		await e.flush();
		return e.posts.map((p) => p.keepalive);
	},
};

let input = "";
process.stdin.setEncoding("utf8");
process.stdin.on("data", (c) => (input += c));
process.stdin.on("end", async () => {
	const { code, scenario } = JSON.parse(input);
	const result = await scenarios[scenario](code);
	process.stdout.write(JSON.stringify(result));
});

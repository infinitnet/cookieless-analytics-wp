// Store events of the page. Woo\Page\FrontCode prints this file inline in the footer block; it is never requested
// as a file. It hands the visit's session id, or the opt-out state, to the server and sends the cart events the
// server derived from the cart difference. Config c: n namespace, k opt-out storage key, u sync URL, l sync after
// load (cart and checkout pages), e watch cart changes.
(function (w, d, c) {
	"use strict";
	var api = null;
	var want = false;
	var timer = 0;
	var busy = false;
	var again = false;
	var sent = {};
	var WAIT = 400;
	var AJAX = /^(add_to_cart|remove_from_cart|apply_coupon|remove_coupon|update_order_review)$/;
	var CART_STORE = "wc/store/cart";
	var STORE = /\/wc\/store(\/v\d+)?\/(batch|cart\/(add-item|remove-item|update-item|apply-coupon|remove-coupon))(?![a-z-])/;

	// The opt-out state: the read-only flag of engine 1.4.0, or the opt-out storage key on older engines.
	function off() {
		if (api && typeof api.off === "boolean") {
			return api.off;
		}
		try {
			return !!w.localStorage.getItem(c.k);
		} catch (x) {
			return false;
		}
	}

	function post(body) {
		return w.fetch(c.u, { method: "POST", credentials: "same-origin", headers: { "Content-Type": "text/plain" }, body: body, keepalive: true });
	}

	// Acknowledges sent entries; a keepalive request still leaves when the page is closing.
	function ack(ids) {
		post(JSON.stringify({ a: ids }))["catch"](function () {});
	}

	function run() {
		if (!api || !w.fetch) {
			want = true;
			return;
		}
		if (busy) {
			again = true;
			return;
		}
		busy = true;
		var body = off() ? { o: 1 } : /^[a-z0-9]{20}$/.test(api.sid) ? { s: api.sid } : {};
		post(JSON.stringify(body))
			.then(function (r) {
				return r.ok ? r.json() : {};
			})
			.then(function (r) {
				var e = r && r.e;
				var ids = [];
				var i;
				if (!e || !e.length) {
					return;
				}
				for (i = 0; i < e.length; i++) {
					if (!sent[e[i][0]]) {
						sent[e[i][0]] = 1;
						api.event(e[i][1], e[i][2]);
					}
					ids.push(e[i][0]);
				}
				ack(ids);
			})
			["catch"](function () {})
			.then(function () {
				busy = false;
				if (again) {
					again = false;
					later();
				}
			});
	}

	// One call for a burst of signals.
	function later() {
		w.clearTimeout(timer);
		timer = w.setTimeout(run, WAIT);
	}

	// Whether a finished request wrote to the cart: a cart writing wc-ajax action or Store API route.
	function writes(url) {
		var u;
		var a;
		var r;
		try {
			u = new URL(url, w.location.href);
		} catch (x) {
			return false;
		}
		if (u.origin !== w.location.origin) {
			return false;
		}
		a = u.searchParams.get("wc-ajax");
		if (a) {
			return AJAX.test(a);
		}
		r = u.searchParams.get("rest_route") || "";
		try {
			r = decodeURIComponent(u.pathname) + " " + r;
		} catch (x) {
			r = u.pathname + " " + r;
		}
		return STORE.test(r);
	}

	function watch() {
		var b = d.body;
		var $ = w.jQuery;
		if (b && $) {
			$(b).on("added_to_cart removed_from_cart updated_wc_div updated_cart_totals wc_cart_emptied applied_coupon removed_coupon updated_checkout", later);
		}
		if (b) {
			b.addEventListener("wc-blocks_added_to_cart", later);
			b.addEventListener("wc-blocks_removed_from_cart", later);
		}
		// The only signal of a removal in the Mini-Cart, which fires no event and has no data store.
		if (w.PerformanceObserver) {
			try {
				new w.PerformanceObserver(function (l) {
					var e = l.getEntries();
					var i;
					for (i = 0; i < e.length; i++) {
						if ((e[i].initiatorType === "fetch" || e[i].initiatorType === "xmlhttprequest") && writes(e[i].name)) {
							later();
						}
					}
				}).observe({ type: "resource" });
			} catch (x) {}
		}
		store();
	}

	// The cart data store exists only with the Cart or Checkout block; it reports quantity changes and removals. It
	// is looked up by its name in wp.data: reading the global wc.wcBlocksData from inline code makes WooCommerce warn
	// about a missing script dependency.
	function store() {
		var wp = w.wp;
		var key = CART_STORE;
		var sel;
		var last = null;
		if (!wp || !wp.data || !wp.data.select || !wp.data.subscribe) {
			return;
		}
		try {
			sel = wp.data.select(key);
		} catch (x) {
			return;
		}
		if (!sel || !sel.getCartData) {
			return;
		}
		wp.data.subscribe(function () {
			var cart = sel.getCartData() || {};
			var items = cart.items || [];
			var coupons = cart.coupons || [];
			var s = "";
			var i;
			for (i = 0; i < items.length; i++) {
				s += items[i].key + ":" + items[i].quantity + ",";
			}
			s += "|";
			for (i = 0; i < coupons.length; i++) {
				s += coupons[i].code + ",";
			}
			if (last !== null && s !== last) {
				later();
			}
			last = s;
		}, key);
	}

	// Runs once the engine script is ready, right away when it already is.
	(w[c.n + "q"] = w[c.n + "q"] || []).push(function (a) {
		api = a;
		if (c.l || want) {
			later();
		}
	});
	if (c.e) {
		if (d.readyState === "loading") {
			d.addEventListener("DOMContentLoaded", watch);
		} else {
			watch();
		}
	}
})(window, document, /*cfg*/{});

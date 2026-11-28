// WooCommerce shopper flows in Chrome for the store browser suites: classic theme with shortcode cart and checkout,
// block theme with the Cart, Checkout and Mini-Cart blocks. Waits are conditions (a finished request, a selector,
// a URL), never fixed sleeps. On a failure the page is saved to CAWP_OUT for the selector that broke.
import assert from "node:assert/strict";
import { writeFileSync } from "node:fs";
import { join } from "node:path";
import { OUT } from "../../tools/lib/site.mjs";
import { NAV } from "./browser.mjs";

const T = 120_000;

/** Runs one step; on failure stores a screenshot and the HTML, then rethrows with the step name. */
export async function step(page, label, fn) {
	try {
		return await fn();
	} catch (err) {
		if (OUT) {
			const base = join(OUT, `ui-${label.replace(/\W+/g, "-").slice(0, 60)}`);
			try {
				await page.screenshot({ path: `${base}.png`, fullPage: true });
				writeFileSync(`${base}.html`, `<!-- ${page.url()} -->\n${await page.content()}`);
			} catch {
				// The page may be gone.
			}
		}
		throw new Error(`${label}: ${err.message}`);
	}
}

/** Same-origin requests in flight per page, so a flow can wait until the page is quiet. */
export function trackRequests(page) {
	const open = new Set();
	const origin = new URL(page.url() === "about:blank" ? "http://127.0.0.1" : page.url()).origin;
	page.on("request", (r) => {
		if (["fetch", "xhr", "ping"].includes(r.resourceType())) open.add(r);
	});
	const done = (r) => open.delete(r);
	// A keepalive fetch (the sync call uses one, so it survives a navigation) gets a response event but may never
	// get requestfinished, so the response counts as done.
	page.on("response", (res) => done(res.request()));
	page.on("requestfinished", done);
	page.on("requestfailed", done);
	return {
		count: () => open.size,
		async quiet(timeout = T) {
			const end = Date.now() + timeout;
			while (open.size && Date.now() < end) await page.waitForTimeout(200);
			assert.equal(open.size, 0, `requests still open on ${origin}`);
		},
	};
}

/**
 * Waits until the tracked requests of the page are quiet for a second: the engine script posts its page view after load and the
 * plugin's sync call is debounced, so leaving a page at once would cut both, which no shopper does.
 */
export async function settle(page, { calm = 1000, timeout = T } = {}) {
	// Not `networkidle`: block cart pages keep background requests going (Store API refreshes, the store code's
	// own observers), so the page never goes fully idle. Only the requests that matter here are tracked: the page
	// view at the engine, the sync call, the Store API and wc-ajax. `calm` is above the sync call's 400 ms debounce.
	const t = tracker(page);
	const start = Date.now();
	await page.waitForLoadState("load", { timeout });
	while (t.inflight > 0 || Date.now() - t.last < calm) {
		if (Date.now() - start > timeout) throw new Error(`page did not settle: open ${[...t.open].map((r) => `${r.method()} ${r.resourceType()} ${r.url()}`).join(", ")}`);
		await new Promise((r) => setTimeout(r, 100));
	}
}

const trackers = new WeakMap();
const TRACKED = /cawp_sync|\/wc\/store\/v1\/|wc-ajax=|\/_\/e\.js|:8787\/|\/in(\?|$)/;

function tracker(page) {
	let t = trackers.get(page);
	if (t) return t;
	const open = new Set();
	t = { inflight: 0, last: Date.now(), open };
	page.on("request", (r) => {
		if (!TRACKED.test(r.url())) return;
		open.add(r);
		t.inflight = open.size;
		t.last = Date.now();
	});
	const done = (r) => {
		if (!open.delete(r)) return;
		t.inflight = open.size;
		t.last = Date.now();
	};
	// A keepalive fetch (the sync call uses one, so it survives a navigation) gets a response event but may never
	// get requestfinished, so the response counts as done.
	page.on("response", (res) => done(res.request()));
	page.on("requestfinished", done);
	page.on("requestfailed", done);
	// A navigation abandons whatever the old document had open.
	page.on("framenavigated", (f) => {
		if (f !== page.mainFrame()) return;
		for (const r of [...open]) if (r.frame() !== f || r.isNavigationRequest()) open.delete(r);
		t.inflight = open.size;
	});
	trackers.set(page, t);
	return t;
}

/** Clicks and waits for the response whose URL matches. */
export async function clickFor(page, selector, urlMatch, { timeout = T } = {}) {
	const [res] = await Promise.all([page.waitForResponse((r) => urlMatch.test(r.url()), { timeout }), page.locator(selector).first().click({ timeout })]);
	return res;
}

/** Sets a select's value through the DOM and fires the events select2 and the checkout script listen to. */
export async function setSelect(page, selector, value) {
	await page.waitForSelector(selector, { state: "attached", timeout: T });
	await page.$eval(
		selector,
		(el, v) => {
			el.value = v;
			el.dispatchEvent(new Event("change", { bubbles: true }));
			if (window.jQuery) window.jQuery(el).trigger("change");
		},
		value,
	);
}

/** Classic theme, shortcode cart and checkout: the whole shopper flow. Returns the order id and URLs. */
export async function classicFlow(page, s, { coupon = true, checkout = true } = {}) {
	tracker(page);
	const p = s.products;
	await step(page, "classic shop list", async () => {
		await page.goto(s.urls.shop, NAV);
		await clickFor(page, `a.add_to_cart_button[data-product_id="${p.mug}"]`, /wc-ajax=add_to_cart/);
		await page.waitForSelector(`a.add_to_cart_button[data-product_id="${p.mug}"].added`, { timeout: T });
		await settle(page);
	});
	await step(page, "classic product form add", async () => {
		await page.goto(s.urls.product_poster, NAV);
		await page.fill("form.cart input.qty", "2");
		await Promise.all([page.waitForURL(/.*/, { waitUntil: "load", timeout: T }), page.click("form.cart button.single_add_to_cart_button")]);
		await page.waitForSelector(".woocommerce-message", { timeout: T });
		await settle(page);
	});
	await step(page, "classic variable product", async () => {
		await page.goto(s.urls.product_shirt, NAV);
		await page.selectOption("form.variations_form select[name=attribute_size]", "M");
		await page.waitForSelector("form.variations_form button.single_add_to_cart_button:not(.disabled)", { timeout: T });
		await Promise.all([page.waitForURL(/.*/, { waitUntil: "load", timeout: T }), page.click("form.variations_form button.single_add_to_cart_button")]);
		await page.waitForSelector(".woocommerce-message", { timeout: T });
		await settle(page);
	});
	await step(page, "classic cart quantity", async () => {
		await page.goto(s.urls.classic_cart, NAV);
		const row = page.locator("tr.woocommerce-cart-form__cart-item", { hasText: "Example Mug" });
		await row.locator("input.qty").fill("3");
		await row.locator("input.qty").dispatchEvent("change");
		await Promise.all([page.waitForResponse((r) => r.request().method() === "POST" && r.url().includes(new URL(s.urls.classic_cart).pathname), { timeout: T }), page.click("button[name=update_cart]")]);
		await page.waitForFunction(() => !document.querySelector(".blockUI"), null, { timeout: T });
		await settle(page);
	});
	await step(page, "classic cart remove and undo", async () => {
		await clickFor(page, `a.remove[data-product_id="${p.poster}"]`, /remove_item=/);
		await page.waitForSelector(".woocommerce-message a.restore-item", { timeout: T });
		await page.waitForFunction(() => !document.querySelector(".blockUI"), null, { timeout: T });
		await clickFor(page, ".woocommerce-message a.restore-item", /undo_item=/);
		await page.waitForSelector(`a.remove[data-product_id="${p.poster}"]`, { timeout: T });
		await page.waitForFunction(() => !document.querySelector(".blockUI"), null, { timeout: T });
		await settle(page);
	});
	if (coupon) {
		await step(page, "classic coupon apply and remove", async () => {
			await page.fill("#coupon_code", "save5");
			await clickFor(page, "button[name=apply_coupon]", /wc-ajax=apply_coupon/);
			await page.waitForSelector('a.woocommerce-remove-coupon[data-coupon="save5"]', { timeout: T });
			await page.waitForFunction(() => !document.querySelector(".blockUI"), null, { timeout: T });
			await clickFor(page, 'a.woocommerce-remove-coupon[data-coupon="save5"]', /wc-ajax=remove_coupon/);
			await page.waitForFunction(() => !document.querySelector('a.woocommerce-remove-coupon[data-coupon="save5"]') && !document.querySelector(".blockUI"), null, { timeout: T });
			await settle(page);
		});
	}
	if (!checkout) return {};
	return classicCheckout(page, s);
}

/** Classic checkout as a guest with cash on delivery. */
export async function classicCheckout(page, s) {
	return step(page, "classic checkout", async () => {
		await page.goto(s.urls.classic_checkout, NAV);
		await page.waitForSelector("#billing_first_name", { timeout: T });
		await setSelect(page, "#billing_country", "US");
		await page.waitForFunction(() => !document.querySelector(".blockUI"), null, { timeout: T });
		await setSelect(page, "#billing_state", "CA");
		await page.fill("#billing_first_name", "Test");
		await page.fill("#billing_last_name", "Buyer");
		await page.fill("#billing_address_1", "1 Example Street");
		await page.fill("#billing_city", "Example City");
		await page.fill("#billing_postcode", "90001");
		await page.fill("#billing_email", "buyer@example.com");
		await page.waitForFunction(() => !document.querySelector(".blockUI"), null, { timeout: T });
		// The payment box is re-rendered by update_order_review; pick the gateway through its label and confirm it.
		await page.waitForSelector("#payment_method_cod", { state: "attached", timeout: T });
		await page.locator('label[for="payment_method_cod"]').click({ timeout: T });
		await page.$eval("#payment_method_cod", (el) => {
			if (!el.checked) {
				el.checked = true;
				el.dispatchEvent(new Event("change", { bubbles: true }));
			}
		});
		await page.waitForFunction(() => document.querySelector("#payment_method_cod")?.checked && !document.querySelector(".blockUI"), null, { timeout: T });
		await Promise.all([page.waitForURL(/order-received/, { timeout: T, waitUntil: "load" }), page.click("#place_order")]);
		const url = page.url();
		return { orderId: Number((/order-received\/(\d+)/.exec(url) ?? [])[1] ?? 0), received: url };
	});
}

/** Block theme with the Cart, Checkout and Mini-Cart blocks. */
export async function blocksFlow(page, s, { checkout = true } = {}) {
	tracker(page);
	const p = s.products;
	const store = /\/wc\/store\/v1\/(batch|cart)/;
	await step(page, "blocks product collection add", async () => {
		await page.goto(s.urls.shop, NAV);
		await settle(page);
		await clickFor(page, `button.add_to_cart_button[data-product_id="${p.mug}"]`, store);
		await page.waitForFunction((id) => /in cart|added/i.test(document.querySelector(`button.add_to_cart_button[data-product_id="${id}"]`)?.textContent ?? "") || !!document.querySelector(`[data-product_id="${id}"].added`), p.mug, { timeout: T });
		await settle(page);
	});
	await step(page, "blocks product page add", async () => {
		await page.goto(s.urls.product_poster, NAV);
		const qty = page.locator("form.cart input.qty, .wc-block-components-quantity-selector input, input.input-text.qty").first();
		if (await qty.count()) await qty.fill("2");
		const button = page.locator("form.cart button.single_add_to_cart_button, .wc-block-add-to-cart-with-options button[type=submit], button.single_add_to_cart_button").first();
		const reloads = await page.locator("form.cart button.single_add_to_cart_button").count();
		await settle(page);
		if (reloads) await Promise.all([page.waitForURL(/.*/, { waitUntil: "load", timeout: T }), button.click()]);
		else await Promise.all([page.waitForResponse((r) => store.test(r.url()), { timeout: T }), button.click()]);
		await settle(page);
	});
	await step(page, "blocks variable product", async () => {
		await page.goto(s.urls.product_shirt, NAV);
		await settle(page);
		const select = page.locator("select[name=attribute_size], select#size").first();
		if (await select.count()) await select.selectOption("S");
		else await page.locator('[data-wp-on--click*="attribute"], .wc-block-add-to-cart-with-options-variation-selector-attribute-options__pill', { hasText: /^S$/ }).first().click();
		const button = page.locator("button.single_add_to_cart_button:not(.disabled), .wc-block-add-to-cart-with-options button[type=submit]").first();
		const reloads = await page.locator("form.cart button.single_add_to_cart_button").count();
		if (reloads) await Promise.all([page.waitForURL(/.*/, { waitUntil: "load", timeout: T }), button.click()]);
		else await Promise.all([page.waitForResponse((r) => store.test(r.url()), { timeout: T }), button.click()]);
		await settle(page);
	});
	await step(page, "blocks Mini-Cart removal", async () => {
		await page.goto(s.urls.mini_cart, NAV);
		await settle(page);
		await page.locator(".wc-block-mini-cart__button").first().click({ timeout: T });
		const row = page.locator(".wc-block-mini-cart__drawer .wc-block-cart-items__row", { hasText: "Example Mug" });
		const remove = row.locator(".wc-block-cart-item__remove-link, button[aria-label*=Remove]").first();
		await remove.waitFor({ timeout: T });
		const before = await page.locator(".wc-block-mini-cart__drawer .wc-block-cart-items__row").count();
		await Promise.all([page.waitForResponse((r) => store.test(r.url()) && r.request().method() === "POST", { timeout: T }), remove.click()]);
		await page.waitForFunction((n) => document.querySelectorAll(".wc-block-mini-cart__drawer .wc-block-cart-items__row").length < n, before, { timeout: T });
		await settle(page);
	});
	await step(page, "blocks cart quantity and coupon", async () => {
		await page.goto(s.urls.block_cart, NAV);
		await page.waitForSelector(".wc-block-cart-items__row", { timeout: T });
		// The Mini-Cart step removed the mug; raise the poster from 2 to 3.
		const plus = page.locator(".wc-block-cart-items__row", { hasText: "Example Poster" }).locator(".wc-block-components-quantity-selector__button--plus");
		await Promise.all([page.waitForResponse((r) => store.test(r.url()) && r.request().method() === "POST", { timeout: T }), plus.click()]);
		const open = page.locator(".wc-block-components-totals-coupon-link, .wc-block-components-totals-coupon .wc-block-components-panel__button").first();
		await open.click({ timeout: T });
		await page.locator(".wc-block-components-totals-coupon__input input, #wc-block-components-totals-coupon__input-coupon, input[id^=wc-block-components-totals-coupon__input]").first().fill("save5");
		await Promise.all([page.waitForResponse((r) => store.test(r.url()) && r.request().method() === "POST", { timeout: T }), page.locator(".wc-block-components-totals-coupon__button").first().click()]);
		await page.waitForSelector(".wc-block-components-totals-discount__coupon-list-item, .wc-block-components-chip", { timeout: T });
		await Promise.all([page.waitForResponse((r) => store.test(r.url()) && r.request().method() === "POST", { timeout: T }), page.locator(".wc-block-components-chip__remove").first().click()]);
		await settle(page);
	});
	if (!checkout) return {};
	return blocksCheckout(page, s);
}

/** Waits until the page's Store API requests have been settled for `calm` milliseconds. */
export async function storeApiQuiet(page, { calm = 1500, timeout = T } = {}) {
	await page.evaluate(
		({ calm: c, timeout: limit }) =>
			new Promise((resolve, reject) => {
				let last = performance.now();
				const seen = new Set();
				const obs = new PerformanceObserver((list) => {
					for (const e of list.getEntries()) if (/\/wc\/store\/v1\//.test(e.name) && !seen.has(e)) {
						seen.add(e);
						last = performance.now();
					}
				});
				obs.observe({ type: "resource", buffered: false });
				const start = performance.now();
				const tick = () => {
					const busy = document.querySelector(".wc-block-components-checkout-place-order-button--loading, .wc-block-components-spinner, .is-loading");
					if (!busy && performance.now() - last >= c) {
						obs.disconnect();
						resolve();
					} else if (performance.now() - start > limit) {
						obs.disconnect();
						reject(new Error("Store API not quiet"));
					} else setTimeout(tick, 200);
				};
				tick();
			}),
		{ calm, timeout },
	);
}

/** Waits until the Checkout block's data stores are idle (no calculation, no customer data update in flight). */
export async function checkoutIdle(page, timeout = T) {
	await page.waitForFunction(
		() => {
			const d = window.wp && window.wp.data;
			if (!d) return false;
			const co = d.select("wc/store/checkout");
			const cart = d.select("wc/store/cart");
			if (!co) return false;
			const busy = (o, m) => !!(o && typeof o[m] === "function" && o[m]());
			return busy(co, "isIdle") && !busy(co, "isCalculating") && !busy(co, "isProcessing") && !busy(cart, "isCustomerDataUpdating") && !busy(cart, "isShippingRateBeingSelected") && !busy(cart, "isApplyingCoupon");
		},
		null,
		{ timeout, polling: 250 },
	);
}

/** Checkout block as a guest with cash on delivery. */
export async function blocksCheckout(page, s) {
	return step(page, "blocks checkout", async () => {
		await page.goto(s.urls.block_checkout, NAV);
		await page.waitForSelector("#email", { timeout: T });
		await page.fill("#email", "buyer@example.com");
		const country = page.locator("#shipping-country");
		if ((await country.evaluate((el) => el.tagName)) === "SELECT") await country.selectOption("US");
		await page.fill("#shipping-first_name", "Test");
		await page.fill("#shipping-last_name", "Buyer");
		await page.fill("#shipping-address_1", "1 Example Street");
		await page.fill("#shipping-city", "Example City");
		const state = page.locator("#shipping-state");
		if ((await state.evaluate((el) => el.tagName)) === "SELECT") await state.selectOption("CA");
		else await state.fill("California");
		await page.fill("#shipping-postcode", "90001");
		await page.locator('input[name="radio-control-wc-payment-method-options"][value="cod"]').check({ force: true });
		// The block ignores a click while it recalculates (address, payment method, totals): wait until the checkout
		// and cart data stores report idle and no Store API request finished for a moment, then place the order. The
		// order request is POST .../checkout without `__experimental_calc_totals` (that one only updates the draft).
		// Leaving a field pushes the address (cart/update-customer) and makes the block drop a click that arrives
		// meanwhile, so blur first and wait for that update to finish.
		await page.evaluate(() => document.activeElement instanceof HTMLElement && document.activeElement.blur());
		await storeApiQuiet(page);
		await checkoutIdle(page);
		const [res] = await Promise.all([
			page.waitForResponse((r) => /\/wc\/store\/v1\/checkout(\?|$)/.test(r.url()) && !r.url().includes("calc_totals") && r.request().method() === "POST", { timeout: T }),
			page.locator(".wc-block-components-checkout-place-order-button").click(),
		]);
		const answer = await res.text().catch(() => "");
		assert.ok(res.status() < 300, `Store API checkout answered ${res.status()}: ${answer.slice(0, 300)}`);
		try {
			await page.waitForURL(/order-received/, { timeout: T, waitUntil: "load" });
		} catch (err) {
			throw new Error(`no redirect after the Store API checkout answered ${res.status()} ${answer.slice(0, 400)}: ${err.message.split("\n")[0]}`);
		}
		const url = page.url();
		return { orderId: Number((/order-received\/(\d+)/.exec(url) ?? [])[1] ?? 0), received: url };
	});
}

/** The order edit screen for the active storage (HPOS page or the posts editor). */
export async function orderEditUrl(WP, fixture, orderId) {
	const st = await fixture("storage_state");
	return st.hpos ? `${WP}/wp-admin/admin.php?page=wc-orders&action=edit&id=${orderId}` : `${WP}/wp-admin/post.php?post=${orderId}&action=edit`;
}

/**
 * A manual refund through the order screen's Refund button, as a shop manager does it. With taxes on, WooCommerce
 * makes the amount field read only and computes it from refunded line quantities, so the refund names a line and a
 * quantity; the computed amount is returned.
 */
export async function adminRefund(page, url, { line, qty = 1, reason = "Test refund" }) {
	return step(page, `admin refund ${line} ${qty}`, async () => {
		await page.goto(url, NAV);
		await page.click("button.refund-items", { timeout: T });
		const input = page.locator("#order_line_items tr.item", { hasText: line }).locator("input.refund_order_item_qty");
		await input.fill(String(qty));
		await input.dispatchEvent("change");
		await page.waitForFunction(() => Number.parseFloat(document.querySelector("#refund_amount")?.value || "0") > 0, null, { timeout: T });
		const amount = Number.parseFloat(await page.$eval("#refund_amount", (el) => el.value));
		await page.fill("#refund_reason", reason);
		const before = await page.locator("tr.refund").count();
		page.once("dialog", (d) => d.accept());
		// WooCommerce reloads the screen after a successful refund; the new refund row is the proof.
		const [res] = await Promise.all([page.waitForResponse((r) => r.url().includes("admin-ajax.php") && (r.request().postData() ?? "").includes("woocommerce_refund_line_items"), { timeout: T }), page.click("button.do-manual-refund")]);
		assert.equal(res.status(), 200, "refund request answered");
		await page.waitForFunction((n) => document.readyState === "complete" && document.querySelectorAll("tr.refund").length > n, before, { timeout: T, polling: 500 });
		return amount;
	});
}

/** Changes the order status in the order screen and saves. */
export async function adminStatus(page, url, status) {
	return step(page, `admin status ${status}`, async () => {
		await page.goto(url, NAV);
		await setSelect(page, "#order_status", `wc-${status}`);
		// The save posts back to the same URL: wait for the POST, then for the saved screen with its notice.
		await Promise.all([page.waitForResponse((r) => r.request().method() === "POST" && /post\.php|page=wc-orders/.test(r.url()), { timeout: T }), page.click("button.save_order")]);
		await page.waitForSelector(".notice-success, #message.updated", { timeout: T });
		await page.waitForSelector("#order_status", { state: "attached", timeout: T });
		const now = await page.$eval("#order_status", (el) => el.value);
		assert.equal(now, `wc-${status}`, "status saved");
	});
}

# Mutation checks of the store suites

Plan section 8: the regression tests for dedupe, void and refund (and the other guarded store behavior) are mutation checked: each must fail when the guarded line is removed. Two kinds of deliberate break exist.

A mutation counts as **caught** only when the scenario that guards it passed without the break in the same run (control) and failed with it. A mutation whose code is not merged, or whose anchor no longer matches, is **pending**, never caught. A suite that stays green with the break is a **survivor** and fails the mutation run.

## Hook level breaks (no source edit)

Run by `tests/playground/store-mutations.test.mjs` inside one Playground server (`npm run test:store -- --grep mutation` or the whole store group), each in the order storage mode its scenario needs (HPOS unless the table says otherwise). The harness must-use plugin removes the plugin's own callbacks from the listed hooks (`cawp_test_mutation` option, set through the `mutation` fixture), after the modules registered them.

| Id | Hooks stripped | Guards | Scenario that must fail |
|---|---|---|---|
| `no-session-attach` | `woocommerce_checkout_order_created`, `woocommerce_store_api_checkout_order_processed`, `woocommerce_new_order` | Session id copied into the outbox at order creation (4.6 session attach) | Classic checkout with a session id: purchase carries the sid, checkout steps sent |
| `no-sync-endpoint` | `wc_ajax_cawp_sync` | Browser to server hand over of the session id and the objection (4.5 sync endpoint) | Checkout block (Store API) with a session id |
| `no-refund-hooks` | `woocommerce_order_refunded`, `woocommerce_refund_created`, `woocommerce_update_order` | Refunds reported (4.6 lifecycle) | Two partial refunds, each once |
| `no-status-hooks` | `woocommerce_order_status_changed`, `woocommerce_update_order` | Void on cancellation | On-hold order cancelled: one void |
| `no-trash-hooks` | `woocommerce_trash_order`, `woocommerce_untrash_order`, `woocommerce_before_delete_order` | Void on trash and delete through the order data store (HPOS) | Trash, untrash, delete (`$order->delete()`), HPOS storage |
| `no-legacy-post-hooks` | `trashed_post`, `untrashed_post`, `before_delete_post` | Void on trash and delete from the wp-admin posts screens, which call `wp_trash_post()`, `wp_untrash_post()` and `wp_delete_post()` and fire no WooCommerce order hook (legacy storage) | Move to Trash on the order edit screen, Restore and Delete Permanently from the orders list, legacy posts storage |
| `no-flush` | `cawp_flush` | The Action Scheduler runner that sends the outbox (4.7) | Guest order without a session: purchase reported |
| `no-cart-snapshot` | `woocommerce_cart_loaded_from_session` | Cart snapshot at the start of the request (4.5 step 1) | AJAX add, then a Store API add of a line already in the cart: deltas 1 and 2 |
| `no-shutdown-diff` | `shutdown` | Cart difference at shutdown, the only point an AJAX or Store API request reaches (4.5 step 2) | Same cart scenario |
| `no-footer` | `wp_footer` | Page events printed in the footer block (4.5 page context events) | `view_item` once on a product page |

Measured on the merge preview: stripping `woocommerce_order_refunded` alone survived, because a refund also fires `woocommerce_update_order` and the reconciler runs from both (plan 4.6: safe from any of its hooks). The entry therefore strips both; the narrow guard of the refund decision itself is the source level `refund-not-queued`.

The reconciler is meant to be safe from any of its hooks, so a break of one hook can be covered by another hook on purpose. Such a survivor is reported with the hook list, so the owner can decide whether the redundancy is intended (then the entry moves to the source level list with a narrower break) or whether a hook is missing.

## Source level breaks (one edited line)

Run by `node tools/mutate.mjs` (`npm run test:mutations`), defined in `tools/mutations.json`. Each entry copies the repository to a scratch directory, applies one regular expression replacement in every matching PHP file under the given directory of the plugin, boots its own Playground server with WooCommerce, runs only the named suite and cases (`--grep`), and deletes the copy. `node tools/mutate.mjs --list` shows which anchors exist in the current checkout.

| Id | Anchor (directory) | Guards | Must be caught by |
|---|---|---|---|
| `outbox-not-unique` | `UNIQUE KEY` to `KEY` (`src/Woo/Queue`) | Dedupe layer 2: unique key on order, operation, reference | `store-orders`: dedupe (a copied outbox row is refused; the reported state alone already stops the rehook, so the first version of this check let the break survive) |
| `reported-state-not-saved` | `->save_meta_data()` to `->get_id()` (`src/Woo/Orders`) | Dedupe layer 3 and refund gating: reported state stored on the order | `store-orders`: partial refunds, dedupe |
| `refund-not-queued` | `! $reported->has_refund(` to `$reported->has_refund(` (`src/Woo/Orders`) | A refund of a reported order is queued (reconciler decision) | `store-orders`: partial refunds |
| `void-not-sent` | `Row::OP_VOID, '', Row::DUE` to `... Row::SKIPPED` (`src/Woo/Orders`) | Void of a cancelled, failed, trashed or deleted reported order | `store-orders`: cancel, trash |
| `cart-emptied-ignored` | `'woocommerce_cart_emptied'` (`src/Woo/Page`) | No removals derived when WooCommerce empties the cart after an order | `store-page`: placing the order empties the cart without remove_from_cart (classic checkout with a cart snapshot; a Store API only shopper has no cookie session and no snapshot, so the first version let the break survive) |
| `retry-after-ignored` | `'retry-after'` (`src`) | 429 waits `Retry-After`, not a full backoff step | `store-orders`: 429 with Retry-After |
| `redirects-followed` | `'redirection' => 0` (`src`) | The API key never follows a redirect | `store-orders`: redirect never followed |
| `sec-fetch-site-ignored` | `'same-origin'` (`src/Woo/Page`) | Sync endpoint refuses cross-site calls | `store-page`: Sec-Fetch-Site cross-site |
| `sid-pattern-loose` | `Limits::SID_RE` loosened to `^[A-Za-z0-9-]{1,64}$` (`src/Engine`) | Session ids checked against the engine pattern before use (the page and order code both call `Limits::is_sid()`, so the pattern lives in one place) | `store-orders`: malformed session ids never sent |
| `objected-full-payload` | the amount only branch of `PayloadBuilder::sale()` (flag on the row or the order) disabled (`src/Woo/Orders`) | An order of a visitor who objected carries `val`, `cur`, `oid` and `ts` only | `store-orders`: opt-out flag, purchase without session (exact payload) |
| `objection-not-kept-on-order` | the order meta `_cawp_objected` read as absent in `OrderReader` (`src/Woo/Orders`) | A sale row written after the placement row is gone, and a subscription renewal, carry the amount only | `store-orders`: opt-out flag kept on the order (exact payloads) |
| `no-automatic-probe` | the probe time check of a paused run made false (`src/Woo/Queue`) | A paused queue repeats the key check an hour later and resumes | `store-orders`: a paused queue resumes on its own |
| `reported-state-in-rest` | the `woocommerce_rest_prepare_shop_order_object` filter renamed (`src/Woo/Orders`) | `_cawp_reported` is not in REST order answers | `store-orders`: the reported state stays out of REST order answers |

Not on the list: renaming the `woocommerce_order_refunded` hook alone cannot be caught. A refund also fires `woocommerce_update_order`, and the reconciler runs from both on purpose (plan 4.6), so the refund still arrives. The hook level `no-refund-hooks` strips both, and the source level `refund-not-queued` guards the decision itself.

## Adding a mutation

1. Write or find the scenario that guards the behavior and make sure it is green.
2. Add a hook level entry (`cawp_test_hook_mutations()` in `mu/cawp-test-harness.php` and the table in `store-mutations.test.mjs`) when one hook is the only path, otherwise a source level entry in `tools/mutations.json` with the narrowest anchor.
3. Run it and record the result here only when it is caught.

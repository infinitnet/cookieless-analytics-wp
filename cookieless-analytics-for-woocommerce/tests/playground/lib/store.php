<?php
/**
 * WooCommerce fixtures of the store suites (milestone 8). Loaded by the test harness must-use plugin and by
 * setup.php, never by the plugin.
 *
 * Everything here works on a throwaway Playground shop with synthetic data (example.com). The plugin's own state
 * (outbox table, reported state on the order, Action Scheduler actions) is read generically, because the order lane
 * may still change column names; the suites only rely on what the plan fixes: the table `{prefix}cawp_outbox`, the
 * actions `cawp_flush` and `cawp_cleanup` in the group `cookieless-analytics`, and protected order meta that starts
 * with `_cawp`.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Utilities\OrderUtil;

const CAWP_TEST_STORE_OPTION = 'cawp_test_store';
const CAWP_TEST_AS_GROUP     = 'cookieless-analytics';
const CAWP_TEST_FLUSH_HOOK   = 'cawp_flush';

/**
 * Store fixture ids, created by cawp_test_store_setup().
 *
 * @return array<string, mixed>
 */
function cawp_test_store(): array {
	$store = get_option( CAWP_TEST_STORE_OPTION, array() );
	return is_array( $store ) ? $store : array();
}

/**
 * Creates or finds a page by slug and returns its id.
 *
 * @param string $slug    Slug.
 * @param string $title   Title.
 * @param string $content Content.
 * @return int
 */
function cawp_test_store_page( string $slug, string $title, string $content ): int {
	$page = get_page_by_path( $slug );
	if ( $page ) {
		if ( $page->post_content !== $content ) {
			wp_update_post(
				array(
					'ID'           => $page->ID,
					'post_content' => $content,
				)
			);
		}
		return (int) $page->ID;
	}
	return (int) wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_name'    => $slug,
			'post_title'   => $title,
			'post_content' => $content,
		)
	);
}

/**
 * A simple product, found by SKU or created.
 *
 * @param string $sku      SKU.
 * @param string $name     Name.
 * @param string $price    Regular price.
 * @param int    $category Category term id.
 * @param bool   $virtual  Virtual product (no shipping).
 * @return int
 */
function cawp_test_simple_product( string $sku, string $name, string $price, int $category, bool $virtual = false ): int {
	$id = wc_get_product_id_by_sku( $sku );
	if ( $id ) {
		return (int) $id;
	}
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_sku( $sku );
	$p->set_regular_price( $price );
	$p->set_status( 'publish' );
	$p->set_catalog_visibility( 'visible' );
	$p->set_category_ids( array( $category ) );
	$p->set_virtual( $virtual );
	$p->set_manage_stock( false );
	$p->set_stock_status( 'instock' );
	return (int) $p->save();
}

/**
 * Term id of a product category, created when missing.
 *
 * @param string $name Name.
 * @param string $slug Slug.
 * @return int
 */
function cawp_test_category( string $name, string $slug ): int {
	$term = get_term_by( 'slug', $slug, 'product_cat' );
	if ( $term ) {
		return (int) $term->term_id;
	}
	$t = wp_insert_term( $name, 'product_cat', array( 'slug' => $slug ) );
	return is_wp_error( $t ) ? 0 : (int) $t['term_id'];
}

/**
 * One time shop setup: settings, tax, shipping, gateways, products, coupons and the classic and block cart and
 * checkout pages. Idempotent. Returns the fixture ids.
 *
 * @return array<string, mixed>
 */
function cawp_test_store_setup(): array {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return array();
	}
	// A new shop starts in "coming soon" mode, which hides the store pages from visitors.
	update_option( 'woocommerce_coming_soon', 'no' );
	update_option( 'woocommerce_store_pages_only', 'no' );
	update_option( 'woocommerce_currency', 'USD' );
	update_option( 'woocommerce_default_country', 'US:CA' );
	update_option( 'woocommerce_store_address', '1 Example Street' );
	update_option( 'woocommerce_store_city', 'Example City' );
	update_option( 'woocommerce_store_postcode', '90001' );
	update_option( 'woocommerce_allowed_countries', 'all' );
	update_option( 'woocommerce_ship_to_countries', '' );
	update_option( 'woocommerce_enable_guest_checkout', 'yes' );
	update_option( 'woocommerce_enable_checkout_login_reminder', 'no' );
	update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' );
	update_option( 'woocommerce_enable_ajax_add_to_cart', 'yes' );
	update_option( 'woocommerce_cart_redirect_after_add', 'no' );
	update_option( 'woocommerce_allow_tracking', 'no' );
	update_option( 'woocommerce_show_marketplace_suggestions', 'no' );
	update_option( 'woocommerce_task_list_hidden', 'yes' );
	update_option( 'woocommerce_checkout_phone_field', 'optional' );
	update_option( 'woocommerce_checkout_company_field', 'hidden' );
	update_option( 'woocommerce_checkout_address_2_field', 'hidden' );

	// Tax: 10 percent everywhere, prices without tax, so purchases carry a tax amount.
	update_option( 'woocommerce_calc_taxes', 'yes' );
	update_option( 'woocommerce_prices_include_tax', 'no' );
	update_option( 'woocommerce_tax_based_on', 'base' );
	global $wpdb;
	$rates = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_tax_rates" );
	if ( 0 === $rates ) {
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Tax',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);
	}

	// Shipping: flat rate 4.00 in the "rest of the world" zone.
	$zone      = new WC_Shipping_Zone( 0 );
	$flat_rate = 0;
	foreach ( $zone->get_shipping_methods() as $instance_id => $method ) {
		if ( 'flat_rate' === $method->id ) {
			$flat_rate = (int) $instance_id;
		}
	}
	if ( 0 === $flat_rate ) {
		$flat_rate = (int) $zone->add_shipping_method( 'flat_rate' );
	}
	update_option(
		'woocommerce_flat_rate_' . $flat_rate . '_settings',
		array(
			'title'      => 'Flat rate',
			'tax_status' => 'taxable',
			'cost'       => '4.00',
		)
	);
	WC_Cache_Helper::get_transient_version( 'shipping', true );

	// Offline gateways: cash on delivery (processing), bank transfer and check (on-hold).
	update_option(
		'woocommerce_cod_settings',
		array(
			'enabled'            => 'yes',
			'title'              => 'Cash on delivery',
			'enable_for_methods' => array(),
			'enable_for_virtual' => 'yes',
		)
	);
	update_option(
		'woocommerce_bacs_settings',
		array(
			'enabled' => 'yes',
			'title'   => 'Direct bank transfer',
		)
	);
	update_option(
		'woocommerce_cheque_settings',
		array(
			'enabled' => 'yes',
			'title'   => 'Check payments',
		)
	);

	$kitchen = cawp_test_category( 'Kitchen', 'kitchen' );
	$decor   = cawp_test_category( 'Decor', 'decor' );
	$apparel = cawp_test_category( 'Apparel', 'apparel' );
	$books   = cawp_test_category( 'Books', 'books' );

	$mug    = cawp_test_simple_product( 'EX-MUG', 'Example Mug', '12.00', $kitchen );
	$poster = cawp_test_simple_product( 'EX-POSTER', 'Example Poster', '20.00', $decor );
	$ebook  = cawp_test_simple_product( 'EX-EBOOK', 'Example Ebook', '5.00', $books, true );

	// Variable product with a local attribute "Size" (S, M).
	$shirt = (int) wc_get_product_id_by_sku( 'EX-SHIRT' );
	if ( ! $shirt ) {
		$p    = new WC_Product_Variable();
		$attr = new WC_Product_Attribute();
		$attr->set_name( 'Size' );
		$attr->set_options( array( 'S', 'M' ) );
		$attr->set_visible( true );
		$attr->set_variation( true );
		$p->set_name( 'Example Shirt' );
		$p->set_sku( 'EX-SHIRT' );
		$p->set_status( 'publish' );
		$p->set_category_ids( array( $apparel ) );
		$p->set_attributes( array( $attr ) );
		$shirt = (int) $p->save();
		foreach ( array(
			'S' => '25.00',
			'M' => '27.00',
		) as $size => $price ) {
			$v = new WC_Product_Variation();
			$v->set_parent_id( $shirt );
			$v->set_sku( 'EX-SHIRT-' . $size );
			$v->set_attributes( array( 'size' => $size ) );
			$v->set_regular_price( $price );
			$v->set_status( 'publish' );
			$v->set_stock_status( 'instock' );
			$v->save();
		}
		WC_Product_Variable::sync( $shirt );
	}
	$shirt_s = (int) wc_get_product_id_by_sku( 'EX-SHIRT-S' );
	$shirt_m = (int) wc_get_product_id_by_sku( 'EX-SHIRT-M' );

	$coupons = array();
	foreach ( array(
		'save5'  => array( 'fixed_cart', '5' ),
		'tenoff' => array( 'percent', '10' ),
	) as $code => $def ) {
		$id = wc_get_coupon_id_by_code( $code );
		if ( ! $id ) {
			$c = new WC_Coupon();
			$c->set_code( $code );
			$c->set_discount_type( $def[0] );
			$c->set_amount( (float) $def[1] );
			$id = $c->save();
		}
		$coupons[ $code ] = (int) $id;
	}

	// Block pages: WooCommerce's own cart and checkout pages, block based on a new shop. Classic pages: shortcodes.
	$block_cart     = (int) get_option( 'cawp_test_block_cart', wc_get_page_id( 'cart' ) );
	$block_checkout = (int) get_option( 'cawp_test_block_checkout', wc_get_page_id( 'checkout' ) );
	if ( $block_cart <= 0 || ! has_block( 'woocommerce/cart', $block_cart ) ) {
		$block_cart = cawp_test_store_page( 'block-cart', 'Cart', '<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart alignwide is-loading"><!-- wp:woocommerce/filled-cart-block --><div class="wp-block-woocommerce-filled-cart-block"><!-- wp:woocommerce/cart-items-block --><div class="wp-block-woocommerce-cart-items-block"><!-- wp:woocommerce/cart-line-items-block --><div class="wp-block-woocommerce-cart-line-items-block"></div><!-- /wp:woocommerce/cart-line-items-block --></div><!-- /wp:woocommerce/cart-items-block --><!-- wp:woocommerce/cart-totals-block --><div class="wp-block-woocommerce-cart-totals-block"><!-- wp:woocommerce/cart-order-summary-block --><div class="wp-block-woocommerce-cart-order-summary-block"></div><!-- /wp:woocommerce/cart-order-summary-block --><!-- wp:woocommerce/proceed-to-checkout-block --><div class="wp-block-woocommerce-proceed-to-checkout-block"></div><!-- /wp:woocommerce/proceed-to-checkout-block --></div><!-- /wp:woocommerce/cart-totals-block --></div><!-- /wp:woocommerce/filled-cart-block --><!-- wp:woocommerce/empty-cart-block --><div class="wp-block-woocommerce-empty-cart-block"></div><!-- /wp:woocommerce/empty-cart-block --></div><!-- /wp:woocommerce/cart -->' );
	}
	update_option( 'cawp_test_block_cart', $block_cart, false );
	update_option( 'cawp_test_block_checkout', $block_checkout, false );
	$classic_cart     = cawp_test_store_page( 'classic-cart', 'Classic cart', '<!-- wp:shortcode -->[woocommerce_cart]<!-- /wp:shortcode -->' );
	$classic_checkout = cawp_test_store_page( 'classic-checkout', 'Classic checkout', '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->' );
	// A page with the Mini-Cart block, for themes whose header has none.
	$mini_cart = cawp_test_store_page( 'mini-cart-page', 'Mini cart page', '<!-- wp:woocommerce/mini-cart /--><!-- wp:paragraph --><p>Mini-Cart test page.</p><!-- /wp:paragraph -->' );

	$store = array(
		'products'  => array(
			'mug'     => $mug,
			'poster'  => $poster,
			'ebook'   => $ebook,
			'shirt'   => $shirt,
			'shirt_s' => $shirt_s,
			'shirt_m' => $shirt_m,
		),
		'skus'      => array(
			'mug'     => 'EX-MUG',
			'poster'  => 'EX-POSTER',
			'ebook'   => 'EX-EBOOK',
			'shirt_s' => 'EX-SHIRT-S',
			'shirt_m' => 'EX-SHIRT-M',
		),
		'categories' => array(
			'kitchen' => $kitchen,
			'decor'   => $decor,
			'apparel' => $apparel,
			'books'   => $books,
		),
		'coupons'   => $coupons,
		'flat_rate' => 'flat_rate:' . $flat_rate,
		'pages'     => array(
			'shop'             => wc_get_page_id( 'shop' ),
			'myaccount'        => wc_get_page_id( 'myaccount' ),
			'block_cart'       => $block_cart,
			'block_checkout'   => $block_checkout,
			'classic_cart'     => $classic_cart,
			'classic_checkout' => $classic_checkout,
			'mini_cart'        => $mini_cart,
		),
	);
	update_option( CAWP_TEST_STORE_OPTION, $store, false );
	cawp_test_store_mode( 'classic' );
	return cawp_test_store_info();
}

/**
 * Switches the shop's cart and checkout pages: `classic` (shortcodes) or `blocks` (Cart and Checkout blocks).
 *
 * @param string $mode Mode.
 * @return array<string, mixed>
 */
function cawp_test_store_mode( string $mode ): array {
	$store = cawp_test_store();
	$pages = $store['pages'] ?? array();
	if ( 'blocks' === $mode ) {
		update_option( 'woocommerce_cart_page_id', (int) ( $pages['block_cart'] ?? 0 ) );
		update_option( 'woocommerce_checkout_page_id', (int) ( $pages['block_checkout'] ?? 0 ) );
	} else {
		update_option( 'woocommerce_cart_page_id', (int) ( $pages['classic_cart'] ?? 0 ) );
		update_option( 'woocommerce_checkout_page_id', (int) ( $pages['classic_checkout'] ?? 0 ) );
	}
	return cawp_test_store_info();
}

/**
 * URLs and ids the suites need, read live.
 *
 * @return array<string, mixed>
 */
function cawp_test_store_info(): array {
	$store = cawp_test_store();
	$urls  = array();
	foreach ( (array) ( $store['pages'] ?? array() ) as $k => $id ) {
		$urls[ $k ] = (string) get_permalink( (int) $id );
	}
	foreach ( (array) ( $store['products'] ?? array() ) as $k => $id ) {
		$urls[ 'product_' . $k ] = (string) get_permalink( (int) $id );
	}
	foreach ( (array) ( $store['categories'] ?? array() ) as $k => $id ) {
		$link                     = get_term_link( (int) $id, 'product_cat' );
		$urls[ 'category_' . $k ] = is_wp_error( $link ) ? '' : (string) $link;
	}
	$cart     = (int) get_option( 'woocommerce_cart_page_id' );
	$checkout = (int) get_option( 'woocommerce_checkout_page_id' );
	return array_merge(
		$store,
		array(
			'urls'     => $urls,
			'cart'     => (string) wc_get_cart_url(),
			'checkout' => (string) wc_get_checkout_url(),
			'mode'     => has_block( 'woocommerce/checkout', $checkout ) ? 'blocks' : 'classic',
			'cart_has_block' => has_block( 'woocommerce/cart', $cart ),
			'storage'  => cawp_test_storage_state(),
		)
	);
}

/**
 * Removes every order, refund and order row in both storages, the plugin's outbox rows and its Action Scheduler
 * actions, with SQL and without hooks (a delete through WooCommerce would queue voids).
 *
 * @return array<string, int>
 */
function cawp_test_wipe_orders(): array {
	global $wpdb;
	$out   = array();
	$types = "'shop_order','shop_order_refund','shop_order_placehold','shop_subscription'";
	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- test fixture on a throwaway site.
	$out['posts'] = (int) $wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_type IN ({$types})" );
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id NOT IN (SELECT ID FROM {$wpdb->posts})" );
	$wpdb->query( "DELETE FROM {$wpdb->comments} WHERE comment_type = 'order_note'" );
	foreach ( array( 'wc_orders', 'wc_orders_meta', 'wc_order_addresses', 'wc_order_operational_data', 'woocommerce_order_items', 'woocommerce_order_itemmeta', 'wc_order_stats', 'wc_order_product_lookup', 'wc_order_tax_lookup', 'wc_order_coupon_lookup', 'cawp_outbox' ) as $table ) {
		if ( cawp_test_table_exists( $wpdb->prefix . $table ) ) {
			$out[ $table ] = (int) $wpdb->query( "DELETE FROM {$wpdb->prefix}{$table}" );
		}
	}
	// phpcs:enable
	$out['actions'] = cawp_test_unschedule_actions();
	// Queue state that belongs to no row (the order lane's pause after a configuration problem, counters).
	$out['queue_state'] = delete_option( 'cawp_queue' );
	wp_cache_flush();
	return $out;
}

/**
 * Deletes the plugin's Action Scheduler actions.
 *
 * @return int Number removed.
 */
function cawp_test_unschedule_actions(): int {
	if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
		return 0;
	}
	$n = 0;
	foreach ( array( 'pending', 'in-progress', 'complete', 'failed', 'canceled' ) as $status ) {
		$ids = as_get_scheduled_actions(
			array(
				'group'    => CAWP_TEST_AS_GROUP,
				'status'   => $status,
				'per_page' => 500,
			),
			'ids'
		);
		foreach ( $ids as $id ) {
			ActionScheduler::store()->delete_action( (int) $id );
			++$n;
		}
	}
	return $n;
}

/**
 * Whether a table exists.
 *
 * @param string $table Full table name.
 * @return bool
 */
function cawp_test_table_exists( string $table ): bool {
	global $wpdb;
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
}

/**
 * Sets the order storage mode: `posts` (legacy posts tables, no sync), `hpos-sync` (HPOS authoritative with
 * compatibility mode) or `hpos` (HPOS authoritative, no sync). Orders are wiped first, because WooCommerce refuses
 * to switch the authoritative table while orders are out of sync. Read back with cawp_test_storage_state() in a
 * later request: the order data store is chosen when WooCommerce loads.
 *
 * @param string $mode Mode.
 * @return array<string, mixed>
 */
function cawp_test_storage( string $mode ): array {
	if ( ! in_array( $mode, array( 'posts', 'hpos-sync', 'hpos' ), true ) ) {
		return array( 'error' => 'unknown storage mode ' . $mode );
	}
	$wiped = cawp_test_wipe_orders();
	$sync  = wc_get_container()->get( DataSynchronizer::class );
	if ( ! $sync->check_orders_table_exists() ) {
		$sync->create_database_tables();
	}
	$error = '';
	try {
		// Compatibility mode first: turning HPOS off with sync on would copy nothing (no orders), but keep the order.
		update_option( DataSynchronizer::ORDERS_DATA_SYNC_ENABLED_OPTION, 'hpos-sync' === $mode ? 'yes' : 'no' );
		update_option( CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, 'posts' === $mode ? 'no' : 'yes' );
	} catch ( Throwable $e ) {
		$error = $e->getMessage();
	}
	return array(
		'mode'  => $mode,
		'wiped' => $wiped,
		'error' => $error,
		'state' => cawp_test_storage_state(),
	);
}

/**
 * Order storage as WooCommerce reports it in this request.
 *
 * @return array<string, mixed>
 */
function cawp_test_storage_state(): array {
	if ( ! class_exists( OrderUtil::class ) ) {
		return array();
	}
	$hpos = OrderUtil::custom_orders_table_usage_is_enabled();
	$sync = 'yes' === get_option( DataSynchronizer::ORDERS_DATA_SYNC_ENABLED_OPTION );
	return array(
		'hpos'           => $hpos,
		'sync'           => $sync,
		'mode'           => $hpos ? ( $sync ? 'hpos-sync' : 'hpos' ) : ( $sync ? 'posts-sync' : 'posts' ),
		'tables_created' => 'yes' === get_option( DataSynchronizer::ORDERS_TABLE_CREATED ),
		'orders_table'   => OrderUtil::get_table_for_orders(),
		'store_class'    => WC_Data_Store::load( 'order' )->get_current_class_name(),
	);
}

/**
 * Where an order physically lives, read with SQL from both storages.
 *
 * @param int $id Order id.
 * @return array<string, bool>
 */
function cawp_test_order_rows( int $id ): array {
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test fixture.
	$post = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_type FROM {$wpdb->posts} WHERE ID = %d", $id ) );
	$hpos = cawp_test_table_exists( $wpdb->prefix . 'wc_orders' ) && (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}wc_orders WHERE id = %d", $id ) );
	// phpcs:enable
	return array(
		'posts_order'       => 'shop_order' === $post,
		'posts_placeholder' => 'shop_order_placehold' === $post,
		'hpos_row'          => $hpos,
	);
}

/**
 * Every stored meta value of an order in both storages, with SQL, so a check can prove a value never reached
 * order meta whatever the active storage.
 *
 * @param int $id Order id.
 * @return list<array{store: string, key: string, value: string}>
 */
function cawp_test_raw_order_meta( int $id ): array {
	global $wpdb;
	$out = array();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- test fixture.
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d", $id ), ARRAY_A ) as $row ) {
		$out[] = array(
			'store' => 'postmeta',
			'key'   => (string) $row['meta_key'],
			'value' => (string) $row['meta_value'],
		);
	}
	if ( cawp_test_table_exists( $wpdb->prefix . 'wc_orders_meta' ) ) {
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->prefix}wc_orders_meta WHERE order_id = %d", $id ), ARRAY_A ) as $row ) {
			$out[] = array(
				'store' => 'wc_orders_meta',
				'key'   => (string) $row['meta_key'],
				'value' => (string) $row['meta_value'],
			);
		}
	}
	// phpcs:enable
	return $out;
}

/**
 * State of one order for the suites: status, totals, source, refunds, the plugin's protected meta, storage rows,
 * and whether a needle (a session id) appears anywhere in its stored meta.
 *
 * @param int    $id     Order id.
 * @param string $needle Optional text to look for in every meta value.
 * @return array<string, mixed>
 */
function cawp_test_order_state( int $id, string $needle = '' ): array {
	wp_cache_flush();
	$order = wc_get_order( $id );
	if ( ! $order ) {
		return array(
			'exists' => false,
			'rows'   => cawp_test_order_rows( $id ),
		);
	}
	$meta = array();
	foreach ( $order->get_meta_data() as $m ) {
		$d = $m->get_data();
		if ( str_starts_with( (string) $d['key'], '_cawp' ) ) {
			$meta[ $d['key'] ] = $d['value'];
		}
	}
	$raw   = cawp_test_raw_order_meta( $id );
	$found = array();
	if ( '' !== $needle ) {
		foreach ( $raw as $r ) {
			if ( str_contains( $r['value'], $needle ) || str_contains( $r['key'], $needle ) ) {
				$found[] = $r['store'] . ':' . $r['key'];
			}
		}
	}
	$refunds = array();
	foreach ( $order->get_refunds() as $r ) {
		$refunds[] = array(
			'id'     => $r->get_id(),
			'amount' => (float) $r->get_amount(),
		);
	}
	$items = array();
	foreach ( $order->get_items() as $item ) {
		$items[] = array(
			'product_id'   => $item->get_product_id(),
			'variation_id' => $item->get_variation_id(),
			'qty'          => $item->get_quantity(),
			'total'        => (float) $item->get_total(),
		);
	}
	return array(
		'exists'         => true,
		'id'             => $order->get_id(),
		'status'         => $order->get_status(),
		'total'          => (float) $order->get_total(),
		'tax'            => (float) $order->get_total_tax(),
		'shipping'       => (float) $order->get_shipping_total(),
		'discount'       => (float) $order->get_discount_total(),
		'currency'       => $order->get_currency(),
		'created_via'    => $order->get_created_via(),
		'payment_method' => $order->get_payment_method(),
		'customer_id'    => $order->get_customer_id(),
		'coupons'        => $order->get_coupon_codes(),
		'items'          => $items,
		'refunds'        => $refunds,
		'cawp_meta'      => $meta,
		'needle_found'   => $found,
		'rows'           => cawp_test_order_rows( $id ),
		'order_key'      => $order->get_order_key(),
		'received_url'   => $order->get_checkout_order_received_url(),
	);
}

/**
 * Changes an order the way the admin or a gateway would.
 *
 * Actions: `status` (args: status, note), `refund` (args: amount, reason; restocks nothing), `trash`, `untrash`,
 * `delete` (force), `total` (args: total; changes the order total and saves), `currency` (args: currency),
 * `rehook` (fires `woocommerce_order_status_changed` and `woocommerce_update_order` again for the current status,
 * as a second request with the same hooks would), `save` (plain save), `forget_rows` (deletes the order's outbox
 * rows, as the cleanup does with a row skipped after 7 days held and 30 days old).
 *
 * @param int                  $id     Order id.
 * @param string               $action Action.
 * @param array<string, mixed> $args   Arguments.
 * @return array<string, mixed>
 */
function cawp_test_order_action( int $id, string $action, array $args ): array {
	$order = wc_get_order( $id );
	if ( ! $order ) {
		return array( 'error' => 'no order ' . $id );
	}
	$out = array( 'action' => $action );
	switch ( $action ) {
		case 'status':
			$order->update_status( (string) ( $args['status'] ?? 'processing' ), (string) ( $args['note'] ?? 'Test status change.' ) );
			break;
		case 'refund':
			$refund = wc_create_refund(
				array(
					'order_id' => $id,
					'amount'   => (string) ( $args['amount'] ?? '1.00' ),
					'reason'   => (string) ( $args['reason'] ?? 'Test refund' ),
				)
			);
			if ( is_wp_error( $refund ) ) {
				return array( 'error' => $refund->get_error_message() );
			}
			$out['refund_id'] = $refund->get_id();
			break;
		case 'trash':
			$out['ok'] = (bool) $order->delete( false );
			break;
		case 'untrash':
			$out['ok'] = (bool) $order->untrash();
			break;
		case 'delete':
			$out['ok'] = (bool) $order->delete( true );
			break;
		case 'total':
			$order->set_total( (string) ( $args['total'] ?? '1.00' ) );
			$order->save();
			break;
		case 'currency':
			$order->set_currency( (string) ( $args['currency'] ?? 'EUR' ) );
			$order->save();
			break;
		case 'rehook':
			$status = $order->get_status();
			do_action( 'woocommerce_order_status_changed', $id, $status, $status, $order );
			do_action( 'woocommerce_update_order', $id, $order );
			break;
		case 'save':
			$order->save();
			break;
		case 'forget_rows':
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
			$out['deleted'] = (int) $wpdb->delete( $wpdb->prefix . 'cawp_outbox', array( 'order_id' => $id ) );
			break;
		default:
			return array( 'error' => 'unknown action ' . $action );
	}
	$out['state'] = cawp_test_order_state( $id );
	return $out;
}

/**
 * Creates an order outside the checkout (admin, REST, import, renewal, or a checkout order built in process).
 *
 * Arguments: `created_via` (default `admin`), `status` (default `processing`), `lines` (list of [product key or
 * id, qty]), `customer_id`, `currency`, `payment_method` (default `cod`), `renewal_of` (subscription id: stub
 * renewal meta `_subscription_renewal`), `subscription_type` (`parent`, `switch`, `resubscribe`), `zero` (true: all
 * lines free), `parent_id` (the order a stand-in subscription was bought with, read through `get_parent_id()` as on a
 * WooCommerce Subscriptions subscription).
 *
 * @param array<string, mixed> $args Arguments.
 * @return array<string, mixed>
 */
function cawp_test_create_order( array $args ): array {
	$store = cawp_test_store();
	if ( is_string( $args['customer_login'] ?? null ) ) {
		$user                = get_user_by( 'login', $args['customer_login'] );
		$args['customer_id'] = $user ? $user->ID : 0;
	}
	$order = wc_create_order(
		array(
			'customer_id' => (int) ( $args['customer_id'] ?? 0 ),
			'created_via' => (string) ( $args['created_via'] ?? 'admin' ),
		)
	);
	if ( is_wp_error( $order ) ) {
		return array( 'error' => $order->get_error_message() );
	}
	$lines = is_array( $args['lines'] ?? null ) ? $args['lines'] : array( array( 'mug', 1 ) );
	foreach ( $lines as $line ) {
		$pid     = is_numeric( $line[0] ) ? (int) $line[0] : (int) ( $store['products'][ $line[0] ] ?? 0 );
		$product = wc_get_product( $pid );
		if ( ! $product ) {
			return array( 'error' => 'unknown product ' . wp_json_encode( $line ) );
		}
		$extra = true === ( $args['zero'] ?? false ) ? array(
			'subtotal' => 0,
			'total'    => 0,
		) : array();
		$order->add_product( $product, (int) ( $line[1] ?? 1 ), $extra );
	}
	$order->set_address(
		array(
			'first_name' => 'Test',
			'last_name'  => 'Buyer',
			'email'      => 'buyer@example.com',
			'address_1'  => '1 Example Street',
			'city'       => 'Example City',
			'state'      => 'CA',
			'postcode'   => '90001',
			'country'    => 'US',
		),
		'billing'
	);
	$order->set_payment_method( (string) ( $args['payment_method'] ?? 'cod' ) );
	if ( is_string( $args['currency'] ?? null ) ) {
		$order->set_currency( $args['currency'] );
	}
	if ( isset( $args['parent_id'] ) ) {
		$order->set_parent_id( (int) $args['parent_id'] );
	}
	if ( isset( $args['renewal_of'] ) ) {
		$order->update_meta_data( '_subscription_renewal', (string) $args['renewal_of'] );
	}
	if ( is_string( $args['subscription_type'] ?? null ) ) {
		$order->update_meta_data( '_cawp_test_subscription_type', $args['subscription_type'] );
	}
	$order->calculate_totals( true );
	$order->save();
	$order->update_status( (string) ( $args['status'] ?? 'processing' ), 'Test order.' );
	return array(
		'id'    => $order->get_id(),
		'state' => cawp_test_order_state( $order->get_id() ),
	);
}

/**
 * Pending and finished actions of the plugin's group.
 *
 * @return list<array<string, mixed>>
 */
function cawp_test_actions(): array {
	if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
		return array();
	}
	$out = array();
	foreach ( array( 'pending', 'in-progress', 'complete', 'failed' ) as $status ) {
		foreach ( as_get_scheduled_actions(
			array(
				'group'    => CAWP_TEST_AS_GROUP,
				'status'   => $status,
				'per_page' => 100,
				'orderby'  => 'date',
				'order'    => 'ASC',
			)
		) as $id => $action ) {
			$date  = $action->get_schedule() instanceof ActionScheduler_Schedule ? $action->get_schedule()->get_date() : null;
			$out[] = array(
				'id'     => (int) $id,
				'hook'   => $action->get_hook(),
				'status' => $status,
				'at'     => $date ? $date->getTimestamp() : null,
				'in'     => $date ? $date->getTimestamp() - time() : null,
			);
		}
	}
	return $out;
}

/**
 * Runs the plugin's queue the way Action Scheduler would: every due `cawp_flush` action, repeated while new due
 * actions appear, at most `max` rounds. With `force` it also runs actions scheduled for later (after a backoff the
 * suites move the rows due with cawp_test_queue_due()).
 *
 * @param bool $force Run actions that are not due yet.
 * @param int  $max   Rounds.
 * @return array<string, mixed>
 */
function cawp_test_run_queue( bool $force = false, int $max = 5 ): array {
	if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
		return array( 'error' => 'Action Scheduler missing' );
	}
	$ran    = 0;
	$errors = array();
	for ( $round = 0; $round < $max; $round++ ) {
		$query = array(
			'hook'     => CAWP_TEST_FLUSH_HOOK,
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 10,
		);
		if ( ! $force ) {
			$query['date']         = gmdate( 'Y-m-d H:i:s', time() + 1 );
			$query['date_compare'] = '<=';
		}
		$ids = as_get_scheduled_actions( $query, 'ids' );
		if ( array() === $ids ) {
			break;
		}
		foreach ( $ids as $id ) {
			try {
				ActionScheduler::runner()->process_action( (int) $id, 'cawp-test' );
				++$ran;
			} catch ( Throwable $e ) {
				$errors[] = get_class( $e ) . ': ' . $e->getMessage();
			}
		}
	}
	return array(
		'ran'     => $ran,
		'errors'  => $errors,
		'actions' => cawp_test_actions(),
		'outbox'  => cawp_test_outbox(),
	);
}

/**
 * Rows of the plugin's outbox table, or null while the table does not exist.
 *
 * @return list<array<string, mixed>>|null
 */
function cawp_test_outbox(): ?array {
	global $wpdb;
	$table = $wpdb->prefix . 'cawp_outbox';
	if ( ! cawp_test_table_exists( $table ) ) {
		return null;
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- test fixture.
	return (array) $wpdb->get_results( "SELECT * FROM {$table} ORDER BY 1", ARRAY_A );
}

/**
 * Dedupe layer 2 on its own: copies an outbox row without its id and tries to insert it again. With the unique key
 * on (order, operation, reference) the database refuses the copy; the reconciler's own checks are not involved.
 *
 * @param int $order_id Order whose first row is copied.
 * @return array<string, mixed>
 */
function cawp_test_outbox_duplicate( int $order_id ): array {
	global $wpdb;
	$table = $wpdb->prefix . 'cawp_outbox';
	if ( ! cawp_test_table_exists( $table ) ) {
		return array( 'table' => false );
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- test fixture.
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE order_id = %d ORDER BY 1 LIMIT 1", $order_id ), ARRAY_A );
	if ( ! $row ) {
		return array( 'table' => true, 'row' => false );
	}
	unset( $row['id'] );
	$suppress = $wpdb->suppress_errors( true );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture.
	$inserted = $wpdb->insert( $table, $row );
	$wpdb->suppress_errors( $suppress );
	if ( $inserted ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test fixture: the copy must not be sent by a later check.
		$wpdb->delete( $table, array( 'id' => (int) $wpdb->insert_id ) );
	}
	return array(
		'table'    => true,
		'row'      => true,
		'inserted' => (bool) $inserted,
		'error'    => (string) $wpdb->last_error,
	);
}

/**
 * Moves every waiting outbox row and pending flush action to now, so a test does not wait out a backoff of
 * minutes. Columns are found by name (`next...`), so this survives a rename inside the order lane; the format of
 * the stored value (Unix time or SQL date) is kept.
 *
 * @return array<string, mixed>
 */
function cawp_test_queue_due(): array {
	global $wpdb;
	$table = $wpdb->prefix . 'cawp_outbox';
	$moved = array();
	if ( cawp_test_table_exists( $table ) ) {
		$rows = cawp_test_outbox() ?? array();
		$cols = array_keys( $rows[0] ?? array() );
		foreach ( $cols as $col ) {
			if ( ! preg_match( '/^next|_next|next_/', (string) $col ) || ! preg_match( '/^[a-z0-9_]+$/', (string) $col ) ) {
				continue;
			}
			$sample = '';
			foreach ( $rows as $r ) {
				if ( null !== $r[ $col ] && '' !== $r[ $col ] ) {
					$sample = (string) $r[ $col ];
					break;
				}
			}
			$value = ctype_digit( $sample ) ? (string) ( time() - 1 ) : gmdate( 'Y-m-d H:i:s', time() - 1 );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- column name checked above.
			$moved[ $col ] = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$col} = %s WHERE {$col} IS NOT NULL", $value ) );
		}
	}
	return array( 'moved' => $moved );
}

/**
 * Stubs of the WooCommerce Subscriptions functions the plugin detects with `function_exists`. Renewal orders carry
 * `_subscription_renewal` as in the extension; parent, switch and resubscribe orders carry the test meta
 * `_cawp_test_subscription_type`. Defined only while the option `cawp_test_subs_stubs` is on.
 */
function cawp_test_define_subscription_stubs(): void {
	if ( function_exists( 'wcs_order_contains_renewal' ) ) {
		return;
	}
	/**
	 * Stub of the extension function.
	 *
	 * @param mixed $order Order or id.
	 * @return bool
	 */
	function wcs_order_contains_renewal( $order ): bool {
		$order = is_object( $order ) ? $order : wc_get_order( $order );
		return $order instanceof WC_Order && '' !== (string) $order->get_meta( '_subscription_renewal' );
	}
	/**
	 * Stub of the extension function.
	 *
	 * @param mixed        $order Order or id.
	 * @param string|array $type  Types.
	 * @return bool
	 */
	function wcs_order_contains_subscription( $order, $type = array( 'parent', 'resubscribe', 'switch' ) ): bool {
		$order = is_object( $order ) ? $order : wc_get_order( $order );
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		$types = (array) $type;
		if ( in_array( 'any', $types, true ) ) {
			$types = array( 'parent', 'resubscribe', 'switch', 'renewal' );
		}
		$own = (string) $order->get_meta( '_cawp_test_subscription_type' );
		if ( '' !== $own && in_array( $own, $types, true ) ) {
			return true;
		}
		return in_array( 'renewal', $types, true ) && wcs_order_contains_renewal( $order );
	}
	/**
	 * Stub of the extension function.
	 *
	 * @param mixed $order Order or id.
	 * @return bool
	 */
	function wcs_order_contains_switch( $order ): bool {
		return wcs_order_contains_subscription( $order, 'switch' );
	}
	/**
	 * Stub of the extension function.
	 *
	 * @param mixed $order Order or id.
	 * @return bool
	 */
	function wcs_order_contains_resubscribe( $order ): bool {
		return wcs_order_contains_subscription( $order, 'resubscribe' );
	}
	/**
	 * Stub of the extension function.
	 *
	 * @param mixed $object Object.
	 * @return bool
	 */
	function wcs_is_subscription( $object ): bool {
		return false;
	}
}

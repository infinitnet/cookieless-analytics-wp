<?php
/**
 * Shop on the running WordPress and WooCommerce.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

/**
 * Reads only what is already loaded where possible: the cart from `WC()->cart`, list ids from the main query's
 * posts (no extra product query on a shop page), categories through the term cache.
 */
final class WcShop implements Shop {

	/**
	 * Store of the session object last seen, so callers get the same SessionStore for one session.
	 *
	 * @var TransientStore|null
	 */
	private ?TransientStore $session = null;

	/**
	 * The visitor's record next to the WooCommerce session.
	 *
	 * @return SessionStore|null
	 */
	public function session(): ?SessionStore {
		$wc = function_exists( 'WC' ) ? WC() : null;
		if ( ! is_object( $wc ) || ! isset( $wc->session ) || ! is_object( $wc->session ) ) {
			return null;
		}
		if ( null === $this->session || ! $this->session->wraps( $wc->session ) ) {
			$this->session = new TransientStore( $wc->session );
		}
		return $this->session;
	}

	/**
	 * The current cart.
	 *
	 * @return CartSnapshot|null
	 */
	public function cart(): ?CartSnapshot {
		$cart = $this->wc_cart();
		return null === $cart ? null : CartSnapshot::from_cart( $cart );
	}

	/**
	 * The cart total.
	 *
	 * @return float
	 */
	public function cart_value(): float {
		$cart = $this->wc_cart();
		if ( null === $cart || ! method_exists( $cart, 'get_total' ) ) {
			return 0.0;
		}
		$total = $cart->get_total( 'edit' );
		return is_numeric( $total ) ? (float) $total : 0.0;
	}

	/**
	 * What the current page shows.
	 *
	 * @return PageContext
	 */
	public function page(): PageContext {
		if ( function_exists( 'is_product' ) && is_product() ) {
			return new PageContext( PageContext::PRODUCT, (int) get_queried_object_id() );
		}
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return new PageContext( PageContext::CART );
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() && ! $this->order_endpoint() ) {
			return new PageContext( PageContext::CHECKOUT );
		}
		$post_type = get_query_var( 'post_type' );
		$searching = is_search() && ( 'product' === $post_type || ( is_array( $post_type ) && array( 'product' ) === array_values( $post_type ) ) );
		if ( $searching ) {
			return $this->list_page( PageContext::LIST_SEARCH, '' );
		}
		if ( function_exists( 'is_shop' ) && is_shop() ) {
			return $this->list_page( PageContext::LIST_SHOP, '' );
		}
		if ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				list( $kind, $id ) = self::term_list( $term->taxonomy, $term->slug );
				return $this->list_page( $kind, $id );
			}
		}
		return new PageContext();
	}

	/**
	 * List kind and list id of a product taxonomy term.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $slug     Term slug.
	 * @return array{0: string, 1: string}
	 */
	public static function term_list( string $taxonomy, string $slug ): array {
		switch ( $taxonomy ) {
			case 'product_cat':
				return array( PageContext::LIST_CATEGORY, $slug );
			case 'product_tag':
				return array( PageContext::LIST_TAG, $slug );
			case 'product_brand':
				return array( PageContext::LIST_BRAND, $slug );
		}
		if ( str_starts_with( $taxonomy, 'pa_' ) ) {
			return array( PageContext::LIST_ATTRIBUTE, substr( $taxonomy, 3 ) . ':' . $slug );
		}
		return array( PageContext::LIST_TAXONOMY, $taxonomy . ':' . $slug );
	}

	/**
	 * Whether the request is a visitor's front end, AJAX or Store API request.
	 *
	 * @return bool
	 */
	public function request_allowed(): bool {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) ) ) {
			return false;
		}
		$wc   = function_exists( 'WC' ) ? WC() : null;
		$rest = is_object( $wc ) && method_exists( $wc, 'is_rest_api_request' ) ? true === (bool) $wc->is_rest_api_request() : wp_is_serving_rest_request();
		if ( $rest ) {
			return is_object( $wc ) && method_exists( $wc, 'is_store_api_request' ) && true === (bool) $wc->is_store_api_request();
		}
		return ! is_admin() || wp_doing_ajax();
	}

	/**
	 * Whether the browser runs this response as a page. `X-Requested-With: XMLHttpRequest` (jQuery AJAX) or a
	 * `Sec-Fetch-Dest` other than a document or a frame means a script fetched it.
	 *
	 * @return bool
	 */
	public function renders_document(): bool {
		return self::is_document_request( $_SERVER ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- two header values, each only compared with fixed strings.
	}

	/**
	 * The rule of renders_document() on plain request headers.
	 *
	 * @param array<string, mixed> $server Request headers in `$_SERVER` form.
	 * @return bool
	 */
	public static function is_document_request( array $server ): bool {
		$with = strtolower( trim( is_string( $server['HTTP_X_REQUESTED_WITH'] ?? null ) ? $server['HTTP_X_REQUESTED_WITH'] : '' ) );
		if ( 'xmlhttprequest' === $with ) {
			return false;
		}
		$dest = strtolower( trim( is_string( $server['HTTP_SEC_FETCH_DEST'] ?? null ) ? $server['HTTP_SEC_FETCH_DEST'] : '' ) );
		return in_array( $dest, array( '', 'document', 'iframe', 'frame' ), true );
	}

	/**
	 * Roles of the current user.
	 *
	 * @return list<string>
	 */
	public function roles(): array {
		if ( ! is_user_logged_in() ) {
			return array();
		}
		$roles = array_values( array_map( 'strval', (array) wp_get_current_user()->roles ) );
		if ( is_multisite() && is_super_admin() ) {
			$roles[] = 'administrator';
		}
		return $roles;
	}

	/**
	 * Sends the no-cache headers and defines the page cache constants.
	 *
	 * @return bool
	 */
	public function nocache(): bool {
		if ( headers_sent() ) {
			return false;
		}
		if ( function_exists( 'wc_nocache_headers' ) ) {
			wc_nocache_headers();
		} else {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page caches read.
			}
			nocache_headers();
		}
		return true;
	}

	/**
	 * URL of the sync endpoint.
	 *
	 * @return string
	 */
	public function sync_url(): string {
		$nonce = wp_create_nonce( SyncEndpoint::ACTION );
		if ( class_exists( 'WC_AJAX' ) ) {
			return (string) add_query_arg( SyncEndpoint::NONCE_FIELD, $nonce, \WC_AJAX::get_endpoint( SyncEndpoint::ACTION ) );
		}
		return (string) add_query_arg(
			array(
				'wc-ajax'                 => SyncEndpoint::ACTION,
				SyncEndpoint::NONCE_FIELD => $nonce,
			),
			home_url( '/', 'relative' )
		);
	}

	/**
	 * A product.
	 *
	 * @param int $id Product id.
	 * @return object|null
	 */
	public function product( int $id ): ?object {
		if ( $id < 1 || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$product = wc_get_product( $id );
		return is_object( $product ) ? $product : null;
	}

	/**
	 * The price shown to the shopper.
	 *
	 * @param object $product Product.
	 * @return float
	 */
	public function price( object $product ): float {
		if ( $product instanceof \WC_Product && function_exists( 'wc_get_price_to_display' ) ) {
			return (float) wc_get_price_to_display( $product );
		}
		return 0.0;
	}

	/**
	 * Name of the product's first category.
	 *
	 * @param int $product_id Product id.
	 * @return string
	 */
	public function category( int $product_id ): string {
		if ( $product_id < 1 ) {
			return '';
		}
		$terms = get_the_terms( $product_id, 'product_cat' );
		if ( ! is_array( $terms ) || array() === $terms ) {
			return '';
		}
		$term = reset( $terms );
		return $term instanceof \WP_Term ? ProductData::plain( $term->name ) : '';
	}

	/**
	 * The shop currency.
	 *
	 * @return string
	 */
	public function currency(): string {
		return function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
	}

	/**
	 * Discount type of a coupon.
	 *
	 * @param string $code Coupon code.
	 * @return string
	 */
	public function coupon_type( string $code ): string {
		if ( '' === $code || ! class_exists( 'WC_Coupon' ) ) {
			return '';
		}
		$coupon = new \WC_Coupon( $code );
		return $coupon->get_id() > 0 ? (string) $coupon->get_discount_type() : '';
	}

	/**
	 * The cart object of this request.
	 *
	 * @return object|null
	 */
	private function wc_cart(): ?object {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		$wc = WC();
		return is_object( $wc ) && isset( $wc->cart ) && is_object( $wc->cart ) ? $wc->cart : null;
	}

	/**
	 * Whether the page is the order received or order pay endpoint of the checkout.
	 *
	 * @return bool
	 */
	private function order_endpoint(): bool {
		return function_exists( 'is_wc_endpoint_url' ) && ( is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) );
	}

	/**
	 * A list page from the main query.
	 *
	 * @param string $kind List kind.
	 * @param string $id   List id.
	 * @return PageContext
	 */
	private function list_page( string $kind, string $id ): PageContext {
		$query = $GLOBALS['wp_the_query'] ?? null;
		$ids   = array();
		if ( $query instanceof \WP_Query && is_array( $query->posts ) ) {
			foreach ( $query->posts as $post ) {
				if ( $post instanceof \WP_Post && 'product' === $post->post_type ) {
					$ids[] = (int) $post->ID;
				}
			}
		}
		return new PageContext( PageContext::LIST, 0, $kind, $id, $ids, (int) get_query_var( 'paged' ) );
	}
}

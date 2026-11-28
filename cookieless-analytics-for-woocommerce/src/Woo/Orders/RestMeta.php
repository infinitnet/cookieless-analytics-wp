<?php
/**
 * Keeps the reported state out of WooCommerce REST answers.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Orders;

/**
 * The order meta `_cawp_reported` (`ReportedState::META_KEY`) holds the order reference with its keyed suffix, the
 * reported value and the reported refund ids; `_cawp_objected` (`ReportedState::OBJECTED_KEY`) marks an order whose
 * shopper objected. WordPress treats a key with a leading underscore as protected meta, but the WooCommerce REST API
 * returns every order meta key its data store does not use internally, and order webhooks send the same answer.
 * This filter removes both keys from the `meta_data` of an order answer (filters
 * `woocommerce_rest_prepare_shop_order_object` and, for the version 1 API, `woocommerce_rest_prepare_shop_order`).
 */
final class RestMeta {

	/**
	 * Filter callback: the response without the plugin's meta.
	 *
	 * @param mixed $response `WP_REST_Response`.
	 * @return mixed
	 */
	public static function hide( mixed $response ): mixed {
		if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) || ! method_exists( $response, 'set_data' ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || ! isset( $data['meta_data'] ) || ! is_array( $data['meta_data'] ) ) {
			return $response;
		}
		$data['meta_data'] = array_values( array_filter( $data['meta_data'], static fn( mixed $meta ): bool => ! in_array( self::key( $meta ), ReportedState::META_KEYS, true ) ) );
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Key of one meta entry: a `WC_Meta_Data` object or an array.
	 *
	 * @param mixed $meta Entry.
	 * @return string
	 */
	private static function key( mixed $meta ): string {
		if ( is_array( $meta ) ) {
			return (string) ( $meta['key'] ?? '' );
		}
		if ( is_object( $meta ) && method_exists( $meta, 'get_data' ) ) {
			$data = $meta->get_data();
			return is_array( $data ) ? (string) ( $data['key'] ?? '' ) : '';
		}
		if ( is_object( $meta ) ) {
			return isset( $meta->key ) ? (string) $meta->key : '';
		}
		return '';
	}
}

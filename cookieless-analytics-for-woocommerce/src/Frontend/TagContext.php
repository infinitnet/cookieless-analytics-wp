<?php
/**
 * Facts about the current request that decide whether the page gets the script tag.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Frontend;

/**
 * Plain values, so the exclusion rules run without WordPress. from_wordpress() reads them from the running request.
 */
final class TagContext {

	/** WooCommerce endpoints whose address holds an order id. */
	public const ORDER_ENDPOINTS = array( 'order-received', 'order-pay', 'view-order' );

	/**
	 * Request kinds that never get the tag, by name: `admin`, `feed`, `rest`, `preview`, `customizer`, `embed`.
	 *
	 * @var list<string>
	 */
	public readonly array $kinds;

	/**
	 * Whether the page address holds an order id (order received, order pay, view order).
	 *
	 * @var bool
	 */
	public readonly bool $order_page;

	/**
	 * Roles of the current user; empty for a visitor.
	 *
	 * @var list<string>
	 */
	public readonly array $roles;

	/**
	 * Constructor.
	 *
	 * @param string[] $kinds      Request kinds that never get the tag.
	 * @param bool     $order_page Whether the address holds an order id.
	 * @param string[] $roles      Roles of the current user.
	 */
	public function __construct( array $kinds = array(), bool $order_page = false, array $roles = array() ) {
		$this->kinds      = array_values( array_filter( $kinds, 'is_string' ) );
		$this->order_page = $order_page;
		$this->roles      = array_values( array_filter( $roles, 'is_string' ) );
	}

	/**
	 * Reads the current request. Call it after the main query ran (`wp` or later).
	 *
	 * @return self
	 */
	public static function from_wordpress(): self {
		$kinds = array();
		$tests = array(
			'admin'      => static fn(): bool => is_admin(),
			'feed'       => static fn(): bool => is_feed(),
			'rest'       => static fn(): bool => function_exists( 'wp_is_serving_rest_request' ) ? wp_is_serving_rest_request() : ( defined( 'REST_REQUEST' ) && REST_REQUEST ),
			'preview'    => static fn(): bool => is_preview(),
			'customizer' => static fn(): bool => is_customize_preview(),
			'embed'      => static fn(): bool => is_embed(),
		);
		foreach ( $tests as $kind => $test ) {
			if ( $test() ) {
				$kinds[] = $kind;
			}
		}

		$order_page = false;
		if ( function_exists( 'is_wc_endpoint_url' ) ) {
			foreach ( self::ORDER_ENDPOINTS as $endpoint ) {
				if ( is_wc_endpoint_url( $endpoint ) ) {
					$order_page = true;
					break;
				}
			}
		}

		$roles = array();
		if ( is_user_logged_in() ) {
			$roles = array_values( array_map( 'strval', (array) wp_get_current_user()->roles ) );
			// A network admin often has no role on the site itself but must not be counted like a visitor.
			if ( is_multisite() && is_super_admin() ) {
				$roles[] = 'administrator';
			}
		}

		return new self( $kinds, $order_page, $roles );
	}
}

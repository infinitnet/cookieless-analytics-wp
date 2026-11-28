<?php
/**
 * Whether the current page gets the script tag and the footer queue.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Frontend;

/**
 * The exclusion rules of the plan (4.1) on plain values. The result is a reason code: empty means the tag is
 * printed. Checks run in a fixed order and the first hit wins:
 *
 * 1. `not_configured`: no engine origin, client site key or valid discovery answer.
 * 2. `context`: admin, feed, REST, preview, customizer or embed request.
 * 3. `order_page`: the address holds an order id and the setting to skip such pages is on.
 * 4. `role`: the current user has an excluded role.
 * 5. `filter`: the filter `cawp_print_tag` returned false. It is only asked when 1 to 4 passed.
 * 6. `print_off`: "Print the script tag" is off. A consent tool adds the tag then, so the footer queue is still
 *    printed for this viewer and its events are replayed when that tool loads the script.
 */
final class Exclusions {

	public const PRINT          = '';
	public const NOT_CONFIGURED = 'not_configured';
	public const CONTEXT        = 'context';
	public const ORDER_PAGE     = 'order_page';
	public const ROLE           = 'role';
	public const FILTER         = 'filter';
	public const PRINT_OFF      = 'print_off';

	/**
	 * Decides for one request.
	 *
	 * @param bool                 $configured Whether the plugin is configured (`Options::is_configured()`).
	 * @param array<string, mixed> $settings   Settings (`Options::all()`); reads `print_tag`, `skip_order_pages`, `excluded_roles`.
	 * @param TagContext           $context    The request.
	 * @param callable(): bool     $filter     Returns the value of the filter `cawp_print_tag`.
	 * @return string One of the constants.
	 */
	public static function reason( bool $configured, array $settings, TagContext $context, callable $filter ): string {
		if ( ! $configured ) {
			return self::NOT_CONFIGURED;
		}
		if ( array() !== $context->kinds ) {
			return self::CONTEXT;
		}
		if ( $context->order_page && false !== ( $settings['skip_order_pages'] ?? true ) ) {
			return self::ORDER_PAGE;
		}
		$excluded = is_array( $settings['excluded_roles'] ?? null ) ? $settings['excluded_roles'] : array();
		if ( array() !== array_intersect( $context->roles, $excluded ) ) {
			return self::ROLE;
		}
		if ( true !== $filter() ) {
			return self::FILTER;
		}
		if ( false === ( $settings['print_tag'] ?? true ) ) {
			return self::PRINT_OFF;
		}
		return self::PRINT;
	}

	/**
	 * Whether the plugin prints the script tag for this reason.
	 *
	 * @param string $reason Result of reason().
	 * @return bool
	 */
	public static function prints_tag( string $reason ): bool {
		return self::PRINT === $reason;
	}

	/**
	 * Whether the footer queue is printed for this reason: when the plugin prints the tag, and when a consent tool
	 * adds it instead.
	 *
	 * @param string $reason Result of reason().
	 * @return bool
	 */
	public static function prints_queue( string $reason ): bool {
		return self::PRINT === $reason || self::PRINT_OFF === $reason;
	}
}

<?php
/**
 * What the current page shows, as plain values.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Woo\Page;

/**
 * Built by Shop::page() from the query, never from template hooks, so block and classic themes give the same
 * result.
 */
final class PageContext {

	public const NONE     = '';
	public const PRODUCT  = 'product';
	public const LIST     = 'list';
	public const CART     = 'cart';
	public const CHECKOUT = 'checkout';

	/** List kinds. */
	public const LIST_SHOP      = 'shop';
	public const LIST_CATEGORY  = 'category';
	public const LIST_TAG       = 'tag';
	public const LIST_ATTRIBUTE = 'attribute';
	public const LIST_BRAND     = 'brand';
	public const LIST_TAXONOMY  = 'taxonomy';
	public const LIST_SEARCH    = 'search';

	/**
	 * Page kind, one of NONE, PRODUCT, LIST, CART, CHECKOUT.
	 *
	 * @var string
	 */
	public readonly string $kind;

	/**
	 * Product id of a product page.
	 *
	 * @var int
	 */
	public readonly int $product_id;

	/**
	 * List kind of a list page, one of the LIST_* constants.
	 *
	 * @var string
	 */
	public readonly string $list;

	/**
	 * Term slug of a taxonomy list (for an attribute `<attribute>:<slug>`), empty otherwise.
	 *
	 * @var string
	 */
	public readonly string $list_id;

	/**
	 * Product ids of a list page in display order.
	 *
	 * @var list<int>
	 */
	public readonly array $ids;

	/**
	 * Page number of a list.
	 *
	 * @var int
	 */
	public readonly int $page;

	/**
	 * Constructor.
	 *
	 * @param string $kind       Page kind.
	 * @param int    $product_id Product id of a product page.
	 * @param string $list_kind  List kind.
	 * @param string $list_id    Term slug.
	 * @param int[]  $ids        Product ids of a list page.
	 * @param int    $page       Page number.
	 */
	public function __construct( string $kind = self::NONE, int $product_id = 0, string $list_kind = '', string $list_id = '', array $ids = array(), int $page = 1 ) {
		$this->kind       = in_array( $kind, array( self::PRODUCT, self::LIST, self::CART, self::CHECKOUT ), true ) ? $kind : self::NONE;
		$this->product_id = max( 0, $product_id );
		$this->list       = $list_kind;
		$this->list_id    = $list_id;
		$this->ids        = array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
		$this->page       = max( 1, $page );
	}

	/**
	 * Whether the page shows the visitor's own cart, so its events carry visitor data.
	 *
	 * @return bool
	 */
	public function is_private(): bool {
		return self::CART === $this->kind || self::CHECKOUT === $this->kind;
	}
}

<?php
/**
 * What the settings page shows and how a submitted tab is saved.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Admin;

use Infinitnet\CookielessAnalyticsWP\Support\Options;

/**
 * Maps the settings of `Support\Options::schema()` to tabs and controls, and turns one submitted tab into stored
 * settings and secrets.
 *
 * The page offers only what the engine exposes to a client site (origin, client site key, site id, API key, tag
 * source and proxy secret) and the plugin's own behavior (exclusions, store event groups, uninstall). Settings that
 * the engine bakes into its served script (outbound links, downloads, forms, screen width, link rules, privacy
 * signals) have no control here.
 *
 * Secrets travel in the same form array under their own keys (`api_key_new`, `api_key_clear`, `proxy_secret_new`,
 * `proxy_secret_clear`). They are taken out before the settings are cleaned, stored encrypted through Options and
 * never written into the settings array. Their inputs are always rendered empty.
 */
final class SettingsSchema {

	/** Settings API option group, also the value of `option_page`. */
	public const GROUP = 'cawp';

	/** Menu slug of the page under Settings. */
	public const PAGE = 'cawp';

	/** Capability for the page, the form and the buttons. */
	public const CAPABILITY = 'manage_options';

	public const TAB_CONNECTION = 'connection';
	public const TAB_SCRIPT     = 'script';
	public const TAB_STORE      = 'store';
	public const TAB_PRIVACY    = 'privacy';
	public const TAB_STATUS     = 'status';

	public const TABS = array( self::TAB_CONNECTION, self::TAB_SCRIPT, self::TAB_STORE, self::TAB_PRIVACY, self::TAB_STATUS );

	public const API_KEY_NEW        = 'api_key_new';
	public const API_KEY_CLEAR      = 'api_key_clear';
	public const PROXY_SECRET_NEW   = 'proxy_secret_new';
	public const PROXY_SECRET_CLEAR = 'proxy_secret_clear';

	/** Form keys that carry secrets or secret actions; never stored in the settings array. */
	public const SECRET_KEYS = array( self::API_KEY_NEW, self::API_KEY_CLEAR, self::PROXY_SECRET_NEW, self::PROXY_SECRET_CLEAR );

	/**
	 * Controls in page order. `secret` rows are not settings: they show where the secret comes from and offer an
	 * empty input to replace it.
	 */
	public const FIELDS = array(
		'engine_url'           => array(
			'tab'     => self::TAB_CONNECTION,
			'control' => 'url',
		),
		'site_key'             => array(
			'tab'     => self::TAB_CONNECTION,
			'control' => 'text',
		),
		'site_id'              => array(
			'tab'     => self::TAB_CONNECTION,
			'control' => 'text',
		),
		'api_key'              => array(
			'tab'     => self::TAB_CONNECTION,
			'control' => 'secret',
		),
		'print_tag'            => array(
			'tab'     => self::TAB_SCRIPT,
			'control' => 'checkbox',
		),
		'tag_source'           => array(
			'tab'     => self::TAB_SCRIPT,
			'control' => 'radio',
		),
		'proxy_secret'         => array(
			'tab'     => self::TAB_SCRIPT,
			'control' => 'secret',
		),
		'proxy_ip_header'      => array(
			'tab'     => self::TAB_SCRIPT,
			'control' => 'header',
		),
		'proxy_trusted_ranges' => array(
			'tab'     => self::TAB_SCRIPT,
			'control' => 'cidrs',
		),
		'proxy_country_header' => array(
			'tab'     => self::TAB_SCRIPT,
			'control' => 'header',
		),
		'excluded_roles'       => array(
			'tab'     => self::TAB_SCRIPT,
			'control' => 'roles',
		),
		'skip_order_pages'     => array(
			'tab'     => self::TAB_SCRIPT,
			'control' => 'checkbox',
		),
		'optout_label_off'     => array(
			'tab'     => self::TAB_SCRIPT,
			'control' => 'label',
		),
		'optout_label_on'      => array(
			'tab'     => self::TAB_SCRIPT,
			'control' => 'label',
		),
		'send_views'           => array(
			'tab'     => self::TAB_STORE,
			'control' => 'checkbox',
		),
		'send_cart'            => array(
			'tab'     => self::TAB_STORE,
			'control' => 'checkbox',
		),
		'send_checkout'        => array(
			'tab'     => self::TAB_STORE,
			'control' => 'checkbox',
		),
		'send_orders'          => array(
			'tab'     => self::TAB_STORE,
			'control' => 'checkbox',
		),
		'line_items'           => array(
			'tab'     => self::TAB_STORE,
			'control' => 'checkbox',
		),
		'coupon_codes'         => array(
			'tab'     => self::TAB_STORE,
			'control' => 'checkbox',
		),
		'extra_statuses'       => array(
			'tab'     => self::TAB_STORE,
			'control' => 'slugs',
		),
		'external_orders'      => array(
			'tab'     => self::TAB_STORE,
			'control' => 'checkbox',
		),
		'skip_objected'        => array(
			'tab'     => self::TAB_STORE,
			'control' => 'checkbox',
		),
		'remove_data'          => array(
			'tab'     => self::TAB_PRIVACY,
			'control' => 'checkbox',
		),
		'debug_log'            => array(
			'tab'     => self::TAB_STATUS,
			'control' => 'checkbox',
		),
	);

	/**
	 * Settings of Options::schema() without a control on this page. Empty: every setting has a control, the proxy
	 * address header, trusted ranges and country header included.
	 */
	public const NOT_SHOWN = array();

	/**
	 * Rows that only matter while the WordPress proxy is chosen: hidden without the proxy capability, and toggled
	 * with the tag source choice by the page script (class `cawp-proxy-row`).
	 */
	public const PROXY_FIELDS = array( 'proxy_secret', 'proxy_ip_header', 'proxy_trusted_ranges', 'proxy_country_header' );

	/**
	 * Field keys of one tab, in page order.
	 *
	 * @param string $tab Tab name.
	 * @return list<string>
	 */
	public static function tab_fields( string $tab ): array {
		$out = array();
		foreach ( self::FIELDS as $key => $field ) {
			if ( $tab === $field['tab'] ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * A known tab or the first one.
	 *
	 * @param mixed $tab Requested tab.
	 * @return string
	 */
	public static function tab( mixed $tab ): string {
		return is_string( $tab ) && in_array( $tab, self::TABS, true ) ? $tab : self::TAB_CONNECTION;
	}

	/**
	 * Whether the proxy choice can be picked: only when the last discovery answer has `proxy: true`. An answer
	 * without the field means the install has no proxy mode, so the choice and the proxy secret are hidden, and a
	 * proxy choice stored earlier is shown disabled and is not in effect.
	 *
	 * @param Options $options Settings.
	 * @return bool
	 */
	public static function proxy_offered( Options $options ): bool {
		$contract = $options->contract();
		return null !== $contract && $contract->supports_proxy();
	}

	/**
	 * Cleans one submitted tab and stores its secrets.
	 *
	 * Unknown keys are ignored and absent keys keep their stored value, so a tab only changes its own fields. A
	 * checkbox is sent as a hidden `0` followed by the box. The proxy tag source is refused whenever the last
	 * discovery answer lacks the proxy capability. A secret is stored only when it has the right form and the
	 * matching constant is not defined.
	 *
	 * @param mixed   $input       Submitted array (unslashed).
	 * @param Options $options     Settings and secrets; secrets are written through it.
	 * @param bool    $allow_local Whether local engine origins are accepted.
	 * @return array{settings: array<string, mixed>, errors: array<string, string>, notices: list<string>, engine_changed: bool}
	 */
	public static function process( mixed $input, Options $options, bool $allow_local ): array {
		$base   = $options->all();
		$result = array(
			'settings'       => $base,
			'errors'         => array(),
			'notices'        => array(),
			'engine_changed' => false,
		);
		if ( ! is_array( $input ) ) {
			return $result;
		}

		$secrets = array();
		foreach ( self::SECRET_KEYS as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$secrets[ $key ] = $input[ $key ];
				unset( $input[ $key ] );
			}
		}

		$errors = array();
		if ( Options::TAG_PROXY === ( $input['tag_source'] ?? null ) && ! self::proxy_offered( $options ) ) {
			unset( $input['tag_source'] );
			$errors['tag_source'] = 'proxy_unavailable';
		}

		list( $clean, $invalid ) = Options::sanitize( $input, $base, $allow_local );
		$errors                  = array_merge( $invalid, $errors );
		$notices                 = array();

		self::apply_secret( 'api_key', $secrets[ self::API_KEY_NEW ] ?? null, $secrets[ self::API_KEY_CLEAR ] ?? null, $options, $errors, $notices );
		self::apply_secret( 'proxy_secret', $secrets[ self::PROXY_SECRET_NEW ] ?? null, $secrets[ self::PROXY_SECRET_CLEAR ] ?? null, $options, $errors, $notices );

		$result['settings']       = $clean;
		$result['errors']         = $errors;
		$result['notices']        = $notices;
		$result['engine_changed'] = $clean['engine_url'] !== $base['engine_url'];
		return $result;
	}

	/**
	 * Stores, replaces or deletes one secret.
	 *
	 * @param string                $name    `api_key` or `proxy_secret`.
	 * @param mixed                 $value   Submitted new value.
	 * @param mixed                 $clear   Submitted delete box.
	 * @param Options               $options Settings and secrets.
	 * @param array<string, string> $errors  Errors by field, extended.
	 * @param string[]              $notices Notice codes, extended.
	 */
	private static function apply_secret( string $name, mixed $value, mixed $clear, Options $options, array &$errors, array &$notices ): void {
		$is_api = 'api_key' === $name;
		$value  = is_string( $value ) ? trim( $value ) : ( null === $value ? '' : false );
		$clear  = in_array( $clear, array( '1', 1, true, 'on' ), true );
		if ( false === $value ) {
			$errors[ $name ] = 'format';
			return;
		}
		if ( '' === $value && ! $clear ) {
			return;
		}
		$state = $is_api ? $options->api_key_state() : $options->proxy_secret_state();
		if ( Options::SECRET_CONSTANT === $state || Options::SECRET_INVALID_CONSTANT === $state ) {
			$errors[ $name ] = 'constant';
			return;
		}
		if ( '' !== $value ) {
			$error = $is_api ? $options->set_api_key( $value ) : $options->set_proxy_secret( $value );
			if ( '' === $error ) {
				$notices[] = $name . '_saved';
			} else {
				$errors[ $name ] = $error;
			}
			return;
		}
		if ( Options::SECRET_NONE !== $state ) {
			if ( $is_api ) {
				$options->clear_api_key();
			} else {
				$options->clear_proxy_secret();
			}
			$notices[] = $name . '_cleared';
		}
	}

	/**
	 * Tab titles.
	 *
	 * @return array<string, string>
	 */
	public static function tab_titles(): array {
		return array(
			self::TAB_CONNECTION => __( 'Connection', 'cookieless-analytics-for-woocommerce' ),
			self::TAB_SCRIPT     => __( 'Script', 'cookieless-analytics-for-woocommerce' ),
			self::TAB_STORE      => __( 'Store', 'cookieless-analytics-for-woocommerce' ),
			self::TAB_PRIVACY    => __( 'Privacy', 'cookieless-analytics-for-woocommerce' ),
			self::TAB_STATUS     => __( 'Status', 'cookieless-analytics-for-woocommerce' ),
		);
	}

	/**
	 * Label and help text of every control.
	 *
	 * @return array<string, array{label: string, help: string}>
	 */
	public static function texts(): array {
		return array(
			'engine_url'           => array(
				'label' => __( 'Engine URL', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'The https origin of the site that runs Cookieless Analytics, for example https://www.example.com. No path.', 'cookieless-analytics-for-woocommerce' ),
			),
			'site_key'             => array(
				'label' => __( 'Client site key', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'The public key of this site from the engine admin (Definitions, Sites): 20 lowercase letters and digits. It is printed in the page.', 'cookieless-analytics-for-woocommerce' ),
			),
			'site_id'              => array(
				'label' => __( 'Site id', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'The engine site id of this client site, sent with orders. Leave it empty when this site is a linked host of the engine site.', 'cookieless-analytics-for-woocommerce' ),
			),
			'api_key'              => array(
				'label' => __( 'API key', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Create a key with the scope write:events only, limited to this site. It is stored encrypted and never shown again. The constant CAWP_API_KEY in wp-config.php takes precedence.', 'cookieless-analytics-for-woocommerce' ),
			),
			'print_tag'            => array(
				'label' => __( 'Print the script tag', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Turn this off when a consent tool adds the tag. The snippet to copy is shown below.', 'cookieless-analytics-for-woocommerce' ),
			),
			'tag_source'           => array(
				'label' => __( 'Tag source', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Where the browser loads the script from and posts its events to.', 'cookieless-analytics-for-woocommerce' ),
			),
			'proxy_secret'         => array(
				'label' => __( 'Proxy secret', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'The site\'s proxy secret from the engine admin (Sites tab), shown there once. It is stored encrypted and never shown again. The constant CAWP_PROXY_KEY in wp-config.php takes precedence.', 'cookieless-analytics-for-woocommerce' ),
			),
			'proxy_ip_header'      => array(
				'label' => __( 'Trusted address header', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Only behind a reverse proxy, load balancer or CDN: the header it sets with the visitor\'s address, for example cf-connecting-ip or x-forwarded-for. It is read only for connections from the trusted ranges below; otherwise the connection address is used. Leave it empty when visitors reach WordPress directly.', 'cookieless-analytics-for-woocommerce' ),
			),
			'proxy_trusted_ranges' => array(
				'label' => __( 'Trusted proxy ranges', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Address ranges of that reverse proxy or CDN, separated by commas, for example 127.0.0.1/32, 10.0.0.0/8. A list header is read from the right, skipping these ranges. Without ranges the header is never read.', 'cookieless-analytics-for-woocommerce' ),
			),
			'proxy_country_header' => array(
				'label' => __( 'Trusted country header', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Optional: the header in which that CDN states the visitor\'s country as two letters, for example cf-ipcountry. Read only from the trusted ranges. Without it proxied visits have no country.', 'cookieless-analytics-for-woocommerce' ),
			),
			'excluded_roles'       => array(
				'label' => __( 'Roles not counted', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Signed-in users with one of these roles get no tag and their orders are not reported. The engine\'s own editor exclusion does not cover client sites.', 'cookieless-analytics-for-woocommerce' ),
			),
			'skip_order_pages'     => array(
				'label' => __( 'Skip pages whose address holds an order id', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Order received, order pay and view order pages get no tag, so order ids stay out of the page paths.', 'cookieless-analytics-for-woocommerce' ),
			),
			'optout_label_off'     => array(
				'label' => __( 'Opt-out label', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Text of the opt-out control while visits are counted. Empty uses "Stop counting my visits".', 'cookieless-analytics-for-woocommerce' ),
			),
			'optout_label_on'      => array(
				'label' => __( 'Opted-out label', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Text of the control after a visitor opted out. Empty uses "Count my visits again".', 'cookieless-analytics-for-woocommerce' ),
			),
			'send_views'           => array(
				'label' => __( 'Product and list views', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'view_item and view_item_list, sent by the page.', 'cookieless-analytics-for-woocommerce' ),
			),
			'send_cart'            => array(
				'label' => __( 'Cart events', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'add_to_cart, remove_from_cart, view_cart, apply_coupon and remove_coupon, sent by the page.', 'cookieless-analytics-for-woocommerce' ),
			),
			'send_checkout'        => array(
				'label' => __( 'Checkout steps', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'begin_checkout from the page; add_shipping_info and add_payment_info from the server when the order is placed.', 'cookieless-analytics-for-woocommerce' ),
			),
			'send_orders'          => array(
				'label' => __( 'Orders and revenue', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'purchase with the order total, refunds and voids, sent by the server with the API key.', 'cookieless-analytics-for-woocommerce' ),
			),
			'line_items'           => array(
				'label' => __( 'Per line item events', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'One purchase_item event per order line, up to 19 per order.', 'cookieless-analytics-for-woocommerce' ),
			),
			'coupon_codes'         => array(
				'label' => __( 'Coupon codes as values', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Off sends only whether a coupon was used, for shops with personal codes.', 'cookieless-analytics-for-woocommerce' ),
			),
			'extra_statuses'       => array(
				'label' => __( 'More countable order statuses', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Status slugs, separated by commas, that count as a purchase besides the paid statuses of WooCommerce. Default: on-hold, so bank transfer and check orders count when placed and are voided when cancelled.', 'cookieless-analytics-for-woocommerce' ),
			),
			'external_orders'      => array(
				'label' => __( 'Orders created outside checkout', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Also report orders created in the admin, by the REST API or by imports.', 'cookieless-analytics-for-woocommerce' ),
			),
			'skip_objected'        => array(
				'label' => __( 'Do not report orders of visitors who objected', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Off reports such orders with the amount, currency, order time and order reference only: no session, no order details and no line items. On leaves them out completely.', 'cookieless-analytics-for-woocommerce' ),
			),
			'remove_data'          => array(
				'label' => __( 'Remove all plugin data on uninstall', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Deleting the plugin then removes its options, its order queue table and its order meta. Off keeps settings and reported order state for a later reinstall.', 'cookieless-analytics-for-woocommerce' ),
			),
			'debug_log'            => array(
				'label' => __( 'Debug log', 'cookieless-analytics-for-woocommerce' ),
				'help'  => __( 'Writes one line per completed order queue run to the WooCommerce log (source cookieless-analytics-for-woocommerce): the number of calls, sent and failed entries and why it stopped. Keys, session ids, order references and addresses are never logged.', 'cookieless-analytics-for-woocommerce' ),
			),
		);
	}

	/**
	 * Labels of the tag source choices.
	 *
	 * @return array<string, string>
	 */
	public static function tag_source_labels(): array {
		return array(
			Options::TAG_DIRECT => __( 'The engine (default)', 'cookieless-analytics-for-woocommerce' ),
			Options::TAG_EDGE   => __( 'This site, through my edge rule', 'cookieless-analytics-for-woocommerce' ),
			Options::TAG_PROXY  => __( 'This site, through WordPress', 'cookieless-analytics-for-woocommerce' ),
		);
	}

	/**
	 * Message for a field error.
	 *
	 * @param string $field Field key.
	 * @param string $code  Error code.
	 * @return string
	 */
	public static function error_message( string $field, string $code ): string {
		$texts = self::texts();
		$label = $texts[ $field ]['label'] ?? $field;
		switch ( $code ) {
			case 'proxy_unavailable':
				return __( 'The WordPress proxy can only be chosen after Test connection found an engine with the proxy capability (1.4.0 or newer). The tag source was not changed.', 'cookieless-analytics-for-woocommerce' );
			case 'constant':
				/* translators: %s: field label. */
				return sprintf( __( '%s is set by a constant in wp-config.php. The entered value was ignored.', 'cookieless-analytics-for-woocommerce' ), $label );
			case 'crypto':
				/* translators: %s: field label. */
				return sprintf( __( '%s could not be stored encrypted on this site. Define it as a constant in wp-config.php instead.', 'cookieless-analytics-for-woocommerce' ), $label );
			case 'format':
				/* translators: %s: field label. */
				return sprintf( __( '%s does not have the expected form. Copy it again from the engine admin. Nothing was stored.', 'cookieless-analytics-for-woocommerce' ), $label );
		}
		if ( 'engine_url' === $field ) {
			return __( 'Engine URL: enter an https origin with a public host name and no path, for example https://www.example.com. The previous value was kept.', 'cookieless-analytics-for-woocommerce' );
		}
		/* translators: %s: field label. */
		return sprintf( __( '%s: the value is not valid. The previous value was kept.', 'cookieless-analytics-for-woocommerce' ), $label );
	}

	/**
	 * Message for a notice code from process().
	 *
	 * @param string $code Notice code.
	 * @return string
	 */
	public static function notice_message( string $code ): string {
		switch ( $code ) {
			case 'api_key_saved':
				return __( 'The API key was stored encrypted. Run Test connection to check it.', 'cookieless-analytics-for-woocommerce' );
			case 'api_key_cleared':
				return __( 'The stored API key was deleted.', 'cookieless-analytics-for-woocommerce' );
			case 'proxy_secret_saved':
				return __( 'The proxy secret was stored encrypted. Run Test connection: the proxy is only used after the engine confirmed the secret.', 'cookieless-analytics-for-woocommerce' );
			case 'proxy_secret_cleared':
				return __( 'The stored proxy secret was deleted.', 'cookieless-analytics-for-woocommerce' );
			case 'engine_changed':
				return __( 'The engine URL changed, so the discovered values were cleared and no tag is printed. Run Test connection.', 'cookieless-analytics-for-woocommerce' );
		}
		return '';
	}
}

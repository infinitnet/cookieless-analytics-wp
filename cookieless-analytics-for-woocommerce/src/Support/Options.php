<?php
/**
 * The plugin's options: schema, defaults, sanitizing, secrets.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Support;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Engine\Limits;

/**
 * All options are per site. Storage:
 *
 * - `cawp_settings`: every setting of schema() in one array, autoloaded.
 * - `cawp_contract`: the last valid discovery answer and its time, autoloaded (the tag needs it on every page).
 * - `cawp_proxy_check`: result and time of the last proxy check, not autoloaded.
 * - `cawp_api_key`, `cawp_proxy_secret`: encrypted, not autoloaded. The constants `CAWP_API_KEY` and
 *   `CAWP_PROXY_KEY` in `wp-config.php` take precedence.
 * - `cawp_ref_secret`: the order reference secret, created on first use, not autoloaded.
 *
 * Secrets are returned only by api_key() and proxy_secret(), for the request header that needs them. No other
 * method, array or error code contains them.
 */
final class Options {

	public const SETTINGS     = 'cawp_settings';
	public const CONTRACT     = 'cawp_contract';
	public const PROXY_CHECK  = 'cawp_proxy_check';
	public const API_KEY      = 'cawp_api_key';
	public const PROXY_SECRET = 'cawp_proxy_secret';
	public const REF_SECRET   = 'cawp_ref_secret';

	public const API_KEY_CONSTANT      = 'CAWP_API_KEY';
	public const PROXY_SECRET_CONSTANT = 'CAWP_PROXY_KEY';

	/** No secret configured. */
	public const SECRET_NONE = 'none';

	/** The secret comes from a valid constant. */
	public const SECRET_CONSTANT = 'constant';

	/** The secret is stored encrypted and decrypts. */
	public const SECRET_STORED = 'stored';

	/** A stored secret no longer decrypts (salts changed or value damaged); the settings page asks for it again. */
	public const SECRET_UNREADABLE = 'unreadable';

	/** The constant is defined but does not have the secret's form. */
	public const SECRET_INVALID_CONSTANT = 'invalid_constant';

	public const TAG_DIRECT = 'direct';
	public const TAG_EDGE   = 'edge';
	public const TAG_PROXY  = 'proxy';

	/**
	 * Raw storage.
	 *
	 * @var OptionStore
	 */
	private OptionStore $store;

	/**
	 * Encryption of stored secrets; null when the sodium functions are missing.
	 *
	 * @var Crypto|null
	 */
	private ?Crypto $crypto;

	/**
	 * Whether local engine origins are accepted.
	 *
	 * @var bool
	 */
	private bool $allow_local;

	/**
	 * Reads a constant by name; returns null when it is not defined.
	 *
	 * @var \Closure(string): mixed
	 */
	private \Closure $constant;

	/**
	 * Constructor.
	 *
	 * @param OptionStore   $store       Raw storage.
	 * @param Crypto|null   $crypto      Encryption of stored secrets.
	 * @param bool          $allow_local Whether local engine origins are accepted (environment type `local`).
	 * @param \Closure|null $constant    Constant reader, for tests; defaults to `defined()` and `constant()`.
	 */
	public function __construct( OptionStore $store, ?Crypto $crypto, bool $allow_local = false, ?\Closure $constant = null ) {
		$this->store       = $store;
		$this->crypto      = $crypto;
		$this->allow_local = $allow_local;
		$this->constant    = $constant ?? static fn( string $name ): mixed => defined( $name ) ? constant( $name ) : null;
	}

	/**
	 * Every setting with its type and default. Types: `origin`, `site_key`, `site_id`, `bool`, `enum` (with
	 * `choices`), `label` (plain text up to `max` characters), `slugs` (list of `[a-z0-9_-]` slugs), `cidrs`
	 * (list of address ranges), `header` (an HTTP header name or empty).
	 *
	 * @return array<string, array{type: string, default: mixed, choices?: list<string>, max?: int}>
	 */
	public static function schema(): array {
		return array(
			// Connection.
			'engine_url'           => array(
				'type'    => 'origin',
				'default' => '',
			),
			'site_key'             => array(
				'type'    => 'site_key',
				'default' => '',
			),
			'site_id'              => array(
				'type'    => 'site_id',
				'default' => '',
			),
			// Script.
			'print_tag'            => array(
				'type'    => 'bool',
				'default' => true,
			),
			'tag_source'           => array(
				'type'    => 'enum',
				'default' => self::TAG_DIRECT,
				'choices' => array( self::TAG_DIRECT, self::TAG_EDGE, self::TAG_PROXY ),
			),
			'excluded_roles'       => array(
				'type'    => 'slugs',
				'default' => array( 'administrator', 'editor', 'shop_manager' ),
			),
			'skip_order_pages'     => array(
				'type'    => 'bool',
				'default' => true,
			),
			'optout_label_off'     => array(
				'type'    => 'label',
				'default' => '',
				'max'     => 64,
			),
			'optout_label_on'      => array(
				'type'    => 'label',
				'default' => '',
				'max'     => 64,
			),
			// Store.
			'send_views'           => array(
				'type'    => 'bool',
				'default' => true,
			),
			'send_cart'            => array(
				'type'    => 'bool',
				'default' => true,
			),
			'send_checkout'        => array(
				'type'    => 'bool',
				'default' => true,
			),
			'send_orders'          => array(
				'type'    => 'bool',
				'default' => true,
			),
			'line_items'           => array(
				'type'    => 'bool',
				'default' => true,
			),
			'extra_statuses'       => array(
				'type'    => 'slugs',
				'default' => array( 'on-hold' ),
			),
			'coupon_codes'         => array(
				'type'    => 'bool',
				'default' => true,
			),
			'external_orders'      => array(
				'type'    => 'bool',
				'default' => false,
			),
			'skip_objected'        => array(
				'type'    => 'bool',
				'default' => false,
			),
			// Privacy and status.
			'remove_data'          => array(
				'type'    => 'bool',
				'default' => true,
			),
			'debug_log'            => array(
				'type'    => 'bool',
				'default' => false,
			),
			// WordPress proxy.
			'proxy_ip_header'      => array(
				'type'    => 'header',
				'default' => '',
			),
			'proxy_trusted_ranges' => array(
				'type'    => 'cidrs',
				'default' => array(),
			),
			'proxy_country_header' => array(
				'type'    => 'header',
				'default' => '',
			),
		);
	}

	/**
	 * Default value of every setting.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array_map( static fn( array $field ): mixed => $field['default'], self::schema() );
	}

	/**
	 * Names of every option the plugin writes, for uninstall. Locks (`cawp_lock_*`) come on top.
	 *
	 * @return list<string>
	 */
	public static function option_names(): array {
		return array( self::SETTINGS, self::CONTRACT, self::PROXY_CHECK, self::API_KEY, self::PROXY_SECRET, self::REF_SECRET );
	}

	/**
	 * Sanitizes settings input. A key that is absent keeps its base value, so a form sends every checkbox
	 * explicitly (`0` or `1`). An invalid value keeps the base value and reports an error code for the field.
	 * Unknown keys are ignored.
	 *
	 * @param array<string, mixed> $input       Raw input.
	 * @param array<string, mixed> $base        Current settings.
	 * @param bool                 $allow_local Whether local engine origins are accepted.
	 * @return array{0: array<string, mixed>, 1: array<string, string>} Clean settings and errors by field.
	 */
	public static function sanitize( array $input, array $base, bool $allow_local = false ): array {
		$out    = array();
		$errors = array();
		foreach ( self::schema() as $key => $field ) {
			$current     = array_key_exists( $key, $base ) ? self::clean( $field, $base[ $key ], $allow_local ) : null;
			$out[ $key ] = $current ?? $field['default'];
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$value = self::clean( $field, $input[ $key ], $allow_local );
			if ( null === $value ) {
				$errors[ $key ] = 'invalid';
				continue;
			}
			$out[ $key ] = $value;
		}
		return array( $out, $errors );
	}

	/**
	 * Every setting, stored values checked again; a stored value that no longer validates falls back to its default.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$stored = $this->store->get( self::SETTINGS, array() );
		return self::sanitize( array(), is_array( $stored ) ? $stored : array(), $this->allow_local )[0];
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name from schema().
	 * @return mixed
	 * @throws \InvalidArgumentException For an unknown name.
	 */
	public function get( string $key ): mixed {
		$all = $this->all();
		if ( ! array_key_exists( $key, $all ) ) {
			throw new \InvalidArgumentException( 'Unknown setting.' );
		}
		return $all[ $key ];
	}

	/**
	 * Sanitizes and stores settings. Valid fields are stored even when other fields are invalid.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return array<string, string> Errors by field.
	 */
	public function update( array $input ): array {
		list( $clean, $errors ) = self::sanitize( $input, $this->all(), $this->allow_local );
		$this->store->set( self::SETTINGS, $clean, true );
		return $errors;
	}

	/**
	 * Whether the minimum for printing the tag is set: an engine origin, a client site key and a valid discovery answer.
	 *
	 * @return bool
	 */
	public function is_configured(): bool {
		$all = $this->all();
		return '' !== $all['engine_url'] && '' !== $all['site_key'] && null !== $this->contract();
	}

	/**
	 * Whether uninstalling removes all plugin data (default on).
	 *
	 * @return bool
	 */
	public function remove_data_on_uninstall(): bool {
		return true === $this->get( 'remove_data' );
	}

	/**
	 * The tag source in effect. Proxy mode needs the setting, `proxy: true` in the last discovery answer, a readable
	 * proxy secret and a passed proxy check for the current site key; otherwise the tag loads directly.
	 *
	 * @return string One of the TAG_* constants.
	 */
	public function effective_tag_source(): string {
		return $this->tag_source_by( '' !== $this->proxy_secret() );
	}

	/**
	 * The tag source as effective_tag_source() decides it, but with the proxy secret only looked up, not decrypted:
	 * for the suggested privacy policy text, which WordPress compares on every admin request. It differs only while
	 * a stored secret cannot be decrypted (the site's salts changed); the Status tab reports that case.
	 *
	 * @return string
	 */
	public function configured_tag_source(): string {
		return $this->tag_source_by( self::SECRET_NONE !== $this->secret_presence( self::PROXY_SECRET_CONSTANT, self::PROXY_SECRET, array( Limits::class, 'is_proxy_secret' ) ) );
	}

	/**
	 * Tag source from the settings, the discovery answer and the proxy check.
	 *
	 * @param bool $secret Whether a proxy secret is there.
	 * @return string
	 */
	private function tag_source_by( bool $secret ): string {
		$source = (string) $this->get( 'tag_source' );
		if ( self::TAG_PROXY !== $source ) {
			return $source;
		}
		$contract = $this->contract();
		$check    = $this->proxy_check();
		$ok       = null !== $contract && $contract->supports_proxy() && $secret
			&& Contract::PROXY_CHECK_OK === $check['result'] && $check['site_key'] === $this->get( 'site_key' );
		return $ok ? self::TAG_PROXY : self::TAG_DIRECT;
	}

	/**
	 * The last valid discovery answer.
	 *
	 * @return Contract|null
	 */
	public function contract(): ?Contract {
		$stored = $this->store->get( self::CONTRACT, null );
		if ( ! is_array( $stored ) || ! is_array( $stored['contract'] ?? null ) ) {
			return null;
		}
		return Contract::from_array( $stored['contract'] );
	}

	/**
	 * Time of the last valid discovery answer, 0 when none.
	 *
	 * @return int
	 */
	public function contract_checked_at(): int {
		$stored = $this->store->get( self::CONTRACT, null );
		return is_array( $stored ) && is_int( $stored['at'] ?? null ) ? $stored['at'] : 0;
	}

	/**
	 * Stores a valid discovery answer.
	 *
	 * @param Contract $contract Parsed answer.
	 * @param int      $now      Current time.
	 */
	public function save_contract( Contract $contract, int $now ): void {
		$this->store->set(
			self::CONTRACT,
			array(
				'contract' => $contract->to_array(),
				'at'       => $now,
			),
			true
		);
	}

	/**
	 * Result of the last proxy check.
	 *
	 * @return array{result: string, site_key: string, at: int} Result is empty when no check ran.
	 */
	public function proxy_check(): array {
		$stored = $this->store->get( self::PROXY_CHECK, null );
		$empty  = array(
			'result'   => '',
			'site_key' => '',
			'at'       => 0,
		);
		if ( ! is_array( $stored ) ) {
			return $empty;
		}
		$result = $stored['result'] ?? '';
		if ( ! in_array( $result, array( Contract::PROXY_CHECK_OK, Contract::PROXY_CHECK_DENIED, Contract::PROXY_CHECK_UNEXPECTED ), true ) ) {
			return $empty;
		}
		return array(
			'result'   => $result,
			'site_key' => Limits::is_site_key( $stored['site_key'] ?? null ) ? $stored['site_key'] : '',
			'at'       => is_int( $stored['at'] ?? null ) ? $stored['at'] : 0,
		);
	}

	/**
	 * Stores the result of a proxy check.
	 *
	 * @param string $result   One of the `Contract::PROXY_CHECK_*` constants.
	 * @param string $site_key Site key the check ran for.
	 * @param int    $now      Current time.
	 */
	public function save_proxy_check( string $result, string $site_key, int $now ): void {
		$this->store->set(
			self::PROXY_CHECK,
			array(
				'result'   => $result,
				'site_key' => $site_key,
				'at'       => $now,
			),
			false
		);
	}

	/**
	 * Forgets the stored discovery answer and the proxy check. Both belong to one engine, so a changed engine URL
	 * clears them and the tag waits for a new test.
	 */
	public function clear_contract(): void {
		$this->store->delete( self::CONTRACT );
		$this->store->delete( self::PROXY_CHECK );
	}

	/**
	 * The API key for the `X-Api-Key` header; empty when none is usable. Never print or log it.
	 *
	 * @return string
	 */
	public function api_key(): string {
		return $this->secret( self::API_KEY_CONSTANT, self::API_KEY, array( Limits::class, 'is_api_key' ) );
	}

	/**
	 * Where the API key comes from.
	 *
	 * @return string One of the SECRET_* constants.
	 */
	public function api_key_state(): string {
		return $this->secret_state( self::API_KEY_CONSTANT, self::API_KEY, array( Limits::class, 'is_api_key' ) );
	}

	/**
	 * The 8 character public prefix of the API key, the only part the settings page shows.
	 *
	 * @return string Empty when no key is usable.
	 */
	public function api_key_prefix(): string {
		$key = $this->api_key();
		return '' === $key ? '' : substr( $key, 0, 8 );
	}

	/**
	 * Stores a new API key, encrypted.
	 *
	 * @param string $key Key from the engine.
	 * @return string Empty on success, `format` for a value that is not an API key, `crypto` when it cannot be encrypted.
	 */
	public function set_api_key( string $key ): string {
		return $this->store_secret( self::API_KEY, trim( $key ), array( Limits::class, 'is_api_key' ) );
	}

	/**
	 * Deletes the stored API key.
	 */
	public function clear_api_key(): void {
		$this->store->delete( self::API_KEY );
	}

	/**
	 * The site's proxy secret for the `X-EC-Proxy-Key` header; empty when none is usable. Never print or log it.
	 *
	 * @return string
	 */
	public function proxy_secret(): string {
		return $this->secret( self::PROXY_SECRET_CONSTANT, self::PROXY_SECRET, array( Limits::class, 'is_proxy_secret' ) );
	}

	/**
	 * Where the proxy secret comes from.
	 *
	 * @return string One of the SECRET_* constants.
	 */
	public function proxy_secret_state(): string {
		return $this->secret_state( self::PROXY_SECRET_CONSTANT, self::PROXY_SECRET, array( Limits::class, 'is_proxy_secret' ) );
	}

	/**
	 * Stores a new proxy secret, encrypted.
	 *
	 * @param string $secret Secret from the engine admin.
	 * @return string Empty on success, `format` or `crypto` on failure.
	 */
	public function set_proxy_secret( string $secret ): string {
		return $this->store_secret( self::PROXY_SECRET, trim( $secret ), array( Limits::class, 'is_proxy_secret' ) );
	}

	/**
	 * Deletes the stored proxy secret.
	 */
	public function clear_proxy_secret(): void {
		$this->store->delete( self::PROXY_SECRET );
	}

	/**
	 * The per site order reference secret, created on first use. 64 hex characters.
	 *
	 * @return string
	 */
	public function ref_secret(): string {
		$stored = $this->store->get( self::REF_SECRET, '' );
		if ( is_string( $stored ) && 1 === preg_match( '/^[0-9a-f]{64}$/D', $stored ) ) {
			return $stored;
		}
		$this->store->set( self::REF_SECRET, Crypto::random_hex( 32 ), false );
		// Read back: when two requests create it at once, both continue with the value that was stored last.
		$stored = $this->store->get( self::REF_SECRET, '' );
		return is_string( $stored ) ? $stored : '';
	}

	/**
	 * Cleans one value by its field type.
	 *
	 * @param array{type: string, default: mixed, choices?: list<string>, max?: int} $field       Field schema.
	 * @param mixed                                                                  $value       Raw value.
	 * @param bool                                                                   $allow_local Whether local origins are accepted.
	 * @return mixed Null when the value is invalid.
	 */
	private static function clean( array $field, mixed $value, bool $allow_local ): mixed {
		switch ( $field['type'] ) {
			case 'bool':
				return self::clean_bool( $value );
			case 'origin':
				if ( ! is_string( $value ) ) {
					return null;
				}
				if ( '' === trim( $value ) ) {
					return '';
				}
				$origin = Origin::normalize( $value, $allow_local );
				return '' === $origin ? null : $origin;
			case 'site_key':
				return self::clean_pattern( $value, array( Limits::class, 'is_site_key' ) );
			case 'site_id':
				return self::clean_pattern( $value, array( Limits::class, 'is_site_id' ) );
			case 'enum':
				return is_string( $value ) && in_array( $value, $field['choices'] ?? array(), true ) ? $value : null;
			case 'label':
				if ( ! is_string( $value ) ) {
					return null;
				}
				return Limits::cut( (string) preg_replace( '/\s+/u', ' ', strip_tags( $value ) ), $field['max'] ?? 64 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- pure helper, runs without WordPress in unit tests.
			case 'slugs':
				return self::clean_list( $value, 50, static fn( string $item ): string => self::clean_slug( $item ) );
			case 'cidrs':
				return self::clean_list( $value, 50, static fn( string $item ): string => self::clean_cidr( $item ) );
			case 'header':
				if ( ! is_string( $value ) ) {
					return null;
				}
				$value = strtolower( trim( $value ) );
				return '' === $value || 1 === preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/D', $value ) ? $value : null;
		}
		return null;
	}

	/**
	 * Reads a checkbox or a boolean.
	 *
	 * @param mixed $value Raw value.
	 * @return bool|null
	 */
	private static function clean_bool( mixed $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( 1 === $value || in_array( $value, array( '1', 'on', 'yes', 'true' ), true ) ) {
			return true;
		}
		if ( 0 === $value || in_array( $value, array( '0', '', 'off', 'no', 'false' ), true ) ) {
			return false;
		}
		return null;
	}

	/**
	 * Empty or a value that passes a check.
	 *
	 * @param mixed    $value Raw value.
	 * @param callable $check Pattern check.
	 * @return string|null
	 */
	private static function clean_pattern( mixed $value, callable $check ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$value = trim( $value );
		return '' === $value || $check( $value ) ? $value : null;
	}

	/**
	 * A list of strings, each cleaned, empty results dropped, duplicates removed. A string is split on commas and
	 * line breaks.
	 *
	 * @param mixed    $value Raw value.
	 * @param int      $max   Most entries.
	 * @param callable $item  Cleans one entry; returns an empty string for an invalid one.
	 * @return list<string>|null Null when any entry is invalid or there are too many.
	 */
	private static function clean_list( mixed $value, int $max, callable $item ): ?array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY );
		}
		if ( ! is_array( $value ) ) {
			return null;
		}
		$out = array();
		foreach ( $value as $entry ) {
			if ( ! is_string( $entry ) || '' === trim( $entry ) ) {
				continue;
			}
			$clean = $item( trim( $entry ) );
			if ( '' === $clean ) {
				return null;
			}
			$out[ $clean ] = true;
		}
		return count( $out ) > $max ? null : array_keys( $out );
	}

	/**
	 * A role or status slug; a `wc-` status prefix is removed.
	 *
	 * @param string $value Raw value.
	 * @return string Empty when invalid.
	 */
	private static function clean_slug( string $value ): string {
		$value = strtolower( $value );
		if ( str_starts_with( $value, 'wc-' ) ) {
			$value = substr( $value, 3 );
		}
		return 1 === preg_match( '/^[a-z0-9_-]{1,64}$/D', $value ) ? $value : '';
	}

	/**
	 * An address range in CIDR form, or a single address (stored with its full prefix length).
	 *
	 * @param string $value Raw value.
	 * @return string Empty when invalid.
	 */
	private static function clean_cidr( string $value ): string {
		$parts = explode( '/', strtolower( $value ) );
		if ( count( $parts ) > 2 ) {
			return '';
		}
		$ip = $parts[0];
		$v4 = false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
		$v6 = ! $v4 && false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
		if ( ! $v4 && ! $v6 ) {
			return '';
		}
		$max  = $v4 ? 32 : 128;
		$bits = $parts[1] ?? (string) $max;
		if ( 1 !== preg_match( '/^\d{1,3}$/D', $bits ) || (int) $bits > $max ) {
			return '';
		}
		$packed = inet_pton( $ip );
		$ip     = false === $packed ? $ip : (string) inet_ntop( $packed );
		return $ip . '/' . (int) $bits;
	}

	/**
	 * Reads a secret: a valid constant first, then the stored option.
	 *
	 * @param string   $constant Constant name.
	 * @param string   $option   Option name.
	 * @param callable $check    Form check.
	 * @return string
	 */
	private function secret( string $constant, string $option, callable $check ): string {
		$from_constant = ( $this->constant )( $constant );
		if ( null !== $from_constant ) {
			return is_string( $from_constant ) && $check( trim( $from_constant ) ) ? trim( $from_constant ) : '';
		}
		$stored = $this->store->get( $option, '' );
		if ( ! is_string( $stored ) || '' === $stored || null === $this->crypto ) {
			return '';
		}
		$plain = $this->crypto->decrypt( $stored );
		return null !== $plain && $check( $plain ) ? $plain : '';
	}

	/**
	 * Where a secret comes from, without decrypting a stored one: SECRET_CONSTANT, SECRET_STORED (stored, readable or
	 * not) or SECRET_NONE (also for a constant of the wrong form).
	 *
	 * @param string   $constant Constant name.
	 * @param string   $option   Option name.
	 * @param callable $check    Form check.
	 * @return string
	 */
	private function secret_presence( string $constant, string $option, callable $check ): string {
		$from_constant = ( $this->constant )( $constant );
		if ( null !== $from_constant ) {
			return is_string( $from_constant ) && $check( trim( $from_constant ) ) ? self::SECRET_CONSTANT : self::SECRET_NONE;
		}
		$stored = $this->store->get( $option, '' );
		return is_string( $stored ) && '' !== $stored ? self::SECRET_STORED : self::SECRET_NONE;
	}

	/**
	 * Where a secret comes from.
	 *
	 * @param string   $constant Constant name.
	 * @param string   $option   Option name.
	 * @param callable $check    Form check.
	 * @return string
	 */
	private function secret_state( string $constant, string $option, callable $check ): string {
		$from_constant = ( $this->constant )( $constant );
		if ( null !== $from_constant ) {
			return is_string( $from_constant ) && $check( trim( $from_constant ) ) ? self::SECRET_CONSTANT : self::SECRET_INVALID_CONSTANT;
		}
		$stored = $this->store->get( $option, '' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return self::SECRET_NONE;
		}
		return '' === $this->secret( $constant, $option, $check ) ? self::SECRET_UNREADABLE : self::SECRET_STORED;
	}

	/**
	 * Encrypts and stores a secret.
	 *
	 * @param string   $option Option name.
	 * @param string   $value  Secret.
	 * @param callable $check  Form check.
	 * @return string Error code or empty.
	 */
	private function store_secret( string $option, string $value, callable $check ): string {
		if ( ! $check( $value ) ) {
			return 'format';
		}
		if ( null === $this->crypto || ! Crypto::available() ) {
			return 'crypto';
		}
		return $this->store->set( $option, $this->crypto->encrypt( $value ), false ) ? '' : 'crypto';
	}
}

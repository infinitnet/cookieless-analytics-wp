<?php
/**
 * Settings schema, sanitizing and secrets.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Support;

use Infinitnet\CookielessAnalyticsWP\Engine\Contract;
use Infinitnet\CookielessAnalyticsWP\Support\Crypto;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Tests\Unit\Fakes\ArrayOptionStore;
use PHPUnit\Framework\TestCase;

final class OptionsTest extends TestCase {

	private const MATERIAL = 'synthetic-salt-material-for-tests-0123456789';
	private const SITE_KEY = 'abcdefghij0123456789';

	private ArrayOptionStore $store;

	/** @var array<string, mixed> */
	private array $constants = array();

	protected function setUp(): void {
		$this->store     = new ArrayOptionStore();
		$this->constants = array();
	}

	private function options( ?Crypto $crypto = null, bool $allow_local = false ): Options {
		return new Options(
			$this->store,
			$crypto ?? new Crypto( self::MATERIAL ),
			$allow_local,
			fn( string $name ): mixed => $this->constants[ $name ] ?? null
		);
	}

	private static function api_key(): string {
		return 'ab12cd34.' . str_repeat( 'Zz_-9', 8 ) . 'abc';
	}

	private static function proxy_secret(): string {
		return str_repeat( 'pQ-_7', 8 ) . 'xyz';
	}

	private static function contract( bool $proxy ): Contract {
		$body              = array(
			'v'           => 1,
			'pluginId'    => 'cookieless-analytics',
			'collectPath' => '/_/e',
			'scriptPath'  => '/_/e.js',
			'namespace'   => '__ec',
		);
		$body['proxy']     = $proxy ? true : null;
		list( $contract )  = Contract::parse( (string) json_encode( array_filter( $body, static fn( $v ): bool => null !== $v ) ) );
		self::assertNotNull( $contract );
		return $contract;
	}

	public function test_defaults(): void {
		$all = $this->options()->all();
		self::assertSame( array_keys( Options::schema() ), array_keys( $all ) );
		self::assertTrue( $all['remove_data'], 'Remove all plugin data on uninstall is on by default' );
		self::assertTrue( $this->options()->remove_data_on_uninstall() );
		self::assertSame( 'direct', $all['tag_source'] );
		self::assertTrue( $all['print_tag'] );
		self::assertSame( array( 'administrator', 'editor', 'shop_manager' ), $all['excluded_roles'] );
		self::assertSame( array( 'on-hold' ), $all['extra_statuses'] );
		self::assertTrue( $all['skip_order_pages'] );
		self::assertTrue( $all['coupon_codes'] );
		self::assertTrue( $all['line_items'] );
		self::assertFalse( $all['external_orders'] );
		self::assertFalse( $all['skip_objected'] );
		self::assertFalse( $all['debug_log'] );
		self::assertSame( '', $all['engine_url'] );
		self::assertFalse( $this->options()->is_configured() );
	}

	public function test_sanitize_cleans_every_type(): void {
		list( $clean, $errors ) = Options::sanitize(
			array(
				'engine_url'           => 'HTTPS://Engine.Example.com/',
				'site_key'             => ' ' . self::SITE_KEY . ' ',
				'site_id'              => 'shop-1',
				'print_tag'            => '0',
				'tag_source'           => 'edge',
				'optout_label_off'     => "<b>Stop</b>\n counting   me",
				'excluded_roles'       => array( 'Administrator', 'administrator', ' customer ', '' ),
				'extra_statuses'       => 'wc-on-hold, custom-paid',
				'remove_data'          => '0',
				'debug_log'            => 'on',
				'proxy_ip_header'      => 'CF-Connecting-IP',
				'proxy_trusted_ranges' => "173.245.48.0/20\n2400:CB00::/32\n203.0.113.7",
				'unknown'              => 'ignored',
			),
			Options::defaults()
		);
		self::assertSame( array(), $errors );
		self::assertSame( 'https://engine.example.com', $clean['engine_url'] );
		self::assertSame( self::SITE_KEY, $clean['site_key'] );
		self::assertSame( 'shop-1', $clean['site_id'] );
		self::assertFalse( $clean['print_tag'] );
		self::assertSame( 'edge', $clean['tag_source'] );
		self::assertSame( 'Stop counting me', $clean['optout_label_off'] );
		self::assertSame( array( 'administrator', 'customer' ), $clean['excluded_roles'] );
		self::assertSame( array( 'on-hold', 'custom-paid' ), $clean['extra_statuses'] );
		self::assertFalse( $clean['remove_data'] );
		self::assertTrue( $clean['debug_log'] );
		self::assertSame( 'cf-connecting-ip', $clean['proxy_ip_header'] );
		self::assertSame( array( '173.245.48.0/20', '2400:cb00::/32', '203.0.113.7/32' ), $clean['proxy_trusted_ranges'] );
		self::assertArrayNotHasKey( 'unknown', $clean );
	}

	public function test_invalid_values_keep_the_base_and_report_the_field(): void {
		$base                   = Options::defaults();
		$base['engine_url']     = 'https://engine.example.com';
		list( $clean, $errors ) = Options::sanitize(
			array(
				'engine_url'           => 'http://engine.example.com',
				'site_key'             => 'TOO-SHORT',
				'site_id'              => 'Shop_1',
				'tag_source'           => 'cdn',
				'print_tag'            => 'maybe',
				'remove_data'          => array( 1 ),
				'excluded_roles'       => array( 'ok', 'not ok!' ),
				'proxy_trusted_ranges' => '10.0.0.0/33',
				'proxy_ip_header'      => 'X Forwarded',
				'optout_label_on'      => 5,
			),
			$base
		);
		self::assertSame( array( 'engine_url', 'site_key', 'site_id', 'print_tag', 'tag_source', 'excluded_roles', 'optout_label_on', 'remove_data', 'proxy_ip_header', 'proxy_trusted_ranges' ), array_keys( $errors ) );
		self::assertSame( 'https://engine.example.com', $clean['engine_url'] );
		self::assertTrue( $clean['remove_data'] );
		self::assertSame( Options::defaults()['excluded_roles'], $clean['excluded_roles'] );
	}

	public function test_absent_keys_keep_the_stored_value_and_empty_values_clear(): void {
		$options = $this->options();
		self::assertSame( array(), $options->update( array( 'engine_url' => 'https://engine.example.com', 'remove_data' => false ) ) );
		self::assertSame( array(), $options->update( array( 'site_key' => self::SITE_KEY ) ) );
		self::assertSame( 'https://engine.example.com', $options->get( 'engine_url' ) );
		self::assertFalse( $options->get( 'remove_data' ) );
		self::assertFalse( $options->remove_data_on_uninstall() );
		self::assertTrue( $this->store->autoload[ Options::SETTINGS ] );

		$options->update( array( 'engine_url' => '' ) );
		self::assertSame( '', $options->get( 'engine_url' ) );
	}

	public function test_local_origins_only_with_the_local_switch(): void {
		self::assertSame( array( 'engine_url' => 'invalid' ), $this->options()->update( array( 'engine_url' => 'http://127.0.0.1:8787' ) ) );
		self::assertSame( array(), $this->options( null, true )->update( array( 'engine_url' => 'http://127.0.0.1:8787' ) ) );
		self::assertSame( 'http://127.0.0.1:8787', $this->options( null, true )->get( 'engine_url' ) );
		self::assertSame( '', $this->options()->get( 'engine_url' ), 'a stored local origin is not used once the switch is off' );
	}

	public function test_tampered_stored_settings_fall_back_to_defaults(): void {
		$this->store->values[ Options::SETTINGS ] = array(
			'engine_url'  => 'https://user@evil.example.com',
			'tag_source'  => 'elsewhere',
			'remove_data' => 'banana',
			'site_key'    => self::SITE_KEY,
		);
		$all = $this->options()->all();
		self::assertSame( '', $all['engine_url'] );
		self::assertSame( 'direct', $all['tag_source'] );
		self::assertTrue( $all['remove_data'] );
		self::assertSame( self::SITE_KEY, $all['site_key'] );

		$this->store->values[ Options::SETTINGS ] = 'not an array';
		self::assertSame( Options::defaults(), $this->options()->all() );
	}

	public function test_unknown_setting_name_throws(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->options()->get( 'nope' );
	}

	public function test_api_key_is_stored_encrypted_and_only_its_prefix_is_public(): void {
		$options = $this->options();
		self::assertSame( Options::SECRET_NONE, $options->api_key_state() );
		self::assertSame( '', $options->api_key() );
		self::assertSame( 'format', $options->set_api_key( 'not-a-key' ) );
		self::assertSame( '', $options->set_api_key( ' ' . self::api_key() . "\n" ) );

		$stored = $this->store->values[ Options::API_KEY ];
		self::assertIsString( $stored );
		self::assertStringNotContainsString( substr( self::api_key(), 9 ), $stored );
		self::assertFalse( $this->store->autoload[ Options::API_KEY ] );
		self::assertSame( self::api_key(), $options->api_key() );
		self::assertSame( 'ab12cd34', $options->api_key_prefix() );
		self::assertSame( Options::SECRET_STORED, $options->api_key_state() );
		self::assertStringNotContainsString( substr( self::api_key(), 9 ), (string) json_encode( $options->all() ) );

		$options->clear_api_key();
		self::assertSame( Options::SECRET_NONE, $options->api_key_state() );
	}

	public function test_changed_salts_make_the_secret_unreadable(): void {
		$this->options()->set_api_key( self::api_key() );
		$this->options()->set_proxy_secret( self::proxy_secret() );
		$rotated = $this->options( new Crypto( self::MATERIAL . '-rotated' ) );
		self::assertSame( Options::SECRET_UNREADABLE, $rotated->api_key_state() );
		self::assertSame( '', $rotated->api_key() );
		self::assertSame( '', $rotated->api_key_prefix() );
		self::assertSame( Options::SECRET_UNREADABLE, $rotated->proxy_secret_state() );
		self::assertSame( '', $rotated->proxy_secret() );
	}

	public function test_constants_take_precedence(): void {
		$options = $this->options();
		$options->set_api_key( self::api_key() );
		$other                               = 'zz99yy88.' . str_repeat( 'k', 43 );
		$this->constants['CAWP_API_KEY']     = $other;
		self::assertSame( $other, $options->api_key() );
		self::assertSame( Options::SECRET_CONSTANT, $options->api_key_state() );

		$this->constants['CAWP_API_KEY'] = 'broken';
		self::assertSame( '', $options->api_key(), 'an invalid constant never falls back to the stored key' );
		self::assertSame( Options::SECRET_INVALID_CONSTANT, $options->api_key_state() );

		$this->constants['CAWP_PROXY_KEY'] = self::proxy_secret();
		self::assertSame( self::proxy_secret(), $options->proxy_secret() );
		self::assertSame( Options::SECRET_CONSTANT, $options->proxy_secret_state() );
	}

	public function test_proxy_secret_round_trip(): void {
		$options = $this->options();
		self::assertSame( 'format', $options->set_proxy_secret( self::api_key() ) );
		self::assertSame( '', $options->set_proxy_secret( self::proxy_secret() ) );
		self::assertStringNotContainsString( self::proxy_secret(), (string) $this->store->values[ Options::PROXY_SECRET ] );
		self::assertFalse( $this->store->autoload[ Options::PROXY_SECRET ] );
		self::assertSame( self::proxy_secret(), $options->proxy_secret() );
		self::assertSame( Options::SECRET_STORED, $options->proxy_secret_state() );
		$options->clear_proxy_secret();
		self::assertSame( '', $options->proxy_secret() );
	}

	public function test_without_sodium_secrets_cannot_be_stored(): void {
		$options = new Options( $this->store, null, false, static fn(): mixed => null );
		self::assertSame( 'crypto', $options->set_api_key( self::api_key() ) );
		self::assertArrayNotHasKey( Options::API_KEY, $this->store->values );
	}

	public function test_ref_secret_is_created_once_and_not_autoloaded(): void {
		$first = $this->options()->ref_secret();
		self::assertMatchesRegularExpression( '/^[0-9a-f]{64}$/D', $first );
		self::assertSame( $first, $this->options()->ref_secret() );
		self::assertFalse( $this->store->autoload[ Options::REF_SECRET ] );

		$this->store->values[ Options::REF_SECRET ] = 'short';
		self::assertNotSame( 'short', $this->options()->ref_secret() );
	}

	public function test_contract_storage(): void {
		$options = $this->options();
		self::assertNull( $options->contract() );
		self::assertSame( 0, $options->contract_checked_at() );
		$options->save_contract( self::contract( true ), 1800000000 );
		self::assertEquals( self::contract( true ), $options->contract() );
		self::assertSame( 1800000000, $options->contract_checked_at() );
		self::assertTrue( $this->store->autoload[ Options::CONTRACT ] );

		$options->update( array( 'engine_url' => 'https://engine.example.com', 'site_key' => self::SITE_KEY ) );
		self::assertTrue( $options->is_configured() );

		$this->store->values[ Options::CONTRACT ]['contract']['collect_path'] = '//evil.example.com';
		self::assertNull( $options->contract() );
		self::assertFalse( $options->is_configured() );
	}

	public function test_clear_contract_forgets_discovery_and_proxy_check_only(): void {
		$options = $this->options();
		$options->update( array( 'engine_url' => 'https://engine.example.com', 'site_key' => self::SITE_KEY ) );
		$options->set_proxy_secret( self::proxy_secret() );
		$options->save_contract( self::contract( true ), 1 );
		$options->save_proxy_check( Contract::PROXY_CHECK_OK, self::SITE_KEY, 2 );

		$options->clear_contract();

		self::assertNull( $options->contract() );
		self::assertSame( 0, $options->contract_checked_at() );
		self::assertSame( '', $options->proxy_check()['result'] );
		self::assertArrayNotHasKey( Options::CONTRACT, $this->store->values );
		self::assertArrayNotHasKey( Options::PROXY_CHECK, $this->store->values );
		self::assertSame( 'https://engine.example.com', $options->get( 'engine_url' ), 'settings stay' );
		self::assertSame( self::proxy_secret(), $options->proxy_secret(), 'secrets stay' );
		$options->clear_contract();
		self::assertNull( $options->contract(), 'clearing twice is harmless' );
	}

	public function test_proxy_mode_needs_capability_secret_and_a_passed_check(): void {
		$options = $this->options();
		$options->update( array( 'site_key' => self::SITE_KEY, 'tag_source' => 'proxy' ) );
		self::assertSame( 'direct', $options->effective_tag_source(), 'no discovery answer' );

		$options->save_contract( self::contract( true ), 1 );
		self::assertSame( 'direct', $options->effective_tag_source(), 'no secret' );

		$options->set_proxy_secret( self::proxy_secret() );
		self::assertSame( 'direct', $options->effective_tag_source(), 'no check' );

		$options->save_proxy_check( Contract::PROXY_CHECK_DENIED, self::SITE_KEY, 2 );
		self::assertSame( 'direct', $options->effective_tag_source(), 'check denied' );

		$options->save_proxy_check( Contract::PROXY_CHECK_OK, self::SITE_KEY, 3 );
		self::assertSame( 'proxy', $options->effective_tag_source() );
		self::assertFalse( $this->store->autoload[ Options::PROXY_CHECK ] );
		self::assertSame(
			array(
				'result'   => 'ok',
				'site_key' => self::SITE_KEY,
				'at'       => 3,
			),
			$options->proxy_check()
		);

		$options->update( array( 'site_key' => 'zyxwvutsrq9876543210' ) );
		self::assertSame( 'direct', $options->effective_tag_source(), 'check ran for another site key' );

		$options->update( array( 'site_key' => self::SITE_KEY ) );
		$options->save_contract( self::contract( false ), 4 );
		self::assertSame( 'direct', $options->effective_tag_source(), 'engine without the proxy capability' );

		$options->update( array( 'tag_source' => 'edge' ) );
		self::assertSame( 'edge', $options->effective_tag_source() );
	}

	public function test_option_names_cover_every_stored_option(): void {
		$options = $this->options();
		$options->update( array( 'debug_log' => true ) );
		$options->set_api_key( self::api_key() );
		$options->set_proxy_secret( self::proxy_secret() );
		$options->ref_secret();
		$options->save_contract( self::contract( true ), 1 );
		$options->save_proxy_check( Contract::PROXY_CHECK_OK, self::SITE_KEY, 1 );
		self::assertSame( array(), array_diff( array_keys( $this->store->values ), Options::option_names() ) );
		foreach ( Options::option_names() as $name ) {
			self::assertStringStartsWith( 'cawp_', $name );
		}
	}
}

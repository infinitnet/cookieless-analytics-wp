<?php
/**
 * Settings page schema and saving of one tab.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Tests\Unit\Admin;

use Infinitnet\CookielessAnalyticsWP\Admin\SettingsSchema;
use Infinitnet\CookielessAnalyticsWP\Support\Options;

final class SettingsSchemaTest extends AdminTestCase {

	public function test_every_setting_has_a_control_or_is_listed_as_not_shown(): void {
		$schema   = array_keys( Options::schema() );
		$controls = array_keys( SettingsSchema::FIELDS );
		$secrets  = array_keys( array_filter( SettingsSchema::FIELDS, static fn( array $f ): bool => 'secret' === $f['control'] ) );

		self::assertSame( array( 'api_key', 'proxy_secret' ), $secrets );
		self::assertSame( array(), array_diff( $controls, $schema, $secrets ), 'A control without a setting.' );
		self::assertSame( array(), array_diff( $schema, $controls, SettingsSchema::NOT_SHOWN ), 'A setting without a control.' );
		self::assertSame( array(), array_intersect( SettingsSchema::NOT_SHOWN, $controls ) );
		foreach ( SettingsSchema::FIELDS as $key => $field ) {
			self::assertContains( $field['tab'], SettingsSchema::TABS, $key );
		}
	}

	public function test_setup_guide_links_point_at_a_real_file_and_heading(): void {
		$docs  = dirname( __DIR__, 4 ) . '/docs/';
		$links = array_merge( SettingsSchema::docs(), SettingsSchema::tag_source_docs() );
		self::assertNotSame( array(), $links );
		foreach ( $links as $key => $url ) {
			self::assertMatchesRegularExpression( '#^https://#', $url, $key );
			if ( ! str_starts_with( $url, SettingsSchema::DOCS_BASE ) ) {
				continue;
			}
			$rest = substr( $url, strlen( SettingsSchema::DOCS_BASE ) );
			$file = strtok( $rest, '#' );
			$id   = (string) strtok( '#' );
			self::assertFileExists( $docs . $file, $key );
			$slugs = array();
			foreach ( (array) file( $docs . $file, FILE_IGNORE_NEW_LINES ) as $line ) {
				if ( 1 === preg_match( '/^#{1,6}\s+(.+)$/', $line, $m ) ) {
					$slugs[] = trim( (string) preg_replace( '/\s/', '-', (string) preg_replace( '/[^a-z0-9\s-]/', '', strtolower( $m[1] ) ) ), '-' );
				}
			}
			if ( '' !== $id ) {
				self::assertContains( $id, $slugs, $key . ' links to a heading that does not exist: ' . $url );
			}
		}
		foreach ( array_keys( $links ) as $key ) {
			self::assertTrue( isset( SettingsSchema::FIELDS[ $key ] ) || in_array( $key, SettingsSchema::tag_source_docs() ? array_keys( SettingsSchema::tag_source_docs() ) : array(), true ), $key . ' is not a field or a tag source choice' );
		}
	}

	public function test_engine_baked_settings_have_no_control(): void {
		$all = implode( ' ', array_keys( SettingsSchema::FIELDS ) );
		foreach ( array( 'outbound', 'download', 'form', 'screen', 'link_rule', 'signal', 'gpc', 'dnt' ) as $word ) {
			self::assertStringNotContainsString( $word, $all );
		}
	}

	public function test_texts_and_titles_cover_every_control_and_tab(): void {
		$texts = SettingsSchema::texts();
		foreach ( array_keys( SettingsSchema::FIELDS ) as $key ) {
			self::assertNotSame( '', $texts[ $key ]['label'] ?? '', $key );
			self::assertNotSame( '', $texts[ $key ]['help'] ?? '', $key );
		}
		self::assertSame( SettingsSchema::TABS, array_keys( SettingsSchema::tab_titles() ) );
		self::assertSame( array( Options::TAG_DIRECT, Options::TAG_EDGE, Options::TAG_PROXY ), array_keys( SettingsSchema::tag_source_labels() ) );
		$all = (string) json_encode( array( $texts, SettingsSchema::tab_titles(), SettingsSchema::tag_source_labels() ), JSON_UNESCAPED_UNICODE );
		self::assertDoesNotMatchRegularExpression( '/[\x{2013}\x{2014}]/u', $all );
	}

	public function test_uninstall_checkbox_is_on_the_privacy_tab_and_on_by_default(): void {
		self::assertSame( array( 'remove_data' ), SettingsSchema::tab_fields( SettingsSchema::TAB_PRIVACY ) );
		self::assertSame( 'checkbox', SettingsSchema::FIELDS['remove_data']['control'] );
		self::assertTrue( Options::defaults()['remove_data'] );
		self::assertSame( 'Remove all plugin data on uninstall', SettingsSchema::texts()['remove_data']['label'] );
	}

	public function test_tabs_and_their_fields(): void {
		self::assertSame( array( 'engine_url', 'site_key', 'site_id', 'api_key' ), SettingsSchema::tab_fields( 'connection' ) );
		self::assertContains( 'line_items', SettingsSchema::tab_fields( 'store' ) );
		self::assertContains( 'coupon_codes', SettingsSchema::tab_fields( 'store' ) );
		self::assertContains( 'send_orders', SettingsSchema::tab_fields( 'store' ) );
		self::assertSame( array( 'debug_log' ), SettingsSchema::tab_fields( 'status' ) );
		self::assertSame( array(), SettingsSchema::tab_fields( 'nope' ) );
		self::assertSame( 'store', SettingsSchema::tab( 'store' ) );
		self::assertSame( 'connection', SettingsSchema::tab( 'Store' ) );
		self::assertSame( 'connection', SettingsSchema::tab( array( 'store' ) ) );
		self::assertSame( 'connection', SettingsSchema::tab( null ) );
	}

	public function test_non_array_input_changes_nothing(): void {
		$options = $this->configure();
		$before  = $options->all();

		$result = SettingsSchema::process( 'junk', $options, false );

		self::assertSame( $before, $result['settings'] );
		self::assertSame( array(), $result['errors'] );
		self::assertFalse( $result['engine_changed'] );
	}

	public function test_a_tab_only_changes_its_own_fields(): void {
		$options = $this->configure();

		$result = SettingsSchema::process(
			array(
				'line_items'     => '0',
				'coupon_codes'   => '0',
				'send_orders'    => '1',
				'extra_statuses' => 'on-hold, wc-awaiting',
				'option_page'    => 'cawp',
			),
			$options,
			false
		);

		self::assertSame( array(), $result['errors'] );
		self::assertFalse( $result['settings']['line_items'] );
		self::assertFalse( $result['settings']['coupon_codes'] );
		self::assertTrue( $result['settings']['send_orders'] );
		self::assertSame( array( 'on-hold', 'awaiting' ), $result['settings']['extra_statuses'] );
		self::assertSame( self::ENGINE, $result['settings']['engine_url'] );
		self::assertSame( self::SITE_KEY, $result['settings']['site_key'] );
		self::assertArrayNotHasKey( 'option_page', $result['settings'] );
		self::assertFalse( $result['engine_changed'] );
	}

	public function test_roles_with_the_hidden_empty_entry(): void {
		$options = $this->options();

		self::assertSame( array(), SettingsSchema::process( array( 'excluded_roles' => array( '' ) ), $options, false )['settings']['excluded_roles'] );
		self::assertSame( array( 'author' ), SettingsSchema::process( array( 'excluded_roles' => array( '', 'author' ) ), $options, false )['settings']['excluded_roles'] );
		$bad = SettingsSchema::process( array( 'excluded_roles' => array( '', '<b>' ) ), $options, false );
		self::assertSame( 'invalid', $bad['errors']['excluded_roles'] );
		self::assertSame( Options::defaults()['excluded_roles'], $bad['settings']['excluded_roles'] );
	}

	public function test_invalid_engine_url_keeps_the_old_one(): void {
		$options = $this->configure();
		foreach ( array( 'http://engine.example.com', 'https://engine.example.com/path', 'https://127.0.0.1', 'https://user@engine.example.com' ) as $url ) {
			$result = SettingsSchema::process( array( 'engine_url' => $url ), $options, false );
			self::assertSame( 'invalid', $result['errors']['engine_url'] ?? '', $url );
			self::assertSame( self::ENGINE, $result['settings']['engine_url'] );
			self::assertFalse( $result['engine_changed'] );
		}
		$result = SettingsSchema::process( array( 'engine_url' => 'https://Other.Example.com:443/' ), $options, false );
		self::assertSame( 'https://other.example.com', $result['settings']['engine_url'] );
		self::assertTrue( $result['engine_changed'] );
	}

	public function test_proxy_source_needs_the_capability(): void {
		$options = $this->configure( false );

		$result = SettingsSchema::process( array( 'tag_source' => 'proxy' ), $options, false );
		self::assertSame( 'proxy_unavailable', $result['errors']['tag_source'] );
		self::assertSame( 'direct', $result['settings']['tag_source'] );
		self::assertFalse( SettingsSchema::proxy_offered( $options ) );

		self::assertSame( 'edge', SettingsSchema::process( array( 'tag_source' => 'edge' ), $options, false )['settings']['tag_source'] );

		$options->save_contract( self::contract( true ), 1 );
		self::assertTrue( SettingsSchema::proxy_offered( $options ) );
		$result = SettingsSchema::process( array( 'tag_source' => 'proxy' ), $options, false );
		self::assertSame( array(), $result['errors'] );
		self::assertSame( 'proxy', $result['settings']['tag_source'] );
	}

	public function test_proxy_source_is_not_offered_once_the_capability_is_gone(): void {
		$options = $this->configure( true );
		$options->update( array( 'tag_source' => 'proxy' ) );
		$options->save_contract( self::contract( false ), 2 );

		self::assertFalse( SettingsSchema::proxy_offered( $options ) );
		$result = SettingsSchema::process( array( 'tag_source' => 'proxy' ), $options, false );
		self::assertSame( 'proxy_unavailable', $result['errors']['tag_source'] );
		self::assertSame( 'direct', SettingsSchema::process( array( 'tag_source' => 'direct' ), $options, false )['settings']['tag_source'] );
		self::assertSame( Options::TAG_DIRECT, $options->effective_tag_source() );
	}

	public function test_new_api_key_is_stored_encrypted_and_never_in_the_settings(): void {
		$options = $this->configure();

		$result = SettingsSchema::process( array( 'api_key_new' => '  ' . self::API_KEY . "\n" ), $options, false );

		self::assertSame( array(), $result['errors'] );
		self::assertSame( array( 'api_key_saved' ), $result['notices'] );
		self::assertSame( self::API_KEY, $options->api_key() );
		self::assertStringNotContainsString( self::API_KEY, (string) json_encode( $result ) );
		self::assertStringNotContainsString( self::API_KEY, (string) json_encode( $this->store->values ) );
		self::assertFalse( $this->store->autoload[ Options::API_KEY ] );
		foreach ( SettingsSchema::SECRET_KEYS as $key ) {
			self::assertArrayNotHasKey( $key, $result['settings'] );
		}
	}

	public function test_bad_api_key_is_refused_without_echo(): void {
		$options = $this->configure();

		$result = SettingsSchema::process( array( 'api_key_new' => 'ab12cd34.short' ), $options, false );
		self::assertSame( 'format', $result['errors']['api_key'] );
		self::assertSame( Options::SECRET_NONE, $options->api_key_state() );
		self::assertStringNotContainsString( 'short', SettingsSchema::error_message( 'api_key', 'format' ) );

		$result = SettingsSchema::process( array( 'api_key_new' => array( self::API_KEY ) ), $options, false );
		self::assertSame( 'format', $result['errors']['api_key'] );
		self::assertSame( Options::SECRET_NONE, $options->api_key_state() );
	}

	public function test_empty_secret_input_keeps_the_stored_secret(): void {
		$options = $this->configure();
		$options->set_api_key( self::API_KEY );

		$result = SettingsSchema::process( array( 'api_key_new' => '', 'site_id' => 'shop' ), $options, false );

		self::assertSame( array(), $result['errors'] );
		self::assertSame( array(), $result['notices'] );
		self::assertSame( self::API_KEY, $options->api_key() );
		self::assertSame( 'shop', $result['settings']['site_id'] );
	}

	public function test_clear_deletes_a_stored_secret(): void {
		$options = $this->configure();
		$options->set_api_key( self::API_KEY );
		$options->set_proxy_secret( self::PROXY_KEY );

		$result = SettingsSchema::process( array( 'api_key_clear' => '1', 'proxy_secret_clear' => '1' ), $options, false );

		self::assertSame( array( 'api_key_cleared', 'proxy_secret_cleared' ), $result['notices'] );
		self::assertSame( Options::SECRET_NONE, $options->api_key_state() );
		self::assertSame( Options::SECRET_NONE, $options->proxy_secret_state() );

		$again = SettingsSchema::process( array( 'api_key_clear' => '1' ), $options, false );
		self::assertSame( array(), $again['notices'] );
	}

	public function test_new_value_wins_over_clear(): void {
		$options = $this->configure();
		$options->set_proxy_secret( str_repeat( 'a', 43 ) );

		$result = SettingsSchema::process(
			array(
				'proxy_secret_new'   => self::PROXY_KEY,
				'proxy_secret_clear' => '1',
			),
			$options,
			false
		);

		self::assertSame( array( 'proxy_secret_saved' ), $result['notices'] );
		self::assertSame( self::PROXY_KEY, $options->proxy_secret() );
	}

	public function test_constant_secrets_cannot_be_replaced_or_cleared_from_the_form(): void {
		$this->constants[ Options::API_KEY_CONSTANT ]      = self::API_KEY;
		$this->constants[ Options::PROXY_SECRET_CONSTANT ] = 'invalid';
		$options = $this->configure();

		$result = SettingsSchema::process(
			array(
				'api_key_new'        => 'zz12cd34.' . str_repeat( 'Q', 43 ),
				'proxy_secret_clear' => '1',
			),
			$options,
			false
		);

		self::assertSame( 'constant', $result['errors']['api_key'] );
		self::assertSame( 'constant', $result['errors']['proxy_secret'] );
		self::assertArrayNotHasKey( Options::API_KEY, $this->store->values );
		self::assertSame( self::API_KEY, $options->api_key() );
	}

	public function test_unreadable_secret_can_be_entered_again(): void {
		$this->options( 'old-salt-material-from-before-the-change-0000' )->set_api_key( self::API_KEY );
		$options = $this->configure();
		self::assertSame( Options::SECRET_UNREADABLE, $options->api_key_state() );

		$result = SettingsSchema::process( array( 'api_key_new' => self::API_KEY ), $options, false );

		self::assertSame( array( 'api_key_saved' ), $result['notices'] );
		self::assertSame( Options::SECRET_STORED, $options->api_key_state() );
	}

	public function test_messages_exist_for_every_code(): void {
		foreach ( array( 'proxy_unavailable', 'constant', 'crypto', 'format', 'invalid' ) as $code ) {
			self::assertNotSame( '', SettingsSchema::error_message( 'api_key', $code ) );
		}
		self::assertStringContainsString( 'https', SettingsSchema::error_message( 'engine_url', 'invalid' ) );
		self::assertStringContainsString( 'Client site key', SettingsSchema::error_message( 'site_key', 'invalid' ) );
		foreach ( array( 'api_key_saved', 'api_key_cleared', 'proxy_secret_saved', 'proxy_secret_cleared', 'engine_changed' ) as $code ) {
			self::assertNotSame( '', SettingsSchema::notice_message( $code ), $code );
		}
		self::assertSame( '', SettingsSchema::notice_message( 'nope' ) );
	}
}

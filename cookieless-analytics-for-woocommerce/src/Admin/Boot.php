<?php
/**
 * Admin module: settings page, connection check, status, notices and privacy text.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Admin;

use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Support\Crypto;
use Infinitnet\CookielessAnalyticsWP\Support\Module;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use const Infinitnet\CookielessAnalyticsWP\PLUGIN_FILE;

/**
 * Listed in `Plugin::MODULES`. Registers its hooks only in admin requests (`is_admin()` also covers
 * `admin-post.php` and `options.php`), so the front end loads nothing of it.
 */
final class Boot implements Module {

	/**
	 * Shared services.
	 *
	 * @var Plugin|null
	 */
	private ?Plugin $plugin = null;

	/**
	 * The settings page.
	 *
	 * @var SettingsPage|null
	 */
	private ?SettingsPage $page = null;

	/**
	 * Registers hooks. Called once, on `plugins_loaded`.
	 *
	 * @param Plugin $plugin Shared services.
	 */
	public function register( Plugin $plugin ): void {
		if ( ! is_admin() ) {
			return;
		}
		$this->plugin = $plugin;
		$this->page   = new SettingsPage( $plugin );

		add_action( 'admin_menu', array( $this->page, 'add_menu' ) );
		add_action( 'admin_init', array( $this->page, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'register_privacy_text' ) );
		add_filter( 'option_page_capability_' . SettingsSchema::GROUP, array( $this->page, 'capability' ) );
		add_action( 'admin_post_' . SettingsPage::TEST_ACTION, array( $this->page, 'handle_test_connection' ) );
		add_action( 'wp_ajax_' . SettingsPage::RECHECK_ACTION, array( $this->page, 'ajax_proxy_recheck' ) );
		add_action( 'admin_enqueue_scripts', array( $this->page, 'enqueue' ) );
		add_action( 'admin_notices', array( $this, 'render_notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PLUGIN_FILE ), array( $this->page, 'action_links' ) );
	}

	/**
	 * The settings page, once registered.
	 *
	 * @return SettingsPage|null
	 */
	public function page(): ?SettingsPage {
		return $this->page;
	}

	/**
	 * Adds the suggested privacy policy text. Hook: `admin_init`. WordPress compares the registered texts on every
	 * admin request (`WP_Privacy_Policy_Content::text_change_check()`), so the text is registered on each one,
	 * AJAX included; it reads whether a proxy secret is stored without decrypting it.
	 */
	public function register_privacy_text(): void {
		if ( null === $this->plugin ) {
			return;
		}
		$options = $this->plugin->options();
		PrivacyText::register( (string) $options->get( 'engine_url' ), class_exists( 'WooCommerce' ), true === $options->get( 'skip_objected' ), (string) $options->get( 'optout_label_off' ), Options::TAG_PROXY === $options->configured_tag_source() );
	}

	/**
	 * Prints the notices of the current screen for users who can manage options. Hook: `admin_notices`.
	 */
	public function render_notices(): void {
		if ( null === $this->plugin || ! current_user_can( SettingsSchema::CAPABILITY ) ) {
			return;
		}
		$screen  = get_current_screen();
		$figures = $this->plugin->queue_figures();
		$notices = Notices::collect(
			$this->plugin->options(),
			null === $figures ? null : $figures->figures(),
			$this->plugin->clock()->now(),
			'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ),
			class_exists( 'WooCommerce' ),
			Crypto::available()
		);
		Notices::render( Notices::for_screen( $notices, null === $screen ? '' : (string) $screen->id ), SettingsPage::url( SettingsSchema::TAB_STATUS ) );
	}
}

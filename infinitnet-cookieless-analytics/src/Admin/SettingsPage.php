<?php
/**
 * The settings page under Settings.
 *
 * @package CookielessAnalyticsWP
 */

declare( strict_types=1 );

namespace Infinitnet\CookielessAnalyticsWP\Admin;

use Infinitnet\CookielessAnalyticsWP\Plugin;
use Infinitnet\CookielessAnalyticsWP\Proxy\Boot as ProxyBoot;
use Infinitnet\CookielessAnalyticsWP\Support\Options;
use Infinitnet\CookielessAnalyticsWP\Support\QueueControl;
use const Infinitnet\CookielessAnalyticsWP\PLUGIN_FILE;
use const Infinitnet\CookielessAnalyticsWP\VERSION;

/**
 * One page under Settings, per site, for users with `manage_options`. Tabs: Connection, Script, Store, Privacy,
 * Status. Each tab is its own form to `options.php` through the Settings API (`register_setting()`,
 * `settings_fields()`, `do_settings_sections()`), so the nonce, the capability check and the sanitize callback of
 * WordPress apply. The "Test connection" button posts to `admin-post.php` with its own nonce and the same
 * capability. While the engine has not yet confirmed a new proxy secret, the page script repeats the proxy check
 * through `admin-ajax.php` (own nonce, same capability) and shows its progress; ConnectionCheck bounds the
 * repeats to about a minute.
 *
 * Secret inputs are always rendered empty; the page shows only where a secret comes from and the 8 character
 * prefix of the API key. The small admin script and style are printed inline from `assets/admin/`, so the page
 * requests no file whose path a content blocker could match.
 */
final class SettingsPage {

	/** Action of the "Test connection" button on `admin-post.php`, also its nonce action. */
	public const TEST_ACTION = 'cawp_test_connection';

	/** AJAX action that repeats a pending proxy check, also its nonce action. */
	public const RECHECK_ACTION = 'cawp_proxy_recheck';

	/** Script and style handle of the page. */
	public const HANDLE = 'cawp-admin';

	/**
	 * Shared services.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Hook suffix of the page, set by add_menu().
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Messages already added in this request, so a second run of the sanitize callback adds none twice.
	 *
	 * @var array<string, true>
	 */
	private array $reported = array();

	/**
	 * Receives settings messages: code, text and type.
	 *
	 * @var \Closure(string, string, string): void
	 */
	private \Closure $reporter;

	/**
	 * Constructor.
	 *
	 * @param Plugin        $plugin   Shared services.
	 * @param \Closure|null $reporter Receiver of settings messages, for tests; defaults to add_settings_error(),
	 *                                which only exists in admin requests.
	 */
	public function __construct( Plugin $plugin, ?\Closure $reporter = null ) {
		$this->plugin   = $plugin;
		$this->reporter = $reporter ?? static function ( string $code, string $message, string $type ): void {
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error( SettingsSchema::GROUP, $code, $message, $type );
			}
		};
	}

	/**
	 * Adds the page under Settings. Hook: `admin_menu`.
	 */
	public function add_menu(): void {
		$hook       = add_options_page(
			__( 'Cookieless Analytics', 'infinitnet-cookieless-analytics' ),
			__( 'Cookieless Analytics', 'infinitnet-cookieless-analytics' ),
			SettingsSchema::CAPABILITY,
			SettingsSchema::PAGE,
			array( $this, 'render' )
		);
		$this->hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Registers the setting, one section per tab and every field. Hook: `admin_init`.
	 */
	public function register_settings(): void {
		register_setting(
			SettingsSchema::GROUP,
			Options::SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'show_in_rest'      => false,
				'default'           => Options::defaults(),
			)
		);
		$texts         = SettingsSchema::texts();
		$proxy_offered = SettingsSchema::proxy_offered( $this->plugin->options() );
		foreach ( SettingsSchema::TABS as $tab ) {
			add_settings_section( 'cawp_' . $tab, '', '__return_false', 'cawp_' . $tab );
			foreach ( SettingsSchema::tab_fields( $tab ) as $key ) {
				if ( in_array( $key, SettingsSchema::PROXY_FIELDS, true ) && ! $proxy_offered ) {
					continue;
				}
				$args = array(
					'key'       => $key,
					'label_for' => 'secret' === SettingsSchema::FIELDS[ $key ]['control'] ? 'cawp-' . $key . '-new' : 'cawp-' . $key,
				);
				if ( in_array( $key, SettingsSchema::PROXY_FIELDS, true ) ) {
					$args['class'] = 'cawp-proxy-row';
				}
				add_settings_field( 'cawp_' . $key, esc_html( $texts[ $key ]['label'] ), array( $this, 'render_field' ), 'cawp_' . $tab, 'cawp_' . $tab, $args );
			}
		}
	}

	/**
	 * Capability for saving through `options.php`. Hook: `option_page_capability_cawp`.
	 *
	 * @return string
	 */
	public function capability(): string {
		return SettingsSchema::CAPABILITY;
	}

	/**
	 * Sanitize callback of the setting: cleans the submitted tab, stores its secrets and reports problems.
	 *
	 * @param mixed $input Submitted value.
	 * @return array<string, mixed> Settings to store.
	 */
	public function sanitize( mixed $input ): array {
		$options = $this->plugin->options();
		$had     = null !== $options->contract();
		$result  = SettingsSchema::process( $input, $options, Plugin::allow_local() );

		if ( $result['engine_changed'] && $had ) {
			// Discovered paths and the proxy check belong to the old engine; the tag waits for a new test.
			$options->clear_contract();
			$this->report( 'engine_changed', SettingsSchema::notice_message( 'engine_changed' ), 'warning' );
		}
		foreach ( $result['errors'] as $field => $code ) {
			$this->report( 'error_' . $field, SettingsSchema::error_message( $field, $code ), 'error' );
		}
		foreach ( $result['notices'] as $code ) {
			$this->report( $code, SettingsSchema::notice_message( $code ), 'success' );
		}
		return $result['settings'];
	}

	/**
	 * Prints the page. Callback of add_options_page().
	 */
	public function render(): void {
		if ( ! current_user_can( SettingsSchema::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage these settings.', 'infinitnet-cookieless-analytics' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only: picks the tab to show.
		$tab     = SettingsSchema::tab( isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '' );
		$options = $this->plugin->options();

		echo '<div class="wrap cawp-settings">';
		printf( '<h1>%s</h1>', esc_html__( 'Cookieless Analytics', 'infinitnet-cookieless-analytics' ) );
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Settings sections', 'infinitnet-cookieless-analytics' ) . '">';
		foreach ( SettingsSchema::tab_titles() as $name => $title ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( self::url( $name ) ),
				$name === $tab ? ' nav-tab-active' : '',
				$name === $tab ? ' aria-current="page"' : '',
				esc_html( $title )
			);
		}
		echo '</nav>';

		switch ( $tab ) {
			case SettingsSchema::TAB_CONNECTION:
				$this->render_form( $tab );
				$this->render_discovered( $options );
				$this->render_last_check();
				$this->render_test_button( $tab );
				break;
			case SettingsSchema::TAB_SCRIPT:
				printf( '<p>%s</p>', esc_html__( 'Outbound links, downloads, forms, screen width, link rules and privacy signals are set in the engine\'s Settings and apply to every site that loads its script. This page has no controls for them.', 'infinitnet-cookieless-analytics' ) );
				$this->render_form( $tab );
				$this->render_snippet( $options );
				break;
			case SettingsSchema::TAB_STORE:
				if ( ! class_exists( 'WooCommerce' ) ) {
					printf( '<div class="notice notice-info inline"><p>%s</p></div>', esc_html__( 'WooCommerce is not active. These settings apply once it is.', 'infinitnet-cookieless-analytics' ) );
				}
				$this->render_form( $tab );
				break;
			case SettingsSchema::TAB_PRIVACY:
				printf(
					'<p>%1$s <a href="%2$s">%3$s</a></p>',
					esc_html__( 'A suggested text for your privacy policy is in the privacy policy guide.', 'infinitnet-cookieless-analytics' ),
					esc_url( admin_url( 'options-privacy.php?tab=policyguide' ) ),
					esc_html__( 'Open the guide', 'infinitnet-cookieless-analytics' )
				);
				$this->render_form( $tab );
				break;
			default:
				$figures = $this->plugin->queue_figures();
				$control = $this->plugin->queue_control();
				$now     = $this->plugin->clock()->now();
				$last    = self::last_check( $now );
				$proxy   = $this->plugin->module( ProxyBoot::class );
				$this->render_queue_result();
				StatusPanel::render( StatusPanel::rows( $options, null === $figures ? null : $figures->figures(), $last, $now, $proxy instanceof ProxyBoot ? $proxy->status_notes( $now ) : array() ) );
				$this->render_progress( $last, $now );
				$this->render_test_button( $tab );
				if ( null !== $control ) {
					printf( '<h2>%s</h2>', esc_html__( 'Order queue', 'infinitnet-cookieless-analytics' ) );
					StatusPanel::render( StatusPanel::send_test_rows( $control->last_test(), $now ) );
					$this->render_queue_buttons();
				}
				$this->render_form( $tab );
				break;
		}
		echo '</div>';
	}

	/**
	 * Prints one control. Callback of add_settings_field().
	 *
	 * @param array{key: string} $args Field arguments.
	 */
	public function render_field( array $args ): void {
		$key     = $args['key'];
		$options = $this->plugin->options();
		$value   = 'secret' === SettingsSchema::FIELDS[ $key ]['control'] ? null : $options->get( $key );
		$texts   = SettingsSchema::texts();
		$name    = Options::SETTINGS . '[' . $key . ']';
		$id      = 'cawp-' . $key;

		switch ( SettingsSchema::FIELDS[ $key ]['control'] ) {
			case 'checkbox':
				printf(
					'<input type="hidden" name="%1$s" value="0"><label for="%2$s"><input type="checkbox" id="%2$s" name="%1$s" value="1"%3$s> %4$s</label>',
					esc_attr( $name ),
					esc_attr( $id ),
					checked( true === $value, true, false ),
					esc_html( $texts[ $key ]['help'] )
				);
				return;
			case 'url':
				printf(
					'<input type="url" id="%1$s" name="%2$s" value="%3$s" class="regular-text code" placeholder="https://www.example.com" spellcheck="false" autocomplete="off">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value )
				);
				break;
			case 'text':
				printf(
					'<input type="text" id="%1$s" name="%2$s" value="%3$s" class="regular-text code" maxlength="%4$d" spellcheck="false" autocomplete="off">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value ),
					'site_key' === $key ? 20 : 32
				);
				break;
			case 'label':
				printf(
					'<input type="text" id="%1$s" name="%2$s" value="%3$s" class="regular-text" maxlength="64">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value )
				);
				break;
			case 'slugs':
				printf(
					'<input type="text" id="%1$s" name="%2$s" value="%3$s" class="regular-text code" spellcheck="false">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( implode( ', ', (array) $value ) )
				);
				break;
			case 'header':
				printf(
					'<input type="text" id="%1$s" name="%2$s" value="%3$s" class="regular-text code" maxlength="64" spellcheck="false" autocomplete="off">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value )
				);
				break;
			case 'cidrs':
				printf(
					'<input type="text" id="%1$s" name="%2$s" value="%3$s" class="large-text code" spellcheck="false" autocomplete="off">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( implode( ', ', (array) $value ) )
				);
				break;
			case 'roles':
				$this->render_roles( $name, $id, (array) $value );
				break;
			case 'radio':
				$this->render_tag_source( $name, $id, (string) $value );
				break;
			case 'secret':
				$this->render_secret( $key );
				break;
		}
		printf( '<p class="description">%1$s%2$s</p>', esc_html( $texts[ $key ]['help'] ), wp_kses_post( $this->guide_link( SettingsSchema::docs()[ $key ] ?? '' ) ) );
	}

	/**
	 * A link to a setup guide, opened in a new tab, or an empty string without a URL.
	 *
	 * @param string $url Absolute URL of the guide or of an anchor in it.
	 * @return string HTML, escaped.
	 */
	private function guide_link( string $url ): string {
		if ( '' === $url ) {
			return '';
		}
		return sprintf(
			' <a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span class="screen-reader-text"> %3$s</span></a>',
			esc_url( $url ),
			esc_html__( 'Setup guide', 'infinitnet-cookieless-analytics' ),
			esc_html__( '(opens in a new tab)', 'infinitnet-cookieless-analytics' )
		);
	}

	/**
	 * Handles the "Test connection" button. Hook: `admin_post_cawp_test_connection`.
	 */
	public function handle_test_connection(): void {
		wp_safe_redirect( $this->test_connection() );
		exit;
	}

	/**
	 * Checks capability and nonce, runs the connection check, keeps its result and returns where to go next.
	 *
	 * @return string URL of the settings page.
	 */
	public function test_connection(): string {
		if ( ! current_user_can( SettingsSchema::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage these settings.', 'infinitnet-cookieless-analytics' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::TEST_ACTION );
		$tab    = SettingsSchema::tab( isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '' );
		$check  = new ConnectionCheck( $this->plugin->options(), $this->plugin->http(), $this->plugin->clock() );
		$result = $check->run();
		set_transient( ConnectionCheck::TRANSIENT, $result, ConnectionCheck::TRANSIENT_TTL );
		// A passing API key step also resumes a paused order queue when the "Send test" key check passes.
		$control = $this->plugin->queue_control();
		if ( null !== $control && ConnectionCheck::OK === ( $result[ ConnectionCheck::STEP_API_KEY ]['status'] ?? '' ) ) {
			$control->probe();
		}
		return self::url( $tab );
	}

	/**
	 * Answers the page script's repeat of a pending proxy check. Hook: `wp_ajax_cawp_proxy_recheck`.
	 */
	public function ajax_proxy_recheck(): void {
		wp_send_json( $this->proxy_recheck() );
	}

	/**
	 * Checks capability and nonce, repeats a pending proxy check once when its pause has passed, keeps the result
	 * and describes it for the page script.
	 *
	 * @return array{done: bool, level: string, message: string, progress: string, wait: int}
	 */
	public function proxy_recheck(): array {
		if ( ! current_user_can( SettingsSchema::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage these settings.', 'infinitnet-cookieless-analytics' ), '', array( 'response' => 403 ) );
		}
		check_ajax_referer( self::RECHECK_ACTION, 'nonce' );
		$now  = $this->plugin->clock()->now();
		$last = self::last_check( $now );
		if ( null === $last ) {
			return array(
				'done'     => true,
				'level'    => StatusPanel::LEVEL_INFO,
				'message'  => '',
				'progress' => '',
				'wait'     => 0,
			);
		}
		if ( ConnectionCheck::is_pending( $last ) ) {
			$check = new ConnectionCheck( $this->plugin->options(), $this->plugin->http(), $this->plugin->clock() );
			$next  = $check->recheck_proxy( $last );
			if ( $next !== $last ) {
				set_transient( ConnectionCheck::TRANSIENT, $next, ConnectionCheck::TRANSIENT_TTL );
			}
			$last = $next;
		}
		// Rows follow ConnectionCheck::STEPS, so the proxy step is the third row.
		$rows = StatusPanel::check_rows( $last, $now );
		$done = ! ConnectionCheck::is_pending( $last );
		return array(
			'done'     => $done,
			'level'    => $rows[2]['level'],
			'message'  => $rows[2]['value'],
			'progress' => $done ? '' : ConnectionCheck::progress_text( $last, $now ),
			'wait'     => $done ? 0 : ConnectionCheck::next_wait( $last, $now ),
		);
	}

	/**
	 * Prints the inline style and script on this page only. Hook: `admin_enqueue_scripts`.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( '' === $this->hook || $hook_suffix !== $this->hook ) {
			return;
		}
		$dir = dirname( PLUGIN_FILE ) . '/assets/admin/';
		wp_register_style( self::HANDLE, false, array(), VERSION );
		wp_enqueue_style( self::HANDLE );
		wp_add_inline_style( self::HANDLE, self::read_asset( $dir . 'settings.css' ) );
		wp_register_script( self::HANDLE, false, array(), VERSION, true );
		wp_enqueue_script( self::HANDLE );
		wp_add_inline_script( self::HANDLE, self::read_asset( $dir . 'settings.js' ) );
	}

	/**
	 * Adds a "Settings" link to the plugin's row. Hook: `plugin_action_links_<basename>`.
	 *
	 * @param array<int|string, string> $links Existing links.
	 * @return array<int|string, string>
	 */
	public function action_links( array $links ): array {
		array_unshift( $links, sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::url( SettingsSchema::TAB_CONNECTION ) ), esc_html__( 'Settings', 'infinitnet-cookieless-analytics' ) ) );
		return $links;
	}

	/**
	 * URL of a tab.
	 *
	 * @param string $tab Tab name.
	 * @return string
	 */
	public static function url( string $tab ): string {
		return add_query_arg(
			array(
				'page' => SettingsSchema::PAGE,
				'tab'  => $tab,
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * The last connection check result, or null. A pending proxy check whose window closed long ago is final.
	 *
	 * @param int $now Current time.
	 * @return array|null
	 */
	public static function last_check( int $now ): ?array {
		$last = ConnectionCheck::clean( get_transient( ConnectionCheck::TRANSIENT ) );
		return null === $last ? null : ConnectionCheck::settle( $last, $now );
	}

	/**
	 * The snippet a consent tool can add when the plugin does not print the tag.
	 *
	 * @param Options $options  Settings.
	 * @param string  $home_url The site's home URL.
	 * @return string Empty while the connection is not set up.
	 */
	public static function snippet( Options $options, string $home_url ): string {
		$contract = $options->contract();
		$key      = (string) $options->get( 'site_key' );
		$origin   = (string) $options->get( 'engine_url' );
		if ( null === $contract || '' === $key || '' === $origin ) {
			return '';
		}
		if ( Options::TAG_EDGE === $options->get( 'tag_source' ) ) {
			$scheme = wp_parse_url( $home_url, PHP_URL_SCHEME );
			$host   = wp_parse_url( $home_url, PHP_URL_HOST );
			$port   = wp_parse_url( $home_url, PHP_URL_PORT );
			if ( ! is_string( $scheme ) || ! is_string( $host ) ) {
				return '';
			}
			$origin = strtolower( $scheme ) . '://' . strtolower( $host ) . ( is_int( $port ) ? ':' . $port : '' );
		}
		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- text shown in a textarea for copying, never printed as a tag.
		return '<script defer src="' . $origin . $contract->script_path . '?k=' . $key . '"></script>';
	}

	/**
	 * Prints the form of one tab.
	 *
	 * @param string $tab Tab name.
	 */
	private function render_form( string $tab ): void {
		if ( array() === SettingsSchema::tab_fields( $tab ) ) {
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '" class="cawp-form" autocomplete="off">';
		settings_fields( SettingsSchema::GROUP );
		do_settings_sections( 'cawp_' . $tab );
		submit_button();
		echo '</form>';
	}

	/**
	 * Prints the values of the last discovery answer.
	 *
	 * @param Options $options Settings.
	 */
	private function render_discovered( Options $options ): void {
		$contract = $options->contract();
		printf( '<h2>%s</h2>', esc_html__( 'Discovered from the engine', 'infinitnet-cookieless-analytics' ) );
		if ( null === $contract ) {
			printf( '<p>%s</p>', esc_html__( 'Nothing yet. Save the engine URL, then run Test connection.', 'infinitnet-cookieless-analytics' ) );
			return;
		}
		$rows = array(
			__( 'Script path', 'infinitnet-cookieless-analytics' ) => $contract->script_path,
			__( 'Event path', 'infinitnet-cookieless-analytics' )  => $contract->collect_path,
			__( 'Namespace', 'infinitnet-cookieless-analytics' )   => $contract->namespace,
			__( 'Proxy capability', 'infinitnet-cookieless-analytics' ) => $contract->supports_proxy() ? __( 'Yes', 'infinitnet-cookieless-analytics' ) : __( 'No', 'infinitnet-cookieless-analytics' ),
		);
		echo '<table class="form-table cawp-discovered" role="presentation"><tbody>';
		foreach ( $rows as $label => $value ) {
			printf( '<tr><th scope="row">%1$s</th><td><code>%2$s</code></td></tr>', esc_html( $label ), esc_html( $value ) );
		}
		echo '</tbody></table>';
	}

	/**
	 * Prints the last connection check.
	 */
	private function render_last_check(): void {
		$now  = $this->plugin->clock()->now();
		$last = self::last_check( $now );
		if ( null === $last ) {
			return;
		}
		printf( '<h2>%s</h2>', esc_html__( 'Last test', 'infinitnet-cookieless-analytics' ) );
		StatusPanel::render( StatusPanel::check_rows( $last, $now ) );
		$this->render_progress( $last, $now );
	}

	/**
	 * Prints the progress line of a pending proxy check. The page script repeats the check from there and updates
	 * the line; without the script the line says to test again in a minute.
	 *
	 * @param array|null $last Last result.
	 * @param int        $now  Current time.
	 */
	private function render_progress( ?array $last, int $now ): void {
		if ( null === $last || ! ConnectionCheck::is_pending( $last ) ) {
			return;
		}
		printf(
			'<p class="cawp-progress" role="status" aria-live="polite" data-cawp-recheck="%1$s" data-cawp-nonce="%2$s" data-cawp-wait="%3$d" data-cawp-failed="%4$s">%5$s</p><noscript><p>%6$s</p></noscript>',
			esc_url( admin_url( 'admin-ajax.php?action=' . self::RECHECK_ACTION ) ),
			esc_attr( wp_create_nonce( self::RECHECK_ACTION ) ),
			(int) ConnectionCheck::next_wait( $last, $now ),
			esc_attr__( 'The repeated check could not reach this site. Run Test connection again.', 'infinitnet-cookieless-analytics' ),
			esc_html( ConnectionCheck::progress_text( $last, $now ) ),
			esc_html__( 'Run Test connection again in a minute to see whether the engine accepted the proxy secret.', 'infinitnet-cookieless-analytics' )
		);
	}

	/**
	 * Prints the "Test connection" button.
	 *
	 * @param string $tab Tab to return to.
	 */
	private function render_test_button( string $tab ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cawp-test">';
		printf( '<input type="hidden" name="action" value="%s">', esc_attr( self::TEST_ACTION ) );
		printf( '<input type="hidden" name="tab" value="%s">', esc_attr( $tab ) );
		wp_nonce_field( self::TEST_ACTION );
		printf( '<p class="description">%s</p>', esc_html__( 'Reads the engine\'s discovery answer, checks the API key and, on engines with the proxy capability, the proxy secret. Save changes first.', 'infinitnet-cookieless-analytics' ) );
		submit_button( __( 'Test connection', 'infinitnet-cookieless-analytics' ), 'secondary', 'cawp-test-connection', false );
		echo '</form>';
	}

	/**
	 * Prints the "Send test" and "Retry failed" buttons of the order queue. Both post to `admin-post.php`, where the
	 * order module answers them (capability and nonce checked there) and redirects back with a result code.
	 */
	private function render_queue_buttons(): void {
		$buttons = array(
			QueueControl::SEND_TEST_ACTION => array(
				__( 'Send test', 'infinitnet-cookieless-analytics' ),
				__( 'Sends one event with a reserved name to the keyed endpoint. The engine rejects it without storing anything, which proves the API key, its scope and the site. A pass resumes a paused queue.', 'infinitnet-cookieless-analytics' ),
			),
			QueueControl::RETRY_ACTION     => array(
				__( 'Retry failed', 'infinitnet-cookieless-analytics' ),
				__( 'Puts the failed entries back in the queue for the next run.', 'infinitnet-cookieless-analytics' ),
			),
		);
		foreach ( $buttons as $action => $button ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cawp-queue-action">';
			printf( '<input type="hidden" name="action" value="%s">', esc_attr( $action ) );
			wp_nonce_field( $action );
			printf( '<p class="description">%s</p>', esc_html( $button[1] ) );
			submit_button( $button[0], 'secondary', 'cawp-' . str_replace( '_', '-', $action ), false );
			echo '</form>';
		}
	}

	/**
	 * Prints the result of a queue button after its redirect (`cawp_queue` in the address).
	 */
	private function render_queue_result(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only: a result code, matched against fixed values.
		$code    = isset( $_GET[ QueueControl::RESULT_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ QueueControl::RESULT_ARG ] ) ) : '';
		$message = self::queue_result_message( $code );
		if ( '' === $message['text'] ) {
			return;
		}
		printf( '<div class="notice notice-%1$s inline" role="status"><p>%2$s</p></div>', esc_attr( $message['type'] ), esc_html( $message['text'] ) );
	}

	/**
	 * Text and notice type of a queue button result code.
	 *
	 * @param string $code `test_ok`, `test_failed`, `not_ready` or `retried_<n>`.
	 * @return array{type: string, text: string} Empty text for an unknown code.
	 */
	public static function queue_result_message( string $code ): array {
		if ( 'test_ok' === $code ) {
			return array(
				'type' => 'success',
				'text' => __( 'Send test passed: the engine accepted the API key, its scope and the site. A paused queue runs again.', 'infinitnet-cookieless-analytics' ),
			);
		}
		if ( 'test_failed' === $code ) {
			return array(
				'type' => 'error',
				'text' => __( 'Send test failed. The row "Last send test" shows the answer; check the Connection tab.', 'infinitnet-cookieless-analytics' ),
			);
		}
		if ( 'not_ready' === $code ) {
			return array(
				'type' => 'error',
				'text' => __( 'The order queue is not ready: its table could not be created.', 'infinitnet-cookieless-analytics' ),
			);
		}
		if ( 1 === preg_match( '/^retried_(\d{1,9})$/D', $code, $m ) ) {
			$n = (int) $m[1];
			return array(
				'type' => 0 === $n ? 'info' : 'success',
				/* translators: %s: number of entries. */
				'text' => 0 === $n ? __( 'No failed entries to retry.', 'infinitnet-cookieless-analytics' ) : sprintf( _n( '%s failed entry is back in the queue.', '%s failed entries are back in the queue.', $n, 'infinitnet-cookieless-analytics' ), (string) $n ),
			);
		}
		return array(
			'type' => 'info',
			'text' => '',
		);
	}

	/**
	 * Prints the snippet to copy while the plugin does not print the tag.
	 *
	 * @param Options $options Settings.
	 */
	private function render_snippet( Options $options ): void {
		$snippet = self::snippet( $options, home_url( '/' ) );
		if ( '' === $snippet ) {
			return;
		}
		printf(
			'<div class="cawp-snippet"%1$s><h2>%2$s</h2><p>%3$s</p><textarea class="large-text code" rows="2" readonly>%4$s</textarea></div>',
			true === $options->get( 'print_tag' ) ? ' hidden' : '',
			esc_html__( 'Script tag to copy', 'infinitnet-cookieless-analytics' ),
			esc_html__( 'Add this tag through your consent tool. It holds only the public client site key.', 'infinitnet-cookieless-analytics' ),
			esc_textarea( $snippet )
		);
	}

	/**
	 * Prints the role checkboxes. A hidden empty entry keeps the key in the form when no box is checked.
	 *
	 * @param string   $name  Input name.
	 * @param string   $id    Base id.
	 * @param string[] $value Selected role slugs.
	 */
	private function render_roles( string $name, string $id, array $value ): void {
		$roles = wp_roles()->get_names();
		foreach ( $value as $slug ) {
			if ( ! isset( $roles[ $slug ] ) ) {
				$roles[ $slug ] = $slug;
			}
		}
		printf( '<fieldset id="%1$s"><input type="hidden" name="%2$s[]" value="">', esc_attr( $id ), esc_attr( $name ) );
		foreach ( $roles as $slug => $label ) {
			printf(
				'<label class="cawp-choice"><input type="checkbox" name="%1$s[]" value="%2$s"%3$s> %4$s</label><br>',
				esc_attr( $name ),
				esc_attr( (string) $slug ),
				checked( in_array( (string) $slug, $value, true ), true, false ),
				esc_html( translate_user_role( (string) $label ) )
			);
		}
		echo '</fieldset>';
	}

	/**
	 * Prints the tag source choice. The proxy choice can only be picked when the last discovery answer reports the
	 * proxy capability. Without it, a proxy choice stored earlier is shown disabled and the direct choice is
	 * checked, so saving the tab stores what is in effect.
	 *
	 * @param string $name  Input name.
	 * @param string $id    Base id.
	 * @param string $value Chosen source.
	 */
	private function render_tag_source( string $name, string $id, string $value ): void {
		$options  = $this->plugin->options();
		$contract = $options->contract();
		$paths    = null === $contract ? array( '', '' ) : array( $contract->script_path, $contract->collect_path );
		$notes    = array(
			Options::TAG_DIRECT => __( 'The browser loads the script from the engine and posts there. No WordPress request is involved.', 'infinitnet-cookieless-analytics' ),
			Options::TAG_EDGE   => '' === $paths[0]
				? __( 'Route the script path and the event path on this site\'s domain to the engine first, then choose this.', 'infinitnet-cookieless-analytics' )
				/* translators: 1: script path, 2: event path. */
				: sprintf( __( 'Route %1$s and %2$s on this site\'s domain to the engine first, then choose this. The visitor\'s address must survive the hop.', 'infinitnet-cookieless-analytics' ), $paths[0], $paths[1] ),
			Options::TAG_PROXY  => __( 'WordPress forwards page views with the proxy secret. Only for a site at the domain root whose web server passes the event path to WordPress; every page view then costs at least two uncached PHP requests.', 'infinitnet-cookieless-analytics' ),
		);
		$choices  = SettingsSchema::tag_source_labels();
		$offered  = SettingsSchema::proxy_offered( $options );
		$stranded = ! $offered && Options::TAG_PROXY === $value;
		if ( ! $offered ) {
			unset( $choices[ Options::TAG_PROXY ] );
			if ( $stranded ) {
				$value = Options::TAG_DIRECT;
			}
		}
		printf( '<fieldset id="%s">', esc_attr( $id ) );
		foreach ( $choices as $choice => $label ) {
			printf(
				'<label class="cawp-choice"><input type="radio" name="%1$s" value="%2$s"%3$s data-cawp-source> %4$s</label><p class="description cawp-choice-note">%5$s%6$s</p>',
				esc_attr( $name ),
				esc_attr( $choice ),
				checked( $value, $choice, false ),
				esc_html( $label ),
				esc_html( $notes[ $choice ] ),
				wp_kses_post( $this->guide_link( SettingsSchema::tag_source_docs()[ $choice ] ?? '' ) )
			);
		}
		if ( $stranded ) {
			printf(
				'<label class="cawp-choice"><input type="radio" disabled> %1$s</label><p class="description cawp-choice-note">%2$s</p>',
				esc_html( SettingsSchema::tag_source_labels()[ Options::TAG_PROXY ] ),
				esc_html__( 'Not available: the last discovery answer has no proxy capability, so the tag loads directly from the engine. Save to keep the direct choice, or run Test connection again.', 'infinitnet-cookieless-analytics' )
			);
		} elseif ( ! $offered ) {
			printf( '<p class="description">%s</p>', esc_html__( 'This site, through WordPress: offered once Test connection finds an engine with the proxy capability (1.4.0 or newer).', 'infinitnet-cookieless-analytics' ) );
		}
		echo '</fieldset>';
	}

	/**
	 * Prints a secret: where it comes from and an empty input to replace it. The value is never printed.
	 *
	 * @param string $key `api_key` or `proxy_secret`.
	 */
	private function render_secret( string $key ): void {
		$options = $this->plugin->options();
		$is_api  = 'api_key' === $key;
		$state   = $is_api ? $options->api_key_state() : $options->proxy_secret_state();
		$name    = Options::SETTINGS . '[' . $key . '_new]';
		$clear   = Options::SETTINGS . '[' . $key . '_clear]';

		printf( '<p class="cawp-secret-state">%s</p>', esc_html( StatusPanel::secret_text( $state, $is_api ? $options->api_key_prefix() : '' ) ) );
		if ( Options::SECRET_CONSTANT === $state || Options::SECRET_INVALID_CONSTANT === $state ) {
			return;
		}
		printf(
			'<input type="password" id="%1$s" name="%2$s" value="" class="regular-text code" autocomplete="new-password" spellcheck="false" placeholder="%3$s">',
			esc_attr( 'cawp-' . $key . '-new' ),
			esc_attr( $name ),
			esc_attr( Options::SECRET_NONE === $state ? __( 'Paste here', 'infinitnet-cookieless-analytics' ) : __( 'Paste a new value to replace it', 'infinitnet-cookieless-analytics' ) )
		);
		if ( Options::SECRET_NONE !== $state ) {
			printf(
				'<br><label class="cawp-choice"><input type="checkbox" name="%1$s" value="1" data-cawp-clear="%2$s"> %3$s</label>',
				esc_attr( $clear ),
				esc_attr( 'cawp-' . $key . '-new' ),
				esc_html( $is_api ? __( 'Delete the stored API key', 'infinitnet-cookieless-analytics' ) : __( 'Delete the stored proxy secret', 'infinitnet-cookieless-analytics' ) )
			);
		}
	}

	/**
	 * Adds a settings message once per request.
	 *
	 * @param string $code    Message code.
	 * @param string $message Text.
	 * @param string $type    `error`, `warning`, `success` or `info`.
	 */
	private function report( string $code, string $message, string $type ): void {
		if ( '' === $message || isset( $this->reported[ $code ] ) ) {
			return;
		}
		$this->reported[ $code ] = true;
		( $this->reporter )( 'cawp_' . $code, $message, $type );
	}

	/**
	 * Reads a file of the plugin's admin assets.
	 *
	 * @param string $path Absolute path inside the plugin.
	 * @return string Empty when it cannot be read.
	 */
	private static function read_asset( string $path ): string {
		if ( ! is_readable( $path ) ) {
			return '';
		}
		$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file of the plugin, printed inline.
		return false === $content ? '' : $content;
	}
}

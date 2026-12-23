<?php
/**
 * The email log admin screen (checkpoint 1E).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Admin;

use Closure;
use InvalidArgumentException;
use WPVibes\WPMailLog\Infrastructure\WordPress\LogCsv;

/**
 * Registers the v1.1.6 menu, screen ID, `wml/nav_links` top bar and shared
 * stylesheet, and loads the React admin (admin/src) on its own screens only:
 * the email log, and the old-log screen (D36) while the old table exists.
 *
 * The app talks to `wml/v2` through the WordPress-provided api-fetch, which
 * sends the REST nonce; every route checks `manage_options` itself. Stored
 * email HTML is never put into this page: the preview is a separate,
 * sandboxed document (PreviewDocument) loaded in an iframe.
 */
final class AdminPage {

	public const SLUG       = 'wp-mail-log';
	public const SCREEN     = 'toplevel_page_wp-mail-log';
	public const SCRIPT     = 'wml-admin-app';
	public const ROOT_ID    = 'wml-admin-root';
	public const CAPABILITY = 'manage_options';

	public const OLD_LOG_SLUG    = 'wp-mail-log-old-log';
	public const OLD_LOG_SCREEN  = 'wp-mail-log_page_wp-mail-log-old-log';
	public const OLD_LOG_ROOT_ID = 'wml-old-log-root';

	/**
	 * The Settings screen (Phase 2). The slug is the one v1.1.6 reserved for
	 * its unused settings page, so the screen ID matches the existing
	 * `wml/nav_links` entry and the top bar shows on it.
	 */
	public const SETTINGS_SLUG    = 'wpv-wpml-settings';
	public const SETTINGS_SCREEN  = 'wp-mail-log_page_wpv-wpml-settings';
	public const SETTINGS_ROOT_ID = 'wml-settings-root';

	/**
	 * Whether the app bundle could not be loaded on this request.
	 *
	 * @var bool
	 */
	private bool $missing_build = false;

	/**
	 * Whether the old table exists (D36).
	 *
	 * @var Closure(): bool
	 */
	private Closure $old_log_exists;

	/**
	 * Creates the page.
	 *
	 * @param string                 $plugin_dir     Plugin directory, without a trailing slash.
	 * @param string                 $plugin_url     Plugin URL, with a trailing slash.
	 * @param (Closure(): bool)|null $old_log_exists Whether the old table exists; never by default.
	 */
	public function __construct(
		private readonly string $plugin_dir,
		private readonly string $plugin_url,
		?Closure $old_log_exists = null,
	) {
		$this->old_log_exists = $old_log_exists ?? static fn(): bool => false;
	}

	/**
	 * URL of the old-log screen.
	 */
	public static function old_log_url(): string {
		return admin_url( 'admin.php?page=' . self::OLD_LOG_SLUG );
	}

	/**
	 * Hooks the menu, assets and top bar.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_head', array( $this, 'hide_old_log_entry' ) );
		add_action( 'in_admin_header', array( $this, 'top_bar' ) );
	}

	/**
	 * The v1.1.6 menu: same slug, capability, icon and position.
	 */
	public function menu(): void {
		add_menu_page(
			__( 'WP Mail Log', 'wpv-wml' ),
			__( 'WP Mail Log', 'wpv-wml' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-email-alt',
			25
		);
		add_submenu_page( self::SLUG, __( 'WP Mail Logs', 'wpv-wml' ), __( 'Email Logs', 'wpv-wml' ), self::CAPABILITY, self::SLUG, array( $this, 'render' ), 1 );
		// Always registered, so the wizard's address keeps working once the old
		// table is gone (its Done step, after a reload); hide_old_log_entry()
		// then takes it out of the menu everywhere else.
		add_submenu_page( self::SLUG, __( 'Migrate old table', 'wpv-wml' ), __( 'Migrate old table', 'wpv-wml' ), self::CAPABILITY, self::OLD_LOG_SLUG, array( $this, 'render_old_log' ), 2 );
		add_submenu_page( self::SLUG, __( 'WP Mail Log Settings', 'wpv-wml' ), __( 'Settings', 'wpv-wml' ), self::CAPABILITY, self::SETTINGS_SLUG, array( $this, 'render_settings' ), 3 );
	}

	/**
	 * Takes "Migrate old table" out of the menu when there is no old table,
	 * except on the wizard itself. Runs on admin_head: after WordPress has
	 * checked access to the current page, before it prints the menu.
	 */
	public function hide_old_log_entry(): void {
		$screen = get_current_screen();
		if ( ( null !== $screen && self::OLD_LOG_SCREEN === $screen->id ) || ( $this->old_log_exists )() ) {
			return;
		}
		remove_submenu_page( self::SLUG, self::OLD_LOG_SLUG );
	}

	/**
	 * The shared stylesheet on every admin screen (v1.1.6); the app on its own screen only.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue( string $hook_suffix ): void {
		wp_enqueue_style( 'wml-admin-style', $this->plugin_url . 'assets/css/admin.css', array(), $this->version() );
		if ( ! in_array( $hook_suffix, array( self::SCREEN, self::OLD_LOG_SCREEN, self::SETTINGS_SCREEN ), true ) || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		try {
			$manifest = AssetManifest::from_file( $this->plugin_dir . '/admin/build/index.asset.php' );
		} catch ( InvalidArgumentException ) {
			$this->missing_build = true;
			return;
		}

		wp_enqueue_script( self::SCRIPT, $this->plugin_url . 'admin/build/index.js', $manifest->dependencies, $manifest->version, true );
		wp_set_script_translations( self::SCRIPT, 'wpv-wml' );
		wp_add_inline_script(
			self::SCRIPT,
			'window.wmlAdmin = ' . wp_json_encode(
				array(
					'restRoot'    => esc_url_raw( rest_url( 'wml/v2/' ) ),
					'nonce'       => wp_create_nonce( 'wp_rest' ),
					'logUrl'      => esc_url_raw( admin_url( 'admin.php?page=' . self::SLUG ) ),
					'oldLogUrl'   => esc_url_raw( self::old_log_url() ),
					'hasOldTable' => ( $this->old_log_exists )(),
					'exportUrl'   => esc_url_raw( LogCsv::url() ),
					'userEmail'   => wp_get_current_user()->user_email,
					'today'       => wp_date( 'Y-m-d' ),
					'weekStart'   => $this->week_start(),
				)
			) . ';',
			'before'
		);
		wp_enqueue_style( 'wp-components' );
		if ( is_file( $this->plugin_dir . '/admin/build/style-index.css' ) ) {
			wp_enqueue_style( self::SCRIPT, $this->plugin_url . 'admin/build/style-index.css', array( 'wp-components' ), $manifest->version );
			wp_style_add_data( self::SCRIPT, 'rtl', 'replace' );
		}
	}

	/**
	 * The screen: the app's root element, or a notice when the bundle is missing.
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		echo '<div class="wrap wml-content-section">';
		if ( $this->missing_build ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The WP Mail Log screen could not be loaded: its files are missing. Reinstall the plugin.', 'wpv-wml' ) . '</p></div>';
		} else {
			echo '<div id="' . esc_attr( self::ROOT_ID ) . '"></div>';
			echo '<noscript><div class="notice notice-error"><p>' . esc_html__( 'The WP Mail Log screen needs JavaScript.', 'wpv-wml' ) . '</p></div></noscript>';
		}
		echo '</div>';
	}

	/**
	 * The old-log screen (D36): the app's root element, or a notice.
	 */
	public function render_old_log(): void {
		$this->render_root( self::OLD_LOG_ROOT_ID );
	}

	/**
	 * The Settings screen (Phase 2): the app's root element, or a notice.
	 */
	public function render_settings(): void {
		$this->render_root( self::SETTINGS_ROOT_ID );
	}

	/**
	 * A screen's root element, or a notice when the bundle is missing.
	 *
	 * @param string $root_id Root element ID.
	 */
	private function render_root( string $root_id ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		echo '<div class="wrap wml-content-section">';
		if ( $this->missing_build ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The WP Mail Log screen could not be loaded: its files are missing. Reinstall the plugin.', 'wpv-wml' ) . '</p></div>';
		} else {
			echo '<div id="' . esc_attr( $root_id ) . '"></div>';
			echo '<noscript><div class="notice notice-error"><p>' . esc_html__( 'The WP Mail Log screen needs JavaScript.', 'wpv-wml' ) . '</p></div></noscript>';
		}
		echo '</div>';
	}

	/**
	 * The v1.1.6 top bar on every screen `wml/nav_links` lists.
	 */
	public function top_bar(): void {
		$screen = get_current_screen();
		// phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Public v1.1.6 hook name.
		$nav = apply_filters(
			'wml/nav_links',
			array(
				self::SCREEN                         => array(
					'label'   => __( 'Email Logs', 'wpv-wml' ),
					'link'    => admin_url( 'admin.php?page=wp-mail-log' ),
					'top_nav' => true,
				),
				'wp-mail-log_page_wpv-wpml-settings' => array(
					'label'   => __( 'Settings', 'wpv-wml' ),
					'link'    => admin_url( 'admin.php?page=' . self::SETTINGS_SLUG ),
					'top_nav' => true,
				),
			)
		);
		// phpcs:enable
		if ( null === $screen || ( self::OLD_LOG_SCREEN !== $screen->id && ( ! is_array( $nav ) || ! isset( $nav[ $screen->id ] ) ) ) ) {
			return; // The old-log screen is not added to the public wml/nav_links list.
		}
		printf(
			'<div class="wml-topbar" role="region" aria-label="%4$s"><div class="wml-branding"><div class="wml-logo"><img src="%1$s" alt="" width="48" height="45" /></div><h2>%2$s</h2><span class="wml-version">%3$s</span></div></div>',
			esc_url( $this->plugin_url . 'assets/images/wp-mail-log-logo.svg' ),
			esc_html__( 'WP Mail Log', 'wpv-wml' ),
			esc_html( 'v ' . $this->version() ),
			esc_attr__( 'WP Mail Log', 'wpv-wml' )
		);
	}

	/**
	 * The plugin version from the main file's header, for cache busting and the top bar.
	 */
	private function version(): string {
		$file = $this->plugin_dir . '/wp-mail-log.php';
		if ( ! is_file( $file ) ) {
			return '';
		}
		$data = get_file_data( $file, array( 'version' => 'Version' ) );

		return (string) ( $data['version'] ?? '' );
	}

	/**
	 * The site's first day of the week, 0 (Sunday) to 6, for the date presets.
	 */
	private function week_start(): int {
		$day = get_option( 'start_of_week', 1 );
		return is_numeric( $day ) && (int) $day >= 0 && (int) $day <= 6 ? (int) $day : 1;
	}
}

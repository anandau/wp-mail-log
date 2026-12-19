<?php
/**
 * The email log admin screen (checkpoint 1E).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Admin;

use InvalidArgumentException;

/**
 * Registers the v1.1.6 menu, screen ID, `wml/nav_links` top bar and shared
 * stylesheet, and loads the React admin (admin/src) on its own screen only.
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

	/**
	 * Whether the app bundle could not be loaded on this request.
	 *
	 * @var bool
	 */
	private bool $missing_build = false;

	/**
	 * Creates the page.
	 *
	 * @param string $plugin_dir Plugin directory, without a trailing slash.
	 * @param string $plugin_url Plugin URL, with a trailing slash.
	 */
	public function __construct(
		private readonly string $plugin_dir,
		private readonly string $plugin_url,
	) {}

	/**
	 * Hooks the menu, assets and top bar.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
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
		add_submenu_page( self::SLUG, __( 'WP Mail Logs', 'wpv-wml' ), __( 'Emails Logs', 'wpv-wml' ), self::CAPABILITY, self::SLUG, array( $this, 'render' ), 1 );
	}

	/**
	 * The shared stylesheet on every admin screen (v1.1.6); the app on its own screen only.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue( string $hook_suffix ): void {
		wp_enqueue_style( 'wml-admin-style', $this->plugin_url . 'assets/css/admin.css', array(), $this->version() );
		if ( self::SCREEN !== $hook_suffix || ! current_user_can( self::CAPABILITY ) ) {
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
					'restRoot' => esc_url_raw( rest_url( 'wml/v2/' ) ),
					'nonce'    => wp_create_nonce( 'wp_rest' ),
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
					'link'    => admin_url( 'admin.php?page=wpv-wml-settings' ),
					'top_nav' => true,
				),
			)
		);
		// phpcs:enable
		if ( null === $screen || ! is_array( $nav ) || ! isset( $nav[ $screen->id ] ) ) {
			return;
		}
		printf(
			'<div class="wml-topbar"><div class="wml-branding"><div class="wml-logo"><img src="%1$s" alt="" width="48" height="45" /></div><h2>%2$s</h2><span class="wml-version">%3$s</span></div></div>',
			esc_url( $this->plugin_url . 'assets/images/wp-mail-log-logo.svg' ),
			esc_html__( 'WP Mail Log', 'wpv-wml' ),
			esc_html( 'v ' . $this->version() )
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
}

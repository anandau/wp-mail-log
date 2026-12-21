<?php
/**
 * The React admin screen (D04, checkpoint 1E).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Admin\AdminPage;

/**
 * The candidate side of AdminLifecycleParityTest::test_asset_scope: the
 * React bundle replaces the v1.1.6 Vue app (`log-js`, `WmlGlobalVar`) and
 * loads only on its own screen, for users who can manage options, with the
 * dependencies the build declares.
 *
 * @covers \WPVibes\WPMailLog\Admin\AdminPage
 * @group candidate
 */
final class D04AdminScreenTest extends CandidateTestCase {

	/**
	 * Boots the admin hooks.
	 */
	public function set_up(): void {
		parent::set_up();
		self::reset_asset_queues();
		$this->runtime->boot_admin();
	}

	/**
	 * Resets the screen.
	 */
	public function tear_down(): void {
		set_current_screen( 'front' );
		self::reset_asset_queues();
		parent::tear_down();
	}

	/**
	 * Fires admin_enqueue_scripts for a screen.
	 *
	 * @param string $screen Screen ID.
	 * @param string $hook   Hook suffix.
	 */
	private function enqueue( string $screen, string $hook ): void {
		set_current_screen( $screen );
		do_action( 'admin_enqueue_scripts', $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
	}

	/**
	 * The app loads on its screen with the build's dependencies and the v2 config; never the Vue app.
	 */
	public function test_app_loads_on_its_screen_only(): void {
		$this->enqueue( 'dashboard', 'index.php' );
		$this->assertFalse( wp_script_is( AdminPage::SCRIPT, 'enqueued' ) );

		$this->enqueue( AdminPage::SCREEN, AdminPage::SCREEN );
		$this->assertTrue( wp_script_is( AdminPage::SCRIPT, 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'log-js', 'enqueued' ), 'D04: the Vue app is replaced.' );

		$script   = wp_scripts()->registered[ AdminPage::SCRIPT ];
		$manifest = require dirname( __DIR__, 3 ) . '/admin/build/index.asset.php';
		$this->assertStringEndsWith( 'admin/build/index.js', (string) $script->src );
		$this->assertSame( $manifest['dependencies'], $script->deps );
		$this->assertSame( $manifest['version'], $script->ver );
		foreach ( array( 'react-jsx-runtime', 'wp-element', 'wp-components', 'wp-i18n', 'wp-api-fetch', 'wp-url' ) as $handle ) {
			$this->assertContains( $handle, $script->deps, $handle );
		}
		$this->assertTrue( wp_style_is( 'wp-components', 'enqueued' ) );
		$this->assertTrue( wp_style_is( AdminPage::SCRIPT, 'enqueued' ) );
		$this->assertStringEndsWith( 'admin/build/style-index.css', (string) wp_styles()->registered[ AdminPage::SCRIPT ]->src );

		$before = implode( "\n", (array) wp_scripts()->get_data( AdminPage::SCRIPT, 'before' ) );
		$this->assertStringContainsString( 'window.wmlAdmin = ', $before );
		$this->assertStringContainsString( (string) wp_json_encode( esc_url_raw( rest_url( 'wml/v2/' ) ) ), $before );
		$this->assertStringContainsString( '"nonce":', $before );
		$this->assertStringNotContainsString( 'WmlGlobalVar', $before );
	}

	/**
	 * A user without manage_options gets neither the app nor its config.
	 */
	/**
	 * Phase 2: the Settings screen loads the same bundle with the
	 * administrator's address for the test email, and renders its own root.
	 */
	public function test_settings_screen(): void {
		wp_update_user(
			array(
				'ID'         => self::$admin_id,
				'user_email' => 'site-admin@example.test',
			)
		);
		$this->enqueue( AdminPage::SETTINGS_SCREEN, AdminPage::SETTINGS_SCREEN );
		$this->assertTrue( wp_script_is( AdminPage::SCRIPT, 'enqueued' ) );
		$before = implode( "\n", (array) wp_scripts()->get_data( AdminPage::SCRIPT, 'before' ) );
		$this->assertStringContainsString( '"userEmail":"site-admin@example.test"', $before );

		$page = new AdminPage( dirname( __DIR__, 3 ), 'http://example.org/wp-content/plugins/wp-mail-log/' );
		ob_start();
		$page->render_settings();
		$this->assertStringContainsString( 'id="' . AdminPage::SETTINGS_ROOT_ID . '"', (string) ob_get_clean() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		ob_start();
		$page->render_settings();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_app_needs_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->enqueue( AdminPage::SCREEN, AdminPage::SCREEN );
		$this->assertFalse( wp_script_is( AdminPage::SCRIPT, 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'wml-admin-style', 'enqueued' ), 'The shared stylesheet is v1.1.6 behavior on every screen.' );

		$page = new AdminPage( dirname( __DIR__, 3 ), 'http://example.org/wp-content/plugins/wp-mail-log/' );
		ob_start();
		$page->render();
		$this->assertSame( '', ob_get_clean() );
	}

	/**
	 * The screen holds only the app's root element; no stored data is printed.
	 */
	public function test_screen_renders_the_root_element(): void {
		$page = new AdminPage( dirname( __DIR__, 3 ), 'http://example.org/wp-content/plugins/wp-mail-log/' );
		ob_start();
		$page->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<div id="wml-admin-root"></div>', $html );
		$this->assertStringContainsString( '<noscript>', $html );
	}

	/**
	 * A missing bundle fails closed: nothing is enqueued and the screen says so.
	 */
	public function test_missing_build_shows_a_notice(): void {
		$dir = get_temp_dir() . 'wml-no-build-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$page = new AdminPage( $dir, 'http://example.org/wp-content/plugins/wp-mail-log/' );
		set_current_screen( AdminPage::SCREEN );
		$page->enqueue( AdminPage::SCREEN );
		ob_start();
		$page->render();
		$html = (string) ob_get_clean();
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty temporary directory.

		$this->assertFalse( wp_script_is( AdminPage::SCRIPT, 'enqueued' ) );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringNotContainsString( 'wml-admin-root', $html );
	}
}

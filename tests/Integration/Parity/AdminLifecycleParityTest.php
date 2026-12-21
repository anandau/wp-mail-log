<?php
/**
 * Parity: admin menu, assets, navigation filter and table lifecycle.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Characterization of the legacy table.

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

/**
 * Pins the admin surface and lifecycle hooks of v1.1.6.
 *
 * @coversNothing
 * @group parity
 */
class AdminLifecycleParityTest extends ParityTestCase {

	/**
	 * Whether the current test ran real DDL and must restore the table.
	 *
	 * @var bool
	 */
	private bool $ran_ddl = false;

	/**
	 * Boots the admin hooks for every test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->ran_ddl = false;
		self::reset_asset_queues();
		$this->runtime->boot_admin();
	}

	/**
	 * After the rollback, restores the class-level table and version a DDL test changed.
	 */
	public function tear_down(): void {
		self::reset_asset_queues();
		parent::tear_down();
		if ( $this->ran_ddl ) {
			self::drop_legacy_table();
			delete_option( 'wml_db_version' );
			\WML\Classes\DbTable::create_db_table();
		}
	}

	/**
	 * Allows real DDL in this test. DDL commits the open transaction, so the
	 * test must not write anything else before it; tear_down restores the table.
	 */
	private function allow_ddl(): void {
		$this->ran_ddl = true;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * Top-level menu: slug, capability, icon and position.
	 *
	 * @group parity-1e
	 */
	public function test_admin_menu(): void {
		global $menu, $submenu;
		$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Fresh admin menu for this test.
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Fresh admin menu for this test.
		set_current_screen( 'dashboard' );

		do_action( 'admin_menu' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		$this->assertArrayHasKey( 25, $menu );
		$this->assertSame( 'WP Mail Log', $menu[25][0] );
		$this->assertSame( 'manage_options', $menu[25][1] );
		$this->assertSame( 'wp-mail-log', $menu[25][2] );
		$this->assertSame( 'dashicons-email-alt', $menu[25][6] );
		$this->assertSame( static::submenu_label(), $submenu['wp-mail-log'][0][0] );
	}

	/**
	 * The first submenu item's label: v1.1.6's "Emails Logs".
	 */
	protected static function submenu_label(): string {
		return 'Emails Logs';
	}

	/**
	 * Navigation through public hooks: the top bar renders on screens listed by
	 * wml/nav_links, which receives the two built-in links and may add more.
	 *
	 * @group parity-1e
	 */
	public function test_nav_links_filter(): void {
		$seen = array();
		add_filter(
			'wml/nav_links',
			static function ( array $nav ) use ( &$seen ): array {
				$seen             = array_keys( $nav );
				$nav['dashboard'] = array(
					'label'   => 'Extra',
					'link'    => 'https://example.test/',
					'top_nav' => true,
				);
				return $nav;
			}
		);

		$render = static function ( string $screen ): string {
			set_current_screen( $screen );
			ob_start();
			do_action( 'in_admin_header' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
			return (string) ob_get_clean();
		};

		$this->assertStringContainsString( 'wml-topbar', $render( 'toplevel_page_wp-mail-log' ) );
		$this->assertSame( array( 'toplevel_page_wp-mail-log', 'wp-mail-log_page_wpv-wpml-settings' ), $seen );
		$this->assertStringContainsString( 'wml-topbar', $render( 'dashboard' ), 'A filtered-in screen gets the top bar.' );
		$this->assertStringNotContainsString( 'wml-topbar', $render( 'edit-post' ) );
		set_current_screen( 'front' );
	}

	/**
	 * The plugin bootstrap registers capture on wp_mail at priority 10.
	 *
	 * @group parity-1b
	 * @group parity-change-d34
	 */
	public function test_bootstrap_registers_capture_at_priority_10(): void {
		$counts = array();
		foreach ( array( 9, 11 ) as $priority ) {
			add_filter(
				'wp_mail',
				function ( array $atts ) use ( &$counts, $priority ): array {
					$counts[ $priority ] = count( $this->rows() );
					return $atts;
				},
				$priority
			);
		}

		$this->assertTrue( wp_mail( 'one@example.test', 'S', 'M' ) );

		$this->assertSame(
			array(
				9  => 0,
				11 => 1,
			),
			$counts
		);
	}

	/**
	 * The shared admin stylesheet loads on every admin screen.
	 *
	 * @group parity-1e
	 */
	public function test_shared_stylesheet_on_every_screen(): void {
		foreach ( array(
			'dashboard'                 => 'index.php',
			'toplevel_page_wp-mail-log' => 'toplevel_page_wp-mail-log',
		) as $screen => $hook ) {
			wp_dequeue_style( 'wml-admin-style' );
			set_current_screen( $screen );
			do_action( 'admin_enqueue_scripts', $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
			$this->assertTrue( wp_style_is( 'wml-admin-style', 'enqueued' ), $screen );
			$this->assertStringEndsWith( 'assets/css/admin.css', (string) wp_styles()->registered['wml-admin-style']->src );
		}
		set_current_screen( 'front' );
	}

	/**
	 * The v1.1.6 Vue app (`log-js` with `WmlGlobalVar`) loads only on its own
	 * page. D04 replaces it with the React admin; the candidate is tested by
	 * tests/Integration/Candidate/D04AdminScreenTest.
	 *
	 * @group parity-1e
	 * @group parity-change-d04
	 */
	public function test_asset_scope(): void {
		set_current_screen( 'dashboard' );
		do_action( 'admin_enqueue_scripts', 'index.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$this->assertTrue( wp_style_is( 'wml-admin-style', 'enqueued' ) );
		$this->assertFalse( wp_script_is( 'log-js', 'enqueued' ) );

		set_current_screen( 'toplevel_page_wp-mail-log' );
		do_action( 'admin_enqueue_scripts', 'toplevel_page_wp-mail-log' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$this->assertTrue( wp_script_is( 'log-js', 'enqueued' ) );

		$data = (string) wp_scripts()->get_data( 'log-js', 'data' );
		foreach ( array( 'site_url', 'ajax_url', 'admin_url', 'rest_url', 'nonce', 'ajax_nonce', 'locale', 'date-formate', 'temp_date', 'settings', 'upload_dir' ) as $key ) {
			$this->assertStringContainsString( '"' . $key . '"', $data, "WmlGlobalVar.{$key}" );
		}
		set_current_screen( 'front' );
	}

	/**
	 * The plugins_loaded hook creates the table when wml_db_version differs from 1.1.
	 *
	 * @group parity-1b
	 * @group parity-change-d35
	 */
	public function test_table_created_on_version_mismatch(): void {
		global $wpdb;
		$this->allow_ddl();
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) );
		delete_option( 'wml_db_version' );

		do_action( 'plugins_loaded' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		$this->assertSame( self::table(), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table() ) ) );
		$this->assertSame( '1.1', get_option( 'wml_db_version' ) );
	}

	/**
	 * With wml_db_version 1.1 a missing table is not recreated.
	 *
	 * @group parity-1b
	 */
	public function test_table_not_recreated_when_version_matches(): void {
		global $wpdb;
		$this->allow_ddl();
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) );
		update_option( 'wml_db_version', '1.1' );

		do_action( 'plugins_loaded' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table() ) ) );
	}

	/**
	 * The cleanup callback is never hooked or scheduled, and nothing is registered for activation.
	 *
	 * @group parity-1b
	 */
	public function test_cleanup_is_never_registered(): void {
		update_option(
			'wpv_wml_settings',
			array(
				'deleteLogs' => true,
				'deleteDays' => 1,
			)
		);

		$this->assertFalse( has_action( 'wpv/wml/delete_logs' ) );
		$this->assertFalse( wp_next_scheduled( 'wpv/wml/delete_logs' ) );
		$this->assertFalse( has_action( 'activate_wp-mail-log/wp-mail-log.php' ) );
		$this->assertFalse( has_action( 'deactivate_wp-mail-log/wp-mail-log.php' ) );
	}
}

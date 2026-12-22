<?php
/**
 * D36: the old-log screen, its menu entry and the notice that links to it.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixtures in the disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Migration;

use WPVibes\WPMailLog\Admin\AdminPage;
use WPVibes\WPMailLog\Admin\OldLogNotice;
use WPVibes\WPMailLog\Bootstrap\StoreRuntime;
use WPVibes\WPMailLog\Domain\Migration\MigrationState;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyTableRemover;

/**
 * Checkpoint 1G-2 (docs/PHASE_1_PLAN.md).
 *
 * @covers \WPVibes\WPMailLog\Admin\AdminPage
 * @covers \WPVibes\WPMailLog\Admin\OldLogNotice
 * @group candidate
 * @group decision-d36
 */
final class OldLogScreenTest extends MigrationTestCase {

	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * Signs in an administrator.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	/**
	 * Resets the screen, menus and notice state.
	 */
	public function tear_down(): void {
		global $submenu;
		set_current_screen( 'front' );
		unset( $submenu[ AdminPage::SLUG ] );
		delete_option( LegacyTableRemover::REMOVAL_OPTION );
		parent::tear_down();
	}

	/**
	 * The page as Plugin builds it.
	 */
	private function page(): AdminPage {
		return new AdminPage( dirname( __DIR__, 3 ), 'http://example.org/wp-content/plugins/wp-mail-log/', fn(): bool => $this->legacy->exists() || $this->remover->cleanup_pending() );
	}

	/**
	 * Slugs of the plugin's submenu entries after admin_menu.
	 *
	 * @return list<string>
	 */
	private function submenu_slugs(): array {
		global $submenu;
		unset( $submenu[ AdminPage::SLUG ] );
		$page = $this->page();
		$page->menu();
		$page->hide_old_log_entry();

		return array_values( array_map( static fn( array $item ): string => (string) $item[2], $submenu[ AdminPage::SLUG ] ?? array() ) );
	}

	/**
	 * The notice HTML on a screen.
	 *
	 * @param string $screen Screen ID.
	 */
	private function notice( string $screen = 'dashboard' ): string {
		set_current_screen( $screen );
		ob_start();
		( new OldLogNotice( $this->overview, $this->remover ) )->render();

		return (string) ob_get_clean();
	}

	/**
	 * Dismisses the notice as the current user, as the admin-post handler does.
	 */
	private function dismiss(): void {
		( new OldLogNotice( $this->overview, $this->remover ) )->remember_dismissal();
	}

	/**
	 * F1 (PR #28 review): on a network, dismissing the notice on one site
	 * leaves it on the user's other sites, and leaves other users' notices.
	 *
	 * @group multisite
	 */
	public function test_dismissal_is_per_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs in the multisite CI job (WP_MULTISITE=1).' );
		}
		global $wpdb;
		$this->olds( 2 );
		$site_id = self::factory()->blog->create();
		add_user_to_blog( $site_id, $this->admin, 'administrator' );
		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );

		switch_to_blog( $site_id );
		$site_tables = array( self::table( StoreSchema::EMAILS ), self::table( StoreSchema::FAILURES ), self::table( StoreSchema::REPLAYS ), self::legacy_table() );
		try {
			delete_option( 'wml_db_version' );
			\WML\Classes\DbTable::wml_plugin_activated();
			$this->assertTrue( ( new StoreRuntime( $wpdb, dirname( __DIR__, 3 ) ) )->provisioner->provision( time() )->is_ready() );
			$this->olds( 3 );
			$this->overview->forget();
			$this->assertStringContainsString( 'has 3 emails', $this->notice(), 'Site B shows its own notice.' );

			restore_current_blog();
			$this->dismiss(); // On the main site.
			$this->assertSame( '', $this->notice(), 'Dismissed on the main site.' );

			switch_to_blog( $site_id );
			$this->assertStringContainsString( 'has 3 emails', $this->notice(), 'Still shown on site B.' );
		} finally {
			restore_current_blog();
			foreach ( $site_tables as $table ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			}
		}
		wp_set_current_user( $other );
		$this->overview->forget();
		$this->assertStringContainsString( 'has 2 emails', $this->notice(), 'Another administrator still sees it on the main site.' );
	}

	/**
	 * The menu entry exists while the old table does, and while a delete is unfinished.
	 */
	public function test_menu_entry_follows_the_old_table(): void {
		global $wpdb;
		$this->assertContains( AdminPage::OLD_LOG_SLUG, $this->submenu_slugs() );

		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::legacy_table() ) );
		$this->assertNotContains( AdminPage::OLD_LOG_SLUG, $this->submenu_slugs(), 'No old log, no entry.' );

		set_current_screen( AdminPage::OLD_LOG_SCREEN );
		$this->assertContains( AdminPage::OLD_LOG_SLUG, $this->submenu_slugs(), 'On the wizard itself the page stays, so a reload of its Done step works.' );
		set_current_screen( 'dashboard' );

		update_option( LegacyTableRemover::REMOVAL_OPTION, '2026-12-20 12:00:00', false );
		$this->assertContains( AdminPage::OLD_LOG_SLUG, $this->submenu_slugs(), 'An unfinished delete keeps the screen reachable.' );
	}

	/**
	 * Only manage_options users get the entry.
	 */
	public function test_menu_entry_needs_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertNotContains( AdminPage::OLD_LOG_SLUG, $this->submenu_slugs() );
	}

	/**
	 * The screen loads the shared bundle and prints only its root element.
	 */
	public function test_screen_loads_the_app_into_its_root(): void {
		$page = $this->page();
		set_current_screen( AdminPage::OLD_LOG_SCREEN );
		$page->enqueue( AdminPage::OLD_LOG_SCREEN );
		$this->assertTrue( wp_script_is( AdminPage::SCRIPT, 'enqueued' ) );
		$config = implode( "\n", (array) wp_scripts()->get_data( AdminPage::SCRIPT, 'before' ) );
		$this->assertStringContainsString( 'page=wp-mail-log-old-log', str_replace( '\\/', '/', $config ) );

		ob_start();
		$page->render_old_log();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<div id="wml-old-log-root"></div>', $html );
		$this->assertStringNotContainsString( 'example.test', $html, 'No stored data is printed.' );
		wp_dequeue_script( AdminPage::SCRIPT );
	}

	/**
	 * The notice shows on its screens while old emails are not copied, with the count and links.
	 */
	public function test_notice_shows_while_old_emails_are_not_copied(): void {
		$this->olds( 3 );

		$html = $this->notice();
		$this->assertStringContainsString( 'has 3 emails that are not in the new table yet', $html );
		$this->assertStringContainsString( 'page=wp-mail-log-old-log', $html );
		$this->assertStringContainsString( 'action=' . OldLogNotice::DISMISS_ACTION, $html );
		$this->assertStringContainsString( '_wpnonce=', $html );
		$this->assertNotSame( '', $this->notice( 'plugins' ) );
		$this->assertNotSame( '', $this->notice( AdminPage::SCREEN ) );
		$this->assertSame( '', $this->notice( 'edit-post' ), 'Not on unrelated screens.' );
	}

	/**
	 * No notice once everything is copied, without an old table, for editors, or once dismissed.
	 */
	public function test_notice_is_hidden_when_it_does_not_apply(): void {
		global $wpdb;
		$this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->run_to_end();
		$this->overview->forget();
		$this->assertSame( '', $this->notice(), 'Everything copied.' );

		$this->old();
		$this->overview->forget();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->notice(), 'Editors never see it.' );

		wp_set_current_user( $this->admin );
		$this->dismiss();
		$this->assertSame( '', $this->notice(), 'Dismissed by this user.' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertNotSame( '', $this->notice(), 'Another administrator still sees it.' );

		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::legacy_table() ) );
		$this->overview->forget();
		$this->assertSame( '', $this->notice(), 'No old table.' );
	}

	/**
	 * An unfinished delete shows a warning that dismissing does not hide.
	 */
	public function test_unfinished_delete_shows_a_warning(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::legacy_table() ) );
		update_option( LegacyTableRemover::REMOVAL_OPTION, '2026-12-20 12:00:00', false );
		$this->dismiss();
		$this->overview->forget();

		$html = $this->notice();

		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'could not finish deleting the old table', $html );
		$this->assertStringContainsString( 'page=wp-mail-log-old-log', $html );
	}
}

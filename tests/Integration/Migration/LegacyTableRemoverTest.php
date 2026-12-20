<?php
/**
 * D36: deleting the old log after the administrator confirms it.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixtures and checks in the disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Migration;

use WPVibes\WPMailLog\Application\Migration\MigrationRefused;
use WPVibes\WPMailLog\Application\Migration\MigrationService;
use WPVibes\WPMailLog\Bootstrap\StoreRuntime;
use WPVibes\WPMailLog\Domain\Migration\MigrationState;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;

/**
 * Refusals, exactly what is dropped and deleted, downgrade after delete, and
 * multisite isolation (docs/PHASE_1C_STORAGE.md, D36).
 *
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\LegacyTableRemover
 * @group candidate
 * @group decision-d36
 */
final class LegacyTableRemoverTest extends MigrationTestCase {

	/**
	 * Decoy tables created by a test.
	 *
	 * @var list<string>
	 */
	private array $decoys = array();

	/**
	 * Drops decoy tables.
	 */
	public function tear_down(): void {
		global $wpdb;
		foreach ( $this->decoys as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
		$this->decoys = array();
		parent::tear_down();
	}

	/**
	 * The reason a remove() is refused with.
	 */
	private function refusal(): string {
		try {
			$this->remover->remove();
		} catch ( MigrationRefused $refused ) {
			return $refused->reason;
		}
		$this->fail( 'The delete was not refused.' );
	}

	/**
	 * Drops exactly `{prefix}wml_entries` and `wml_db_version`; keeps the
	 * settings, the new log, the other tables with similar names, and every
	 * copied email. Ends any paused migration.
	 */
	public function test_drops_only_the_old_table_and_its_version(): void {
		global $wpdb;
		$this->seed_legacy();
		$this->olds( 2 );
		foreach ( array( self::legacy_table() . '_backup', 'x' . self::legacy_table() ) as $decoy ) {
			$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', $decoy, self::legacy_table() ) );
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i SELECT * FROM %i', $decoy, self::legacy_table() ) );
			$this->decoys[] = $decoy;
		}
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->migration->run( 2 );
		$this->migration->request( MigrationState::PAUSED );
		$emails = self::rows( StoreSchema::EMAILS );
		$this->assertSame( '1.1', get_option( 'wml_db_version' ) );

		$this->remover->remove();

		$this->assertFalse( self::exists( self::legacy_table() ) );
		$this->assertFalse( get_option( 'wml_db_version' ) );
		$this->assertSame( array( 'deleteLogs' => false ), get_option( 'wpv_wml_settings' ) );
		$this->assertSame( $emails, self::rows( StoreSchema::EMAILS ), 'Copied emails stay.' );
		foreach ( $this->decoys as $decoy ) {
			$this->assertSame( '4', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $decoy ) ), "{$decoy} is untouched." );
		}
		$this->assertNull( $this->migration->state() );
		$this->assertNull( $this->overview->get( self::NOW ) );
		$this->assertFalse( wp_next_scheduled( MigrationService::CRON_HOOK ) );
	}

	/**
	 * Refused while a migration is running, or while another runner holds the lock.
	 */
	public function test_refused_while_migrating(): void {
		global $wpdb;
		$this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );

		$this->assertSame( MigrationRefused::MIGRATION_RUNNING, $this->refusal() );

		$this->migration->request( MigrationState::PAUSED );
		$other = self::other_connection();
		$name  = 'wml_mig_' . md5( (string) $wpdb->get_var( 'SELECT DATABASE()' ) . '|' . $wpdb->prefix );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
		$this->assertSame( MigrationRefused::MIGRATION_RUNNING, $this->refusal(), 'Refused while a runner holds the lock.' );
		$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		$other->close();

		$this->assertTrue( self::exists( self::legacy_table() ) );
		$this->assertSame( '1.1', get_option( 'wml_db_version' ) );
		$this->remover->remove();
		$this->assertFalse( self::exists( self::legacy_table() ), 'Allowed once paused and the lock is free.' );
	}

	/**
	 * Refused with an empty table prefix, before anything is read or changed.
	 */
	public function test_refused_with_an_empty_prefix(): void {
		global $wpdb;
		$this->old();
		$db         = self::other_connection();
		$db->prefix = '';
		$this->build( $db );

		$this->assertSame( MigrationRefused::INVALID_PREFIX, $this->refusal() );

		$db->close();
		$this->build( $wpdb );
		$this->assertTrue( self::exists( self::legacy_table() ) );
		$this->assertSame( '1.1', get_option( 'wml_db_version' ) );
	}

	/**
	 * Without the DROP privilege nothing changes and the reason is drop_failed.
	 */
	public function test_without_drop_privilege_nothing_changes(): void {
		global $wpdb;
		$user = getenv( 'WP_TESTS_DB_RESTRICTED_USER' );
		if ( false === $user || '' === $user ) {
			if ( '1' === getenv( 'WML_REQUIRE_RESTRICTED_PROOF' ) ) {
				$this->fail( 'WP_TESTS_DB_RESTRICTED_USER is required for this run.' );
			}
			$this->markTestSkipped( 'Set WP_TESTS_DB_RESTRICTED_USER/PASSWORD (SELECT, INSERT, UPDATE, DELETE only).' );
		}
		$this->seed_legacy();
		$wpdb->query( 'COMMIT' ); // The restricted connection must see the rows.
		$before     = $this->legacy_snapshot();
		$restricted = self::second_connection( $user, (string) getenv( 'WP_TESTS_DB_RESTRICTED_PASSWORD' ) );
		$this->build( $restricted );

		$this->assertSame( MigrationRefused::DROP_FAILED, $this->refusal() );

		$restricted->close();
		$this->build( $wpdb );
		$this->assertSame( $before, $this->legacy_snapshot() );
	}

	/**
	 * Refused when there is no old table.
	 */
	public function test_refused_without_an_old_table(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::legacy_table() ) );

		$this->assertSame( MigrationRefused::OLD_LOG_MISSING, $this->refusal() );
	}

	/**
	 * After the delete, a site that goes back to v1.1.6 gets a new, empty
	 * table and keeps logging; on re-upgrade those rows are offered for
	 * migration and copied.
	 */
	public function test_downgrade_after_delete_logs_again_and_reupgrade_offers_migration(): void {
		require_once dirname( __DIR__, 3 ) . '/classes/capture-mail.php';
		$this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assert_done( $this->run_to_end(), 2 );
		$this->remover->remove();

		// v1.1.6 is active again: its plugins_loaded check, then a sent email.
		$this->store->unregister();
		\WML\Classes\DbTable::wml_plugin_activated();
		add_filter( 'wp_mail', array( \WML\Classes\Capture_Mail::class, 'log_email' ) );
		add_filter( 'pre_wp_mail', '__return_true' );
		wp_mail( 'after-downgrade@example.test', 'Logged by v1.1.6', 'Body' );
		remove_filter( 'pre_wp_mail', '__return_true' );
		remove_filter( 'wp_mail', array( \WML\Classes\Capture_Mail::class, 'log_email' ) );
		$this->store->register();

		$this->assertSame( '1.1', get_option( 'wml_db_version' ) );
		$this->assertSame( array( 'Logged by v1.1.6' ), array_column( $this->legacy_snapshot()['rows'], 'subject' ) );

		$overview = $this->overview->get( self::NOW );
		$this->assertNotNull( $overview );
		$this->assertSame( array( 1, 1 ), array( $overview['total'], $overview['not_copied'] ), 'Offered for migration on re-upgrade.' );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assert_done( $this->run_to_end(), 1 );
		$this->assertSame( array( 'Old 1', 'Old 2', 'Logged by v1.1.6' ), array_column( self::rows( StoreSchema::EMAILS ), 'subject' ) );
	}

	/**
	 * Each site of a network has its own old log, migration and delete.
	 *
	 * @group multisite
	 */
	public function test_multisite_sites_are_isolated(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs in the multisite CI job (WP_MULTISITE=1).' );
		}
		global $wpdb;
		$main_ids = $this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
		$site_id = self::factory()->blog->create();

		switch_to_blog( $site_id );
		$site_tables = array( self::table( StoreSchema::EMAILS ), self::table( StoreSchema::FAILURES ), self::legacy_table() );
		try {
			delete_option( 'wml_db_version' );
			\WML\Classes\DbTable::wml_plugin_activated();
			$this->assertTrue( ( new StoreRuntime( $wpdb, dirname( __DIR__, 3 ) ) )->provisioner->provision( time() )->is_ready() );
			$site_ids = $this->olds( 3, array( 'subject' => 'Site row' ) );

			$this->assertNull( $this->migration->state(), 'The main site\'s migration is not this site\'s.' );
			$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
			$this->assert_done( $this->run_to_end(), 3 );
			$this->assertSame( $site_ids, self::copied_ids() );
			$this->remover->remove();
			$this->assertFalse( self::exists( self::legacy_table() ) );
			$this->assertFalse( get_option( 'wml_db_version' ) );
		} finally {
			restore_current_blog();
			foreach ( $site_tables as $table ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			}
		}

		$this->assertTrue( self::exists( self::legacy_table() ), 'The main site\'s old log is kept.' );
		$this->assertSame( '1.1', get_option( 'wml_db_version' ) );
		$main = $this->migration->state();
		$this->assertNotNull( $main );
		$this->assertSame( array( MigrationState::RUNNING, 0 ), array( $main->status, $main->copied ) );
		$this->assert_done( $this->run_to_end(), 2 );
		$this->assertSame( $main_ids, self::copied_ids() );
	}
}

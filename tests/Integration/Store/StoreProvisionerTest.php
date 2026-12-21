<?php
/**
 * Store provisioning (D33).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Integration\Store;

use RuntimeException;
use WPVibes\WPMailLog\Domain\Storage\ProvisionResult;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\StoreMaintenance;
use WPVibes\WPMailLog\Infrastructure\WordPress\StoreProvisioner;

/**
 * Tables are created only with CREATE TABLE IF NOT EXISTS, verified against
 * information_schema before the version is recorded, never altered, and the
 * legacy table and options are never touched.
 *
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\StoreProvisioner
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\StoreMaintenance
 * @covers \WPVibes\WPMailLog\Domain\Storage\StoreSchema
 * @covers \WPVibes\WPMailLog\Domain\Storage\TableDefinition
 */
final class StoreProvisionerTest extends StoreTestCase {

	/**
	 * Both tables are created and verified; legacy state is byte-identical.
	 */
	public function test_provisions_both_tables_without_touching_legacy(): void {
		global $wpdb;
		$this->seed_legacy();
		$before = $this->legacy_snapshot();

		$result = ( new StoreProvisioner( $wpdb ) )->provision( time() );

		$this->assertSame( ProvisionResult::READY, $result->state );
		$this->assertTrue( self::exists( self::table( StoreSchema::EMAILS ) ) );
		$this->assertTrue( self::exists( self::table( StoreSchema::FAILURES ) ) );
		$this->assertTrue( self::exists( self::table( StoreSchema::REPLAYS ) ) );
		$this->assertSame( StoreSchema::VERSION, get_option( StoreProvisioner::VERSION_OPTION ) );
		$this->assertSame( 'yes', $this->autoload( StoreProvisioner::VERSION_OPTION ) );
		$this->assertTrue( ( new StoreProvisioner( $wpdb ) )->is_ready() );
		$this->assertSame( $before, $this->legacy_snapshot() );
		$this->assertSame( '1.1', get_option( 'wml_db_version' ) );
	}

	/**
	 * Provisioning twice is idempotent and the structure matches exactly.
	 */
	public function test_provisioning_is_idempotent(): void {
		global $wpdb;
		$provisioner = new StoreProvisioner( $wpdb );

		$this->assertTrue( $provisioner->provision( time() )->is_ready() );
		$this->assertTrue( $provisioner->provision( time() )->is_ready() );
		foreach ( StoreSchema::all() as $definition ) {
			$this->assertSame( '', $provisioner->structure_problem( $definition ), $definition->suffix );
		}
	}

	/**
	 * A stale version option alone, or a dropped table, is never "ready".
	 */
	public function test_readiness_never_trusts_the_version_option_alone(): void {
		global $wpdb;
		update_option( StoreProvisioner::VERSION_OPTION, StoreSchema::VERSION );
		$this->assertFalse( ( new StoreProvisioner( $wpdb ) )->is_ready() );

		$this->assertTrue( ( new StoreProvisioner( $wpdb ) )->provision( time() )->is_ready() );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::table( StoreSchema::FAILURES ) ) );

		$this->assertFalse( ( new StoreProvisioner( $wpdb ) )->is_ready() );
	}

	/**
	 * An existing table with another structure is reported and left exactly as it was.
	 *
	 * @dataProvider lookalikes
	 *
	 * @param string $suffix  Table to pre-create.
	 * @param string $search  Text to change in the approved DDL.
	 * @param string $replace Replacement.
	 * @param string $reason  Expected reason.
	 */
	public function test_lookalike_table_is_reported_not_altered( string $suffix, string $search, string $replace, string $reason ): void {
		global $wpdb;
		$definition = StoreSchema::EMAILS === $suffix ? StoreSchema::emails() : StoreSchema::failures();
		$sql        = str_replace( $search, $replace, $definition->create_sql( self::table( $suffix ), $wpdb->get_charset_collate() ) );
		$this->assertNotFalse( $wpdb->query( $sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Approved DDL with a test-only change.
		$before = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', self::table( $suffix ) ), ARRAY_N );

		$result = ( new StoreProvisioner( $wpdb ) )->provision( time() );

		$this->assertSame( ProvisionResult::SCHEMA_MISMATCH, $result->state );
		$this->assertSame( $suffix . ':' . $reason, $result->reason );
		$this->assertSame( $before, $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', self::table( $suffix ) ), ARRAY_N ) );
		$this->assertFalse( get_option( StoreProvisioner::VERSION_OPTION ) );
		$this->assertFalse( ( new StoreProvisioner( $wpdb ) )->is_ready() );
	}

	/**
	 * Lookalike tables.
	 *
	 * @return array<string, array{string, string, string, string}>
	 */
	public static function lookalikes(): array {
		return array(
			'missing request_id index' => array( StoreSchema::EMAILS, ",\n\t\t\tKEY request_id (request_id)", '', 'indexes' ),
			'legacy_source not unique' => array( StoreSchema::EMAILS, 'UNIQUE KEY legacy_source', 'KEY legacy_source', 'indexes' ),
			'prefix index'             => array( StoreSchema::EMAILS, 'UNIQUE KEY attempt_uuid (attempt_uuid)', 'UNIQUE KEY attempt_uuid (attempt_uuid(8))', 'indexes' ),
			'signed call_no'           => array( StoreSchema::EMAILS, 'call_no SMALLINT UNSIGNED', 'call_no SMALLINT', 'columns' ),
			'nullable subject'         => array( StoreSchema::EMAILS, 'subject LONGTEXT NOT NULL', 'subject LONGTEXT NULL', 'columns' ),
			'extra column'             => array( StoreSchema::FAILURES, 'open_call SMALLINT UNSIGNED NOT NULL,', "open_call SMALLINT UNSIGNED NOT NULL,\n\t\t\tmessage TEXT NULL,", 'columns' ),
			'MyISAM'                   => array( StoreSchema::FAILURES, 'ENGINE=InnoDB', 'ENGINE=MyISAM', 'engine' ),
		);
	}

	/**
	 * Without CREATE permission, provisioning fails safely and is retried later.
	 */
	public function test_create_permission_denied_fails_safely(): void {
		$user = getenv( 'WP_TESTS_DB_RESTRICTED_USER' );
		if ( false === $user || '' === $user ) {
			if ( '1' === getenv( 'WML_REQUIRE_RESTRICTED_PROOF' ) ) {
				$this->fail( 'WP_TESTS_DB_RESTRICTED_USER is required for this run.' );
			}
			$this->markTestSkipped( 'Set WP_TESTS_DB_RESTRICTED_USER/PASSWORD (SELECT, INSERT, UPDATE, DELETE only).' );
		}
		$restricted = self::second_connection( $user, (string) getenv( 'WP_TESTS_DB_RESTRICTED_PASSWORD' ) );
		$this->seed_legacy();
		$before = $this->legacy_snapshot();

		$result = ( new StoreProvisioner( $restricted ) )->provision( 5000 );

		$this->assertSame( ProvisionResult::FAILED, $result->state );
		$this->assertSame( 'create_denied', $result->reason );
		$this->assertFalse( self::exists( self::table( StoreSchema::EMAILS ) ) );
		$this->assertFalse( get_option( StoreProvisioner::VERSION_OPTION ) );
		$this->assertSame( $before, $this->legacy_snapshot() );
		$this->assertSame( ProvisionResult::DEFERRED, ( new StoreProvisioner( $restricted ) )->provision( 5030 )->state );
	}

	/**
	 * A crash at any step is recovered by the next run after the backoff.
	 *
	 * @dataProvider interruption_points
	 *
	 * @param string $step Fault-injection step.
	 */
	public function test_interrupted_provisioning_recovers( string $step ): void {
		global $wpdb;
		$fault = static function ( string $current ) use ( $step ): void {
			if ( $current === $step ) {
				throw new RuntimeException( 'Simulated crash' );
			}
		};

		$first = ( new StoreProvisioner( $wpdb, $fault ) )->provision( 2000 );
		$this->assertSame( ProvisionResult::FAILED, $first->state );
		$this->assertSame( 'interrupted', $first->reason );
		$this->assertFalse( get_option( StoreProvisioner::VERSION_OPTION ) );
		$this->assertFalse( ( new StoreProvisioner( $wpdb ) )->is_ready() );

		$this->assertSame( ProvisionResult::DEFERRED, ( new StoreProvisioner( $wpdb ) )->provision( 2030 )->state );
		$this->assertTrue( ( new StoreProvisioner( $wpdb ) )->provision( 2061 )->is_ready() );
		$this->assertFalse( get_option( StoreProvisioner::RETRY_OPTION ) );
	}

	/**
	 * Fault-injection points.
	 *
	 * @return array<string, array{string}>
	 */
	public static function interruption_points(): array {
		return array(
			'before emails'  => array( 'before_create_' . StoreSchema::EMAILS ),
			'after emails'   => array( 'after_create_' . StoreSchema::EMAILS ),
			'after failures' => array( 'after_create_' . StoreSchema::FAILURES ),
			'before version' => array( 'before_version' ),
		);
	}

	/**
	 * A concurrent provisioner is turned away while the lock is held.
	 */
	public function test_concurrent_provisioning_is_serialized(): void {
		global $wpdb;
		$other      = self::second_connection();
		$concurrent = null;
		$fault      = static function ( string $step ) use ( $other, &$concurrent ): void {
			if ( 'after_create_' . StoreSchema::EMAILS === $step ) {
				$concurrent = ( new StoreProvisioner( $other ) )->provision( 3000 );
			}
		};

		$first = ( new StoreProvisioner( $wpdb, $fault ) )->provision( 3000 );

		$this->assertInstanceOf( ProvisionResult::class, $concurrent );
		$this->assertSame( ProvisionResult::BUSY, $concurrent->state );
		$this->assertTrue( $first->is_ready() );
		$this->assertTrue( ( new StoreProvisioner( $other ) )->provision( 3001 )->is_ready() );
	}

	/**
	 * Failures back off from 60 seconds, doubling, capped at one hour.
	 */
	public function test_backoff_grows_and_is_capped(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (failure_id BIGINT UNSIGNED NOT NULL PRIMARY KEY)', self::table( StoreSchema::FAILURES ) ) );

		$now    = 10000;
		$delays = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$this->assertSame( ProvisionResult::SCHEMA_MISMATCH, ( new StoreProvisioner( $wpdb ) )->provision( $now )->state );
			$retry = get_option( StoreProvisioner::RETRY_OPTION );
			$this->assertIsArray( $retry );
			$delays[] = $retry['after'] - $now;
			$now      = $retry['after'];
		}

		$this->assertSame( array( 60, 120, 240, 480, 960, 1920, 3600, 3600 ), $delays );
	}

	/**
	 * New email ids start above the highest legacy id; without a legacy table at 1.
	 */
	public function test_email_ids_start_above_legacy_ids(): void {
		global $wpdb;
		$this->seed_legacy();
		$before = $this->legacy_snapshot();
		$this->provision();
		$this->assertSame( 1, $wpdb->insert( self::table( StoreSchema::EMAILS ), $this->email_row() ) );
		$this->assertSame( 10004, (int) $wpdb->insert_id, 'max(highest id 10002, counter 10003) + 1' );
		$this->assertSame( $before, $this->legacy_snapshot() );

		// Deleted top rows: the counter, not the highest remaining id, decides.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::table( StoreSchema::EMAILS ) ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = 10002', self::legacy_table() ) );
		delete_option( StoreProvisioner::VERSION_OPTION );
		$this->provision();
		$this->assertSame( 1, $wpdb->insert( self::table( StoreSchema::EMAILS ), $this->email_row() ) );
		$this->assertSame( 10004, (int) $wpdb->insert_id );

		$this->drop_tables();
		delete_option( StoreProvisioner::VERSION_OPTION );
		$this->provision();
		$this->assertSame( 1, $wpdb->insert( self::table( StoreSchema::EMAILS ), $this->email_row() ) );
		$this->assertSame( 1, (int) $wpdb->insert_id );
	}

	/**
	 * A connection without a site prefix never creates an unprefixed table.
	 */
	public function test_connection_without_prefix_is_refused(): void {
		$db         = self::second_connection();
		$db->prefix = '';

		$result = ( new StoreProvisioner( $db ) )->provision( time() );

		$this->assertSame( 'missing_prefix', $result->reason );
		$this->assertFalse( ( new StoreProvisioner( $db ) )->is_ready() );
		$this->assertFalse( self::exists( StoreSchema::EMAILS ) );
	}

	/**
	 * Triggers: a request with an out-of-date version provisions and schedules
	 * the hourly run; a current version costs nothing; the hourly run recreates
	 * a missing table; deactivation stops the schedule.
	 */
	public function test_maintenance_triggers(): void {
		global $wpdb;
		$maintenance = $this->store->maintenance;

		$this->assertSame( 1, has_action( 'init', array( $maintenance, 'provision_if_needed' ) ) );
		$this->assertSame( 10, has_action( 'admin_init', array( $maintenance, 'provision_if_needed' ) ) );
		$maintenance->provision_if_needed();
		$this->assertTrue( $this->store->provisioner->is_recorded() );
		$this->assertNotFalse( wp_next_scheduled( StoreMaintenance::CRON_HOOK ) );

		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::table( StoreSchema::FAILURES ) ) );
		$queries = $wpdb->num_queries;
		$maintenance->provision_if_needed();
		$this->assertSame( $queries, $wpdb->num_queries, 'A current version option costs no query.' );
		$this->assertFalse( self::exists( self::table( StoreSchema::FAILURES ) ) );

		$this->store->provisioner->forget();
		$maintenance->run();
		$this->assertTrue( self::exists( self::table( StoreSchema::FAILURES ) ) );

		$maintenance->deactivate();
		$this->assertFalse( wp_next_scheduled( StoreMaintenance::CRON_HOOK ) );
	}

	/**
	 * Each site of a network gets its own tables and readiness.
	 *
	 * @group multisite
	 */
	public function test_multisite_sites_are_isolated(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs in the multisite CI job (WP_MULTISITE=1).' );
		}
		global $wpdb;
		$main    = self::table( StoreSchema::EMAILS );
		$site_id = self::factory()->blog->create();

		switch_to_blog( $site_id );
		$site_tables = array( self::table( StoreSchema::EMAILS ), self::table( StoreSchema::FAILURES ), self::table( StoreSchema::REPLAYS ), self::legacy_table() );
		$ready       = ( new StoreProvisioner( $wpdb ) )->provision( time() )->is_ready();
		restore_current_blog();

		$this->assertTrue( $ready );
		$this->assertStringContainsString( '_' . $site_id . '_', $site_tables[0] );
		$this->assertFalse( ( new StoreProvisioner( $wpdb ) )->is_ready() );
		$this->assertFalse( self::exists( $main ) );

		foreach ( $site_tables as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}

	/**
	 * Autoload flag of an option.
	 *
	 * @param string $option Option name.
	 */
	private function autoload( string $option ): string {
		global $wpdb;
		$value = (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) );

		return in_array( $value, array( 'yes', 'on', 'auto-on' ), true ) ? 'yes' : 'no';
	}

	/**
	 * A minimal valid email row.
	 *
	 * @return array<string, string|int>
	 */
	private function email_row(): array {
		return array(
			'attempt_uuid'      => wp_generate_uuid4(),
			'origin'            => 'captured',
			'created_gmt'       => '2026-12-19 10:00:00',
			'recipients'        => '[]',
			'subject'           => '',
			'message'           => '',
			'headers'           => '[]',
			'attachments'       => '[]',
			'embeds'            => '[]',
			'source_type'       => 'unknown',
			'source_slug'       => '',
			'source_confidence' => 'low',
			'context'           => 'cli',
			'request_id'        => str_repeat( 'a', 32 ),
			'call_no'           => 1,
		);
	}
}

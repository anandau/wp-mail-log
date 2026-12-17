<?php
/**
 * Proofs: companion table provisioning.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Data-layer proof against custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Integration\Proofs;

use RuntimeException;
use WPVibes\WPMailLog\Tests\Proofs\Storage\CompanionSchema;
use WPVibes\WPMailLog\Tests\Proofs\Storage\Provisioner;
use WPVibes\WPMailLog\Tests\Proofs\Storage\ProvisionResult;

/**
 * Companion provisioning never changes legacy storage, records a version only
 * after verifying the real structure, and degrades safely on every failure.
 *
 * @coversNothing
 * @group proofs
 */
final class ProvisionerTest extends ProofTestCase {

	/**
	 * Fresh provisioning creates and verifies the table; legacy state is byte-identical.
	 */
	public function test_provisions_without_touching_legacy_storage(): void {
		global $wpdb;
		$this->seed_legacy();
		$before = $this->legacy_snapshot();

		$result = ( new Provisioner( $wpdb ) )->provision( time() );

		$this->assertSame( ProvisionResult::READY, $result->state );
		$this->assertSame( CompanionSchema::VERSION, get_option( Provisioner::VERSION_OPTION ) );
		$this->assertTrue( ( new Provisioner( $wpdb ) )->is_ready() );
		$this->assertSame( $before, $this->legacy_snapshot() );
		$this->assertSame( '1.1', get_option( 'wml_db_version' ) );
	}

	/**
	 * Provisioning twice is idempotent.
	 */
	public function test_provisioning_is_idempotent(): void {
		global $wpdb;
		$provisioner = new Provisioner( $wpdb );

		$this->assertTrue( $provisioner->provision( time() )->is_ready() );
		$this->assertTrue( $provisioner->provision( time() )->is_ready() );
		$this->assertSame( '', $provisioner->structure_problem() );
	}

	/**
	 * A stale version option (for example after restoring a database without the
	 * companion table) does not make storage "ready".
	 */
	public function test_readiness_never_trusts_the_version_option_alone(): void {
		global $wpdb;
		update_option( Provisioner::VERSION_OPTION, CompanionSchema::VERSION );

		$this->assertFalse( ( new Provisioner( $wpdb ) )->is_ready() );

		$this->assertTrue( ( new Provisioner( $wpdb ) )->provision( time() )->is_ready() );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::details_table() ) );

		$this->assertFalse( ( new Provisioner( $wpdb ) )->is_ready(), 'Dropped table must not be reported ready.' );
	}

	/**
	 * An existing table with a different structure is reported and left alone.
	 */
	public function test_mismatched_existing_table_is_reported_not_altered(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (detail_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, entry_id INT NOT NULL)', self::details_table() ) );
		$ddl_before = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', self::details_table() ), ARRAY_N );

		$result = ( new Provisioner( $wpdb ) )->provision( 1000 );

		$this->assertSame( ProvisionResult::SCHEMA_MISMATCH, $result->state );
		$this->assertSame( 'columns', $result->reason );
		$this->assertFalse( get_option( Provisioner::VERSION_OPTION ) );
		$this->assertSame( $ddl_before, $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', self::details_table() ), ARRAY_N ) );
		$this->assertSame( ProvisionResult::DEFERRED, ( new Provisioner( $wpdb ) )->provision( 1001 )->state );
	}

	/**
	 * A missing index is also a mismatch.
	 */
	public function test_missing_index_is_a_mismatch(): void {
		global $wpdb;
		$this->assertTrue( ( new Provisioner( $wpdb ) )->provision( time() )->is_ready() );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX source_captured', self::details_table() ) );

		$provisioner = new Provisioner( $wpdb );
		$this->assertSame( 'indexes', $provisioner->structure_problem() );
		$this->assertFalse( $provisioner->is_ready() );
	}

	/**
	 * Tables that look right by column names and index columns but differ in
	 * uniqueness, auto-increment, index prefix length or engine are reported and
	 * left untouched (review F3).
	 *
	 * @dataProvider lookalike_schemas
	 *
	 * @param string $search  Fragment of the candidate DDL to replace.
	 * @param string $replace Lookalike fragment.
	 * @param string $reason  Expected mismatch reason.
	 */
	public function test_lookalike_table_is_never_ready( string $search, string $replace, string $reason ): void {
		global $wpdb;
		$ddl = CompanionSchema::create_sql( self::details_table(), $wpdb->get_charset_collate() );
		$this->assertStringContainsString( $search, $ddl );
		$wpdb->query( str_replace( $search, $replace, $ddl ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Candidate DDL with a fixed test substitution.
		$before = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', self::details_table() ), ARRAY_N );

		$result = ( new Provisioner( $wpdb ) )->provision( 7000 );

		$this->assertSame( ProvisionResult::SCHEMA_MISMATCH, $result->state );
		$this->assertSame( $reason, $result->reason );
		$this->assertFalse( get_option( Provisioner::VERSION_OPTION ) );
		$this->assertSame( $before, $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', self::details_table() ), ARRAY_N ) );
	}

	/**
	 * Lookalike variations of the candidate DDL.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function lookalike_schemas(): array {
		return array(
			'attempt_uuid index not unique' => array( 'UNIQUE KEY attempt_uuid (attempt_uuid)', 'KEY attempt_uuid (attempt_uuid)', 'indexes' ),
			'attempt_uuid prefix index'     => array( 'UNIQUE KEY attempt_uuid (attempt_uuid)', 'UNIQUE KEY attempt_uuid (attempt_uuid(8))', 'indexes' ),
			'detail_id not auto-increment'  => array( 'detail_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT', 'detail_id BIGINT UNSIGNED NOT NULL', 'columns' ),
			'MyISAM engine'                 => array( 'ENGINE=InnoDB', 'ENGINE=MyISAM', 'engine' ),
		);
	}

	/**
	 * If the version option cannot be recorded, storage is not reported ready (review F3).
	 */
	public function test_unrecorded_version_is_not_ready(): void {
		global $wpdb;
		$refuse = static fn ( mixed $value, mixed $old_value ): mixed => $old_value;
		add_filter( 'pre_update_option_' . Provisioner::VERSION_OPTION, $refuse, 10, 2 );

		$result = ( new Provisioner( $wpdb ) )->provision( 8000 );
		remove_filter( 'pre_update_option_' . Provisioner::VERSION_OPTION, $refuse, 10 );

		$this->assertSame( ProvisionResult::FAILED, $result->state );
		$this->assertSame( 'version_not_recorded', $result->reason );
		$this->assertFalse( ( new Provisioner( $wpdb ) )->is_ready() );
		$this->assertSame( '', ( new Provisioner( $wpdb ) )->structure_problem(), 'The verified table is left as it is.' );
	}

	/**
	 * Without CREATE permission, provisioning fails safely and legacy writes continue.
	 */
	public function test_create_permission_denied_degrades_to_legacy_only(): void {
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

		$result = ( new Provisioner( $restricted ) )->provision( 5000 );

		$this->assertSame( ProvisionResult::FAILED, $result->state );
		$this->assertSame( 'create_denied', $result->reason );
		$this->assertNull( $restricted->get_var( $restricted->prepare( 'SHOW TABLES LIKE %s', self::details_table() ) ) );
		$this->assertFalse( get_option( Provisioner::VERSION_OPTION ) );
		$this->assertSame( $before, $this->legacy_snapshot() );

		// Retry is deferred, not attempted on every request.
		$this->assertSame( ProvisionResult::DEFERRED, ( new Provisioner( $restricted ) )->provision( 5030 )->state );

		// The restricted user can still write legacy rows, so logging continues.
		$this->assertSame(
			1,
			$restricted->insert(
				self::legacy_table(),
				array(
					'to_email'     => 'restricted@example.test',
					'subject'      => 'Restricted user write',
					'message'      => 'Body',
					'headers'      => '',
					'attachments'  => 'false',
					'sent_date'    => '2026-01-01 00:00:00',
					'captured_gmt' => '2026-01-01 00:00:00',
				)
			)
		);
		Evidence::record(
			'provisioning.create_denied',
			array(
				'state'  => $result->state,
				'reason' => $result->reason,
			)
		);
	}

	/**
	 * Interruption after CREATE but before the version is recorded is recovered
	 * by the next run, which verifies the existing table instead of recreating it.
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

		$first = ( new Provisioner( $wpdb, $fault ) )->provision( 2000 );
		$this->assertSame( ProvisionResult::FAILED, $first->state );
		$this->assertSame( 'interrupted', $first->reason );
		$this->assertFalse( get_option( Provisioner::VERSION_OPTION ) );
		$this->assertFalse( ( new Provisioner( $wpdb ) )->is_ready() );

		// Within the backoff window nothing runs; afterwards the next run completes.
		$this->assertSame( ProvisionResult::DEFERRED, ( new Provisioner( $wpdb ) )->provision( 2030 )->state );
		$this->assertTrue( ( new Provisioner( $wpdb ) )->provision( 2061 )->is_ready() );
		$this->assertFalse( get_option( Provisioner::RETRY_OPTION ), 'Retry state is cleared after success.' );
	}

	/**
	 * Fault-injection points.
	 *
	 * @return array<string, array{string}>
	 */
	public static function interruption_points(): array {
		return array(
			'before create'  => array( 'before_create' ),
			'after create'   => array( 'after_create' ),
			'before version' => array( 'before_version' ),
		);
	}

	/**
	 * A concurrent provisioner on another connection is turned away while the
	 * first holds the lock; the lock is released afterwards.
	 */
	public function test_concurrent_provisioning_is_serialized(): void {
		global $wpdb;
		$other      = self::second_connection();
		$concurrent = null;
		$fault      = static function ( string $step ) use ( $other, &$concurrent ): void {
			if ( 'after_create' === $step ) {
				$concurrent = ( new Provisioner( $other ) )->provision( 3000 );
			}
		};

		$first = ( new Provisioner( $wpdb, $fault ) )->provision( 3000 );

		$this->assertInstanceOf( ProvisionResult::class, $concurrent );
		$this->assertSame( ProvisionResult::BUSY, $concurrent->state );
		$this->assertTrue( $first->is_ready() );
		// Lock released: the other connection can now run and simply verifies.
		$this->assertTrue( ( new Provisioner( $other ) )->provision( 3001 )->is_ready() );
	}

	/**
	 * A lock held by a connection that disappears is released by MySQL.
	 */
	public function test_lock_of_a_closed_connection_is_released(): void {
		global $wpdb;
		$holder = self::second_connection();
		$probe  = new Provisioner(
			$holder,
			static function ( string $step ) use ( $holder ): void {
				if ( 'before_create' === $step ) {
					$holder->close();
					throw new RuntimeException( 'Request died while holding the lock' );
				}
			}
		);

		$this->assertSame( ProvisionResult::FAILED, $probe->provision( 4000 )->state );
		delete_option( Provisioner::RETRY_OPTION );

		$this->assertTrue( ( new Provisioner( $wpdb ) )->provision( 4001 )->is_ready() );
	}

	/**
	 * Failures back off exponentially from 60 seconds, capped at one hour.
	 */
	public function test_backoff_grows_and_is_capped(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (detail_id BIGINT UNSIGNED NOT NULL PRIMARY KEY)', self::details_table() ) );

		$now    = 10000;
		$delays = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$this->assertSame( ProvisionResult::SCHEMA_MISMATCH, ( new Provisioner( $wpdb ) )->provision( $now )->state );
			$retry = get_option( Provisioner::RETRY_OPTION );
			$this->assertIsArray( $retry );
			$delays[] = $retry['after'] - $now;
			$now      = $retry['after'];
		}

		$this->assertSame( array( 60, 120, 240, 480, 960, 1920, 3600, 3600 ), $delays );
	}

	/**
	 * Each site of a multisite network gets its own table, lock and readiness.
	 *
	 * @group multisite
	 */
	public function test_multisite_sites_are_isolated(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs in the multisite CI job (WP_MULTISITE=1).' );
		}
		global $wpdb;
		$main_table = self::details_table();
		$site_id    = self::factory()->blog->create();

		switch_to_blog( $site_id );
		$site_legacy  = self::legacy_table();
		$site_details = self::details_table();
		\WML\Classes\DbTable::create_db_table();
		$result = ( new Provisioner( $wpdb ) )->provision( time() );
		restore_current_blog();

		$this->assertTrue( $result->is_ready() );
		$this->assertNotSame( $main_table, $site_details );
		$this->assertStringContainsString( '_' . $site_id . '_', $site_details );
		$this->assertFalse( ( new Provisioner( $wpdb ) )->is_ready(), 'Main site is not provisioned by a sub-site run.' );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $main_table ) ) );

		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $site_details ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $site_legacy ) );
	}

	/**
	 * A connection without a site prefix never creates an unprefixed table.
	 */
	public function test_connection_without_prefix_is_refused(): void {
		$db         = self::second_connection();
		$db->prefix = '';

		$result = ( new Provisioner( $db ) )->provision( time() );

		$this->assertSame( ProvisionResult::FAILED, $result->state );
		$this->assertSame( 'missing_prefix', $result->reason );
		$this->assertFalse( ( new Provisioner( $db ) )->is_ready() );
		$this->assertNull( $db->get_var( "SHOW TABLES LIKE 'wml\\_entry\\_details'" ) );
	}

	/**
	 * Guards against a multisite CI job silently running single-site.
	 */
	public function test_expected_multisite_mode(): void {
		$this->assertSame( '1' === getenv( 'WML_EXPECT_MULTISITE' ), is_multisite() );
	}
}

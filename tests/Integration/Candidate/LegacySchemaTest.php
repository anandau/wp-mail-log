<?php
/**
 * The rebuilt runtime creates the legacy table exactly as v1.1.6 does, and never alters it.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Real DDL against the disposable test database.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;

/**
 * Compares SHOW CREATE TABLE output of both runtimes.
 *
 * @coversNothing
 * @group candidate
 */
final class LegacySchemaTest extends CandidateTestCase {

	/**
	 * Real DDL in this test; tear_down restores the class table.
	 */
	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * Restores the class-level table after the rollback.
	 */
	public function tear_down(): void {
		parent::tear_down();
		self::drop_legacy_table();
		delete_option( 'wml_db_version' );
		\WML\Classes\DbTable::create_db_table();
	}

	/**
	 * SHOW CREATE TABLE without the AUTO_INCREMENT counter.
	 */
	private function schema(): string {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', self::table() ), ARRAY_N );

		return (string) preg_replace( '/ AUTO_INCREMENT=\d+/', '', is_array( $row ) ? (string) $row[1] : '' );
	}

	/**
	 * Same DDL result as v1.1.6, and the version option set to 1.1.
	 */
	public function test_creates_identical_table(): void {
		global $wpdb;
		self::drop_legacy_table();
		delete_option( 'wml_db_version' );
		\WML\Classes\DbTable::create_db_table();
		$legacy = $this->schema();

		self::drop_legacy_table();
		delete_option( 'wml_db_version' );
		( new LegacyEntryRepository( $wpdb ) )->ensure_table();

		$this->assertSame( $legacy, $this->schema() );
		$this->assertSame( '1.1', get_option( 'wml_db_version' ) );
	}

	/**
	 * An existing table with a stale version is left exactly as it is, and the
	 * version option is preserved (review F8: never mark an unverified table current).
	 */
	public function test_never_alters_existing_table(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN extra_marker INT NULL', self::table() ) );
		$before = $this->schema();
		update_option( 'wml_db_version', '1.0' );

		( new LegacyEntryRepository( $wpdb ) )->ensure_table();

		$this->assertSame( $before, $this->schema() );
		$this->assertSame( '1.0', get_option( 'wml_db_version' ) );
	}

	/**
	 * A partial table is not altered and the missing version is not set (review F8).
	 */
	public function test_partial_table_is_left_unmarked(): void {
		global $wpdb;
		self::drop_legacy_table();
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id INT NOT NULL PRIMARY KEY)', self::table() ) );
		delete_option( 'wml_db_version' );
		$before = $this->schema();

		( new LegacyEntryRepository( $wpdb ) )->ensure_table();

		$this->assertSame( $before, $this->schema() );
		$this->assertFalse( get_option( 'wml_db_version' ) );
	}

	/**
	 * Without CREATE permission nothing is created and the version option is not
	 * overwritten (v1.1.6 wrote "0").
	 */
	public function test_create_denied_leaves_version_unchanged(): void {
		global $wpdb;
		$user = getenv( 'WP_TESTS_DB_RESTRICTED_USER' );
		if ( false === $user || '' === $user ) {
			if ( '1' === getenv( 'WML_REQUIRE_RESTRICTED_PROOF' ) ) {
				$this->fail( 'WP_TESTS_DB_RESTRICTED_USER is required for this run.' );
			}
			$this->markTestSkipped( 'Set WP_TESTS_DB_RESTRICTED_USER/PASSWORD (SELECT, INSERT, UPDATE, DELETE only).' );
		}
		$restricted = new \wpdb( $user, (string) getenv( 'WP_TESTS_DB_RESTRICTED_PASSWORD' ), (string) DB_NAME, (string) DB_HOST );
		$restricted->set_prefix( $wpdb->base_prefix );
		if ( is_multisite() ) {
			$restricted->set_blog_id( get_current_blog_id() );
		}
		self::drop_legacy_table();
		update_option( 'wml_db_version', '1.0' );

		( new LegacyEntryRepository( $restricted ) )->ensure_table();

		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table() ) ) );
		$this->assertSame( '1.0', get_option( 'wml_db_version' ) );
		$this->assertFalse( $restricted->suppress_errors, 'Error suppression is restored.' );
	}

	/**
	 * A complete existing table with an older version keeps that version (review F8:
	 * never force the marker; v1.1.6 ran dbDelta and set 1.1).
	 */
	public function test_existing_table_keeps_older_version(): void {
		global $wpdb;
		update_option( 'wml_db_version', '1.0' );

		( new LegacyEntryRepository( $wpdb ) )->ensure_table();

		$this->assertSame( '1.0', get_option( 'wml_db_version' ) );
	}

	/**
	 * When the created table does not have the v1.1.6 columns (here a concurrent
	 * creation of a partial table), the version is not set (review F8).
	 */
	public function test_unverified_creation_is_not_marked(): void {
		global $wpdb;
		self::drop_legacy_table();
		delete_option( 'wml_db_version' );
		$table   = self::table();
		$partial = static fn( string $query ): string => str_starts_with( $query, 'CREATE TABLE IF NOT EXISTS ' . $table . ' ' ) ? 'CREATE TABLE ' . $table . ' (id INT NOT NULL PRIMARY KEY)' : $query;
		add_filter( 'query', $partial );

		( new LegacyEntryRepository( $wpdb ) )->ensure_table();

		remove_filter( 'query', $partial );
		$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
		$this->assertFalse( get_option( 'wml_db_version' ) );
	}
}

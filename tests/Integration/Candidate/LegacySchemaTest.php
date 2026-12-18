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
	 * An existing table with a stale version is left exactly as it is.
	 */
	public function test_never_alters_existing_table(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN extra_marker INT NULL', self::table() ) );
		$before = $this->schema();
		update_option( 'wml_db_version', '1.0' );

		( new LegacyEntryRepository( $wpdb ) )->ensure_table();

		$this->assertSame( $before, $this->schema() );
		$this->assertSame( '1.1', get_option( 'wml_db_version' ) );
	}
}

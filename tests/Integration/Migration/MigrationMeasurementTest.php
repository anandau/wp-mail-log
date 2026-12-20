<?php
/**
 * D36: time to copy 100,000 old rows.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Seeds the disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Migration;

use WPVibes\WPMailLog\Application\Migration\MigrationService;
use WPVibes\WPMailLog\Domain\Migration\MigrationState;
use WPVibes\WPMailLog\Tests\Integration\Proofs\Evidence;

/**
 * Records the time as evidence (WML_PROOF_EVIDENCE); assertions cover
 * correctness only. Excluded from the default run: `composer test:measure`.
 *
 * @coversNothing
 * @group measurement
 */
final class MigrationMeasurementTest extends MigrationTestCase {

	/**
	 * 100,000 synthetic old rows (about 1 KB of body each) copied in cron-length runs.
	 *
	 * The tables are dropped in tear_down, so committing here leaves nothing behind.
	 */
	public function test_copy_100000_rows(): void {
		global $wpdb;
		$this->old( array( 'message' => str_repeat( '<p>Synthetic body line.</p>', 40 ) ) );
		$columns = 'to_email, subject, message, headers, attachments, sent_date, captured_gmt, attachments_file';
		while ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::legacy_table() ) ) < 100000 ) {
			$wpdb->query( $wpdb->prepare( "INSERT INTO %i ({$columns}) SELECT {$columns} FROM %i LIMIT 65536", self::legacy_table(), self::legacy_table() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed column list.
		}
		$last = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id LIMIT 1 OFFSET 99999', self::legacy_table() ) ); // Bulk inserts leave ID gaps.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id > %d', self::legacy_table(), $last ) );
		$this->assertSame( 100000, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::legacy_table() ) ) );
		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' ); // As in production: each statement commits on its own.
		$this->build( null, true );

		$start = hrtime( true );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$runs = 0;
		do {
			$state = $this->migration->run( MigrationService::CRON_SECONDS );
			$this->assertNotNull( $state );
			++$runs;
		} while ( MigrationState::RUNNING === $state->status && $runs < 200 );
		$seconds = ( hrtime( true ) - $start ) / 1e9;

		$this->assert_done( $state, 100000 );
		$this->assertSame( 100000, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE legacy_id IS NOT NULL', self::table( 'wml_emails' ) ) ) );
		Evidence::record(
			'measurements.migration_100k',
			array(
				'rows'            => 100000,
				'seconds'         => round( $seconds, 1 ),
				'rows_per_second' => (int) round( 100000 / max( 0.001, $seconds ) ),
				'runs_of_20s'     => $runs,
			)
		);
	}
}

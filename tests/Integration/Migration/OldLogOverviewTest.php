<?php
/**
 * D36: the old-log numbers on the upgrade screen.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixtures in the disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Migration;

use WPVibes\WPMailLog\Application\Logs\DeleteService;
use WPVibes\WPMailLog\Application\Migration\OldLogOverview;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Domain\Migration\MigrationState;

/**
 * Counts, dates, size, the not-copied count and the hourly cache.
 *
 * @covers \WPVibes\WPMailLog\Application\Migration\OldLogOverview
 * @covers \WPVibes\WPMailLog\Application\Logs\DeleteService
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository::stats
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository::size_bytes
 * @group candidate
 * @group decision-d36
 */
final class OldLogOverviewTest extends MigrationTestCase {

	/**
	 * Every row, the last 7 and 30 days (site-local text), the oldest readable
	 * date, a size, and the rows not copied; cached with the time counted.
	 */
	public function test_numbers(): void {
		$dates = array( '2025-03-01 08:00:00', '2026-11-25 10:00:00', '2026-12-14 09:00:00', '2026-12-20 17:00:00', 'yesterday', '' );
		foreach ( $dates as $date ) {
			$this->old( array( 'sent_date' => $date ) );
		}
		$this->migration->start( MigrationState::SCOPE_7_DAYS, self::NOW );
		$this->run_to_end();

		$numbers = $this->overview->get( self::NOW );

		$this->assertNotNull( $numbers );
		$size = $numbers['size_bytes'];
		unset( $numbers['size_bytes'] );
		$this->assertSame(
			array(
				'as_of_gmt'  => '2026-12-20 12:00:00',
				'total'      => 6,
				'last_7'     => 2,
				'last_30'    => 3,
				'oldest'     => '2025-03-01 08:00:00',
				'not_copied' => 4,
			),
			$numbers
		);
		$this->assertIsInt( $size );
		$this->assertGreaterThan( 0, $size );

		$this->old();
		$cached = $this->overview->get( self::NOW + 60 );
		$this->assertNotNull( $cached );
		$this->assertSame( array( '2026-12-20 12:00:00', 6 ), array( $cached['as_of_gmt'], $cached['total'] ), 'Cached for an hour.' );
		$fresh = $this->overview->get( self::NOW + 60, true );
		$this->assertNotNull( $fresh );
		$this->assertSame( array( '2026-12-20 12:01:00', 7 ), array( $fresh['as_of_gmt'], $fresh['total'] ), 'Recounted on request.' );
	}

	/**
	 * After a full copy the cached numbers say nothing is left to copy.
	 * Deleting a copy from the email log clears them, so the screen counts
	 * that old email as not copied again instead of claiming all are copied.
	 */
	public function test_deleting_a_copy_recounts(): void {
		global $wpdb;
		$this->olds( 3 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->run_to_end();
		$numbers = $this->overview->get( self::NOW );
		$this->assertNotNull( $numbers );
		$this->assertSame( 0, $numbers['not_copied'] );

		$copy = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT email_id FROM %i WHERE legacy_id IS NOT NULL ORDER BY email_id ASC LIMIT 1', self::table( StoreSchema::EMAILS ) ) );
		$this->assertGreaterThan( 0, $copy );
		$this->assertSame( 1, ( new DeleteService( new EmailRepository( $wpdb ) ) )->delete( array( $copy ), PHP_INT_MAX ) );

		$this->assertFalse( get_transient( OldLogOverview::CACHE ), 'The delete clears the cached numbers.' );
		$after = $this->overview->get( self::NOW + 60 );
		$this->assertNotNull( $after );
		$this->assertSame( array( 3, 1 ), array( $after['total'], $after['not_copied'] ) );
	}

	/**
	 * Without the old table there are no numbers and no cache.
	 */
	public function test_no_old_table(): void {
		global $wpdb;
		$this->old();
		$this->assertNotNull( $this->overview->get( self::NOW ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::legacy_table() ) );

		$this->assertNull( $this->overview->get( self::NOW ) );
		$this->assertFalse( get_transient( OldLogOverview::CACHE ) );
	}
}

<?php
/**
 * Base class for the old-log migration and delete tests (checkpoint 1G, D36).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixtures and checks in the disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Migration;

use wpdb;
use WPVibes\WPMailLog\Application\Logs\LogList;
use WPVibes\WPMailLog\Application\Logs\LogQuery;
use WPVibes\WPMailLog\Application\Migration\MigrationService;
use WPVibes\WPMailLog\Application\Migration\OldLogOverview;
use WPVibes\WPMailLog\Domain\Migration\LegacyRowMapper;
use WPVibes\WPMailLog\Domain\Migration\MigrationState;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyTableRemover;
use WPVibes\WPMailLog\Infrastructure\WordPress\MigrationLock;
use WPVibes\WPMailLog\Infrastructure\WordPress\OptionRow;
use WPVibes\WPMailLog\Tests\Integration\Store\StoreTestCase;

/**
 * Real tables per test (the legacy table from the unmodified v1.1.6 class, the
 * store provisioned), synthetic old rows only, and a clock the test moves:
 * each insert into the email table advances it by one second.
 */
abstract class MigrationTestCase extends StoreTestCase {

	/**
	 * Fixed "now" of the tests: 2026-12-20 12:00:00 UTC.
	 */
	protected const NOW = 1797768000;

	/**
	 * Migration under test.
	 *
	 * @var MigrationService
	 */
	protected MigrationService $migration;

	/**
	 * Old-log numbers.
	 *
	 * @var OldLogOverview
	 */
	protected OldLogOverview $overview;

	/**
	 * Old-log delete.
	 *
	 * @var LegacyTableRemover
	 */
	protected LegacyTableRemover $remover;

	/**
	 * Old table reads.
	 *
	 * @var LegacyEntryRepository
	 */
	protected LegacyEntryRepository $legacy;

	/**
	 * Test clock, in seconds.
	 *
	 * @var float
	 */
	protected float $clock = 1000.0;

	/**
	 * Provisions the store and builds the services on the global connection.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->provision();
		$this->forget_migration();
		update_option( 'timezone_string', 'Asia/Kolkata' );
		$this->build();
		add_filter( 'query', array( $this, 'tick_on_insert' ) );
	}

	/**
	 * Removes the migration options, cache and event.
	 */
	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'tick_on_insert' ) );
		$this->forget_migration();
		delete_option( 'timezone_string' );
		parent::tear_down();
	}

	/**
	 * Advances the clock by one second for each insert into the email table.
	 *
	 * @param string $query Query.
	 */
	public function tick_on_insert( string $query ): string {
		if ( str_starts_with( $query, 'INSERT INTO `' . self::table( StoreSchema::EMAILS ) . '`' ) ) {
			++$this->clock;
		}

		return $query;
	}

	/**
	 * Builds the services as Plugin does, on a connection.
	 *
	 * @param wpdb|null $db         Connection; the global one by default.
	 * @param bool      $real_clock Whether to use the real time instead of the test clock.
	 */
	protected function build( ?wpdb $db = null, bool $real_clock = false ): void {
		global $wpdb;
		$db              = $db ?? $wpdb;
		$this->legacy    = new LegacyEntryRepository( $db );
		$emails          = new EmailRepository( $db );
		$lock            = new MigrationLock( $db );
		$state           = new OptionRow( $db, MigrationService::STATE_OPTION );
		$control         = new OptionRow( $db, MigrationService::CONTROL_OPTION );
		$this->overview  = new OldLogOverview( $this->legacy, $emails );
		$this->migration = new MigrationService( $this->legacy, $emails, $lock, $state, $control, new LegacyRowMapper( wp_timezone() ), $this->overview, $real_clock ? null : fn(): float => $this->clock );
		$this->remover   = new LegacyTableRemover( $db, $this->legacy, $lock, $state, $control, $this->overview );
	}

	/**
	 * Deletes the migration state, request, cached numbers and event.
	 */
	protected function forget_migration(): void {
		delete_option( MigrationService::STATE_OPTION );
		delete_option( MigrationService::CONTROL_OPTION );
		delete_transient( OldLogOverview::CACHE );
		delete_transient( LogList::OLD_TOTAL_CACHE );
		wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
	}

	/**
	 * Inserts an old row as v1.1.6 would have; returns its ID.
	 *
	 * @param array<string, string|int|null> $row Column values; defaults fill the rest.
	 */
	protected function old( array $row = array() ): int {
		global $wpdb;
		$row = array_merge(
			array(
				'to_email'         => 'old@example.test',
				'subject'          => 'Old subject',
				'message'          => '<p>Old body</p>',
				'headers'          => '',
				'attachments'      => 'false',
				'sent_date'        => '2026-12-19 17:30:00',
				'captured_gmt'     => '2026-12-19 12:00:00',
				'attachments_file' => '',
			),
			$row
		);
		$this->assertSame( 1, $wpdb->insert( self::legacy_table(), $row ) );

		return (int) $wpdb->insert_id;
	}

	/**
	 * Inserts $count old rows with subjects "Old 1", "Old 2", …; returns their IDs.
	 *
	 * @param int                            $count Rows.
	 * @param array<string, string|int|null> $row   Shared column values.
	 * @return list<int>
	 */
	protected function olds( int $count, array $row = array() ): array {
		$ids = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$ids[] = $this->old( array_merge( array( 'subject' => "Old {$i}" ), $row ) );
		}

		return $ids;
	}

	/**
	 * Runs until the migration is no longer running (each run 60 test seconds).
	 */
	protected function run_to_end(): MigrationState {
		for ( $i = 0; $i < 1000; $i++ ) {
			$state = $this->migration->run( 60 );
			$this->assertNotNull( $state );
			if ( MigrationState::RUNNING !== $state->status ) {
				return $state;
			}
		}
		$this->fail( 'The migration did not end.' );
	}

	/**
	 * Legacy IDs of the copied rows, in order.
	 *
	 * @return list<int>
	 */
	protected static function copied_ids(): array {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT legacy_id FROM %i WHERE legacy_id IS NOT NULL ORDER BY legacy_id ASC, email_id ASC', self::table( StoreSchema::EMAILS ) ) ) );
	}

	/**
	 * Old IDs that still show in the list's old part (not copied under D35).
	 *
	 * @return list<int>
	 */
	protected function uncopied_ids(): array {
		$rows = $this->legacy->uncopied( LogQuery::from_v2( array() ), 0, 100000, true );
		$this->assertIsArray( $rows );
		$ids = array_map( static fn( array $row ): int => (int) $row['id'], $rows );
		sort( $ids );

		return $ids;
	}

	/**
	 * Asserts the end counts of a finished migration add up to the rows in scope.
	 *
	 * @param MigrationState $state           State.
	 * @param int            $copied          Expected copied.
	 * @param int            $already         Expected already copied.
	 * @param int            $copy_failed     Expected skipped after failed inserts.
	 * @param int            $unreadable_date Expected skipped for dates.
	 */
	protected function assert_done( MigrationState $state, int $copied, int $already = 0, int $copy_failed = 0, int $unreadable_date = 0 ): void {
		$this->assertSame( MigrationState::DONE, $state->status );
		$this->assertSame(
			array( $copied, $already, $copy_failed, $unreadable_date ),
			array( $state->copied, $state->already_copied, $state->copy_failed, $state->unreadable_date )
		);
		$this->assertSame( $state->handled(), $state->in_scope, 'Copied, already copied and skipped add up to the rows in scope.' );
		$this->assertEquals( $state, $this->migration->state(), 'The stored state matches.' );
		$this->assertFalse( wp_next_scheduled( MigrationService::CRON_HOOK ), 'No run is left scheduled.' );
	}

	/**
	 * Opens a second connection to the test database for the current site.
	 */
	protected static function other_connection(): wpdb {
		return self::second_connection();
	}
}

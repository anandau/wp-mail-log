<?php
/**
 * Automatic clean-up (Phase 2, 2D, D52).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Application\Logs\DeleteService;
use WPVibes\WPMailLog\Application\Retention\RetentionService;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\MigrationLock;
use WPVibes\WPMailLog\Infrastructure\WordPress\SettingsStore;

/**
 * Off until switched on; deletes only new-table emails older than the
 * chosen days, in budgeted batches; never touches the old table.
 */
final class Phase2RetentionTest extends V2TestCase {

	/**
	 * "Now" for every test: 2026-12-22 12:00:00 UTC.
	 */
	private const NOW = 1797940800;

	/**
	 * Starts every test with no setting, state or scheduled run.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->empty_legacy();
		delete_option( SettingsStore::OPTION );
		delete_option( RetentionService::STATE );
		wp_clear_scheduled_hook( RetentionService::CRON_HOOK );
		wp_clear_scheduled_hook( RetentionService::CRON_HOOK, array( RetentionService::CONTINUE ) );
	}

	/**
	 * Removes what a test scheduled.
	 */
	public function tear_down(): void {
		wp_clear_scheduled_hook( RetentionService::CRON_HOOK );
		wp_clear_scheduled_hook( RetentionService::CRON_HOOK, array( RetentionService::CONTINUE ) );
		parent::tear_down();
	}

	/**
	 * The service with a clock.
	 *
	 * @param callable|null $clock Current time; NOW when null.
	 *
	 * @phpstan-param (callable(): int)|null $clock
	 */
	private function service( ?callable $clock = null ): RetentionService {
		global $wpdb;
		$emails = new EmailRepository( $wpdb );

		return new RetentionService( new SettingsStore(), $emails, new DeleteService( $emails ), $wpdb, $clock ?? static fn(): int => self::NOW );
	}

	/**
	 * An email logged $days days before NOW.
	 *
	 * @param float $days Age in days.
	 */
	private function email_aged( float $days ): int {
		return $this->insert_email( array( 'created_gmt' => gmdate( 'Y-m-d H:i:s', (int) ( self::NOW - $days * DAY_IN_SECONDS ) ) ) );
	}

	/**
	 * Email IDs still in the table.
	 *
	 * @return list<int>
	 */
	private function remaining(): array {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT email_id FROM %i ORDER BY email_id', $wpdb->prefix . StoreSchema::EMAILS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the disposable database.
	}

	/**
	 * Off by default: nothing scheduled, nothing deleted, the option not even created.
	 */
	public function test_off_until_switched_on(): void {
		$old = $this->email_aged( 4000 );

		$data = $this->data( '/wml/v2/settings' );
		$this->assertSame( 0, $data['retention_days'] );
		$this->assertSame( array( 7, 14, 30, 60, 90, 180, 365 ), $data['retention_choices'] );
		$this->assertNull( $data['last_run'] );
		$this->assertNull( $data['next_run'] );

		$this->assertNull( $this->service()->run() );
		$this->assertSame( array( $old ), $this->remaining() );
		$this->assertFalse( wp_next_scheduled( RetentionService::CRON_HOOK ) );
		$this->assertFalse( get_option( SettingsStore::OPTION ) );
	}

	/**
	 * Saving schedules the daily run; switching off removes every scheduled run.
	 */
	public function test_saving_schedules_and_switching_off_unschedules(): void {
		$response = $this->post_json( '/wml/v2/settings', array( 'retention_days' => 30 ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 30, $response->get_data()['retention_days'] );
		$this->assertIsString( $response->get_data()['next_run'] );
		$this->assertIsInt( wp_next_scheduled( RetentionService::CRON_HOOK ) );
		$this->assertSame( 'daily', wp_get_schedule( RetentionService::CRON_HOOK ) );

		global $wpdb;
		$this->assertSame( 'off', $wpdb->get_var( $wpdb->prepare( 'SELECT autoload FROM %i WHERE option_name = %s', $wpdb->options, SettingsStore::OPTION ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the disposable database.

		wp_schedule_single_event( self::NOW + 60, RetentionService::CRON_HOOK, array( RetentionService::CONTINUE ) );
		$response = $this->post_json( '/wml/v2/settings', array( 'retention_days' => 0 ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $response->get_data()['retention_days'] );
		$this->assertNull( $response->get_data()['next_run'] );
		$this->assertFalse( wp_next_scheduled( RetentionService::CRON_HOOK ) );
		$this->assertFalse( wp_next_scheduled( RetentionService::CRON_HOOK, array( RetentionService::CONTINUE ) ) );
	}

	/**
	 * Only allowed values are saved.
	 *
	 * @dataProvider invalid_days
	 *
	 * @param mixed $days Submitted value.
	 */
	public function test_invalid_values_are_refused( $days ): void {
		$response = $this->post_json( '/wml/v2/settings', array( 'retention_days' => $days ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 0, ( new SettingsStore() )->retention_days() );
	}

	/**
	 * Values outside 0–3650 days or not whole numbers.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function invalid_days(): array {
		return array(
			'negative' => array( -1 ),
			'too long' => array( 3651 ),
			'fraction' => array( 1.5 ),
			'text'     => array( 'thirty' ),
		);
	}

	/**
	 * Only administrators read, preview or change the setting.
	 */
	public function test_administrators_only(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->get( '/wml/v2/settings' )->get_status() );
		$this->assertSame( 403, $this->get( '/wml/v2/settings/retention-preview', array( 'days' => 7 ) )->get_status() );
		$this->assertSame( 403, $this->post_json( '/wml/v2/settings', array( 'retention_days' => 7 ) )->get_status() );
		$this->assertSame( 0, ( new SettingsStore() )->retention_days() );
	}

	/**
	 * The preview counts what a run would delete now, and deletes nothing.
	 */
	public function test_preview_counts_without_deleting(): void {
		$this->email_aged( 40 );
		$this->email_aged( 31 );
		$this->email_aged( 29 );

		$this->assertSame( 2, $this->service()->preview( 30 ) );
		$this->assertSame( 3, $this->service()->preview( 1 ) );
		$this->assertSame( 0, $this->service()->preview( 365 ) );
		$this->assertCount( 3, $this->remaining() );
		$this->assertSame( 400, $this->get( '/wml/v2/settings/retention-preview', array( 'days' => 0 ) )->get_status() );
	}

	/**
	 * A run deletes new-table emails older than the limit, keeps newer ones
	 * and the old table, records its outcome and clears the list's totals.
	 */
	public function test_run_deletes_only_old_new_table_emails(): void {
		global $wpdb;
		$gone   = array( $this->email_aged( 400 ), $this->email_aged( 31 ) );
		$kept   = array( $this->email_aged( 29 ), $this->email_aged( 0 ) );
		$legacy = $this->insert_legacy( array( 'sent_date' => '2000-01-01 00:00:00' ) );
		( new SettingsStore() )->save_retention( 30 );
		set_transient( 'wml_email_totals', array( 'cached' ), HOUR_IN_SECONDS );

		$this->assertSame( 2, $this->service()->run() );

		$left = $this->remaining();
		foreach ( $gone as $id ) {
			$this->assertNotContains( $id, $left );
		}
		foreach ( $kept as $id ) {
			$this->assertContains( $id, $left );
		}
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id = %d', $wpdb->prefix . 'wml_entries', $legacy ) ), 'The old table is never touched.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the disposable database.
		$this->assertFalse( get_transient( 'wml_email_totals' ) );
		$this->assertSame(
			array(
				'ran'      => self::NOW,
				'deleted'  => 2,
				'complete' => true,
				'error'    => false,
			),
			$this->service()->last_run()
		);
		$this->assertFalse( wp_next_scheduled( RetentionService::CRON_HOOK, array( RetentionService::CONTINUE ) ) );

		$last = $this->data( '/wml/v2/settings' )['last_run'];
		$this->assertIsArray( $last );
		$this->assertSame( 2, $last['deleted'] );
		$this->assertTrue( $last['complete'] );
	}

	/**
	 * When the time budget runs out, the run stops after the current batch
	 * and schedules a follow-up a minute later.
	 */
	public function test_a_spent_budget_schedules_a_follow_up(): void {
		$this->email_aged( 100 );
		$this->email_aged( 90 );
		( new SettingsStore() )->save_retention( 30 );
		$calls = 0;
		$clock = static function () use ( &$calls ): int {
			++$calls;

			return self::NOW + ( $calls > 2 ? RetentionService::BUDGET : 0 );
		};

		$this->assertSame( 2, $this->service( $clock )->run() );

		$state = $this->service()->last_run();
		$this->assertIsArray( $state );
		$this->assertFalse( $state['complete'] );
		$this->assertSame( self::NOW + RetentionService::BUDGET + MINUTE_IN_SECONDS, wp_next_scheduled( RetentionService::CRON_HOOK, array( RetentionService::CONTINUE ) ) );
	}

	/**
	 * Switching off during a run stops it before the next batch.
	 */
	public function test_switching_off_stops_a_run(): void {
		$this->email_aged( 100 );
		( new SettingsStore() )->save_retention( 30 );
		$calls = 0;
		$clock = static function () use ( &$calls ): int {
			if ( 2 === ++$calls ) {
				( new SettingsStore() )->save_retention( 0 );
			}

			return self::NOW;
		};

		$this->assertSame( 0, $this->service( $clock )->run() );
		$this->assertCount( 1, $this->remaining() );
		$this->assertFalse( wp_next_scheduled( RetentionService::CRON_HOOK, array( RetentionService::CONTINUE ) ) );
	}

	/**
	 * Stores a retention the way another request does: in the database only,
	 * leaving this request's cached option as it was.
	 *
	 * @param int $days Days.
	 */
	private function save_elsewhere( int $days ): void {
		global $wpdb;
		$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( array( 'retention_days' => $days ) ) ), array( 'option_name' => SettingsStore::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulates another request in the disposable database.
	}

	/**
	 * Review F1: switching off, or keeping emails longer, in another request
	 * stops a run before its next batch, though this request's option cache
	 * still holds the old value; no follow-up is scheduled.
	 *
	 * @dataProvider changed_elsewhere
	 *
	 * @param int $days Retention saved by the other request.
	 */
	public function test_a_change_in_another_request_stops_the_run( int $days ): void {
		$this->email_aged( 100 );
		$this->email_aged( 90 );
		$settings = new SettingsStore();
		$settings->save_retention( 30 );
		$this->assertSame( 30, $settings->retention_days(), 'The option is cached in this request.' );
		$calls = 0;
		$clock = function () use ( &$calls, $days ): int {
			if ( 2 === ++$calls ) {
				$this->save_elsewhere( $days ); // Before the first batch.
			}

			return self::NOW;
		};

		$this->assertSame( 0, $this->service( $clock )->run() );
		$this->assertSame( 30, $settings->retention_days(), 'The cache still says 30 days.' );
		$this->assertCount( 2, $this->remaining() );
		$this->assertFalse( wp_next_scheduled( RetentionService::CRON_HOOK, array( RetentionService::CONTINUE ) ) );
	}

	/**
	 * Off, and a longer retention.
	 *
	 * @return array<string, array{0: int}>
	 */
	public static function changed_elsewhere(): array {
		return array(
			'switched off' => array( 0 ),
			'kept longer'  => array( 365 ),
		);
	}

	/**
	 * Review F1: a setting that cannot be read stops the run; nothing more is deleted.
	 */
	public function test_an_unreadable_setting_stops_the_run(): void {
		$this->email_aged( 100 );
		( new SettingsStore() )->save_retention( 30 );
		$filter = static fn( string $query ): string => str_contains( $query, 'SELECT option_value FROM' ) && str_contains( $query, SettingsStore::OPTION ) ? 'SELECT broken FROM' : $query;
		add_filter( 'query', $filter );
		try {
			$this->assertNull( $this->service()->run(), 'Unreadable at the start: no run.' );
		} finally {
			remove_filter( 'query', $filter );
		}
		$this->assertCount( 1, $this->remaining() );

		$calls = 0;
		$clock = static function () use ( &$calls, $filter ): int {
			if ( 2 === ++$calls ) {
				add_filter( 'query', $filter );
			}

			return self::NOW;
		};
		try {
			$this->assertSame( 0, $this->service( $clock )->run() );
		} finally {
			remove_filter( 'query', $filter );
		}
		$state = $this->service()->last_run();
		$this->assertIsArray( $state );
		$this->assertTrue( $state['error'] );
		$this->assertCount( 1, $this->remaining() );
		$this->assertFalse( wp_next_scheduled( RetentionService::CRON_HOOK, array( RetentionService::CONTINUE ) ) );
	}

	/**
	 * A failed read ends the run with an error and no follow-up; nothing is deleted.
	 */
	public function test_a_failed_read_is_recorded(): void {
		$this->email_aged( 100 );
		( new SettingsStore() )->save_retention( 30 );
		$filter = static fn( string $query ): string => str_contains( $query, 'ORDER BY created_gmt ASC, email_id ASC' ) ? 'SELECT broken FROM' : $query;
		add_filter( 'query', $filter );
		try {
			$this->assertSame( 0, $this->service()->run() );
		} finally {
			remove_filter( 'query', $filter );
		}

		$state = $this->service()->last_run();
		$this->assertIsArray( $state );
		$this->assertTrue( $state['error'] );
		$this->assertFalse( $state['complete'] );
		$this->assertCount( 1, $this->remaining() );
		$this->assertFalse( wp_next_scheduled( RetentionService::CRON_HOOK, array( RetentionService::CONTINUE ) ) );
	}

	/**
	 * Two runs never overlap: while another holds the lock, a run does nothing.
	 */
	public function test_runs_do_not_overlap(): void {
		global $wpdb;
		$this->email_aged( 100 );
		( new SettingsStore() )->save_retention( 30 );
		$name = ( new MigrationLock( $wpdb, 'ret' ) )->name();
		$this->assertIsString( $name );
		$other = new \wpdb( (string) DB_USER, (string) DB_PASSWORD, (string) DB_NAME, (string) DB_HOST );
		$other->suppress_errors( true );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
		try {
			$this->assertNull( $this->service()->run() );
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$other->close();
		}

		$this->assertCount( 1, $this->remaining() );
		$this->assertNull( $this->service()->last_run() );
		$this->assertSame( 1, $this->service()->run(), 'Once the lock is free the run proceeds.' );
	}

	/**
	 * A run deletes in batches until no old email remains.
	 */
	public function test_more_than_one_batch(): void {
		global $wpdb;
		$table  = $wpdb->prefix . StoreSchema::EMAILS;
		$values = array();
		for ( $i = 0; $i < RetentionService::BATCH + 20; $i++ ) {
			$values[] = $wpdb->prepare( "(%s, 'captured', '2020-01-01 00:00:00', '[]', '', '', '[]', '[]', '[]', 'core', 'core', 'high', 'frontend', %s, 1)", wp_generate_uuid4(), str_repeat( 'b', 32 ) );
		}
		$wpdb->query( "INSERT INTO {$table} (attempt_uuid, origin, created_gmt, recipients, subject, message, headers, attachments, embeds, source_type, source_slug, source_confidence, context, request_id, call_no) VALUES " . implode( ', ', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Fixture in the disposable database; values prepared above.
		$kept = $this->email_aged( 1 );
		( new SettingsStore() )->save_retention( 7 );

		$this->assertSame( RetentionService::BATCH + 20, $this->service()->run() );
		$this->assertSame( array( $kept ), $this->remaining() );
	}

	/**
	 * Deactivation removes the scheduled runs; activation restores the daily one while on.
	 */
	public function test_deactivation_and_activation(): void {
		( new SettingsStore() )->save_retention( 14 );
		$this->service()->schedule();
		$this->service()->unschedule();
		$this->assertFalse( wp_next_scheduled( RetentionService::CRON_HOOK ) );

		$this->service()->schedule();
		$this->assertIsInt( wp_next_scheduled( RetentionService::CRON_HOOK ) );
	}
}

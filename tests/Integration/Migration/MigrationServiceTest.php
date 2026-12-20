<?php
/**
 * D36: the optional, resumable copy of the old log.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixtures and checks in the disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Migration;

use Closure;
use RuntimeException;
use WPVibes\WPMailLog\Application\Migration\MigrationRefused;
use WPVibes\WPMailLog\Application\Migration\MigrationService;
use WPVibes\WPMailLog\Domain\Migration\MigrationState;
use WPVibes\WPMailLog\Domain\Storage\LegacyIdentity;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\OptionRow;

/**
 * The D36 test list for the migration (docs/PHASE_1C_STORAGE.md): scopes,
 * batch sizes, failed inserts, interruption, concurrent runners, duplicates,
 * unreadable dates, cancel, rows after the snapshot and identity.
 *
 * @covers \WPVibes\WPMailLog\Application\Migration\MigrationService
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository::insert_migrated
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository
 * @group candidate
 * @group decision-d36
 */
final class MigrationServiceTest extends MigrationTestCase {

	/**
	 * Inserts made to fail by fail_broken().
	 *
	 * @var int
	 */
	private int $failed_inserts = 0;

	/**
	 * Removes the failure filter.
	 */
	public function tear_down(): void {
		remove_filter( 'query', array( $this, 'fail_broken' ) );
		parent::tear_down();
	}

	/**
	 * Makes every insert of a copy whose subject is "Broken" fail.
	 *
	 * @param string $query Query.
	 */
	public function fail_broken( string $query ): string {
		if ( str_starts_with( $query, 'INSERT INTO `' . self::table( StoreSchema::EMAILS ) . '`' ) && str_contains( $query, "'Broken'" ) ) {
			++$this->failed_inserts;

			return 'INSERT INTO `wml_missing_table_for_test` (a) VALUES (1)';
		}

		return $query;
	}

	/**
	 * A copied row has every D34 column: content as stored, the defaults for
	 * what v1.1.6 did not record, and the row's ID and identity key.
	 */
	public function test_copy_has_the_d34_columns(): void {
		global $wpdb;
		$id  = $this->old(
			array(
				'to_email'         => 'a@example.test, B <b@example.test>',
				'subject'          => 'Ünïcödé 📧 <b>subject</b>',
				'message'          => "<p>Body</p>\r\nline",
				'headers'          => "From: Site <site@example.test>\r\nCc: c@example.test",
				'attachments'      => 'true',
				'attachments_file' => '/2026/12/a.pdf,/2026/12/b.pdf',
			)
		);
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::legacy_table(), $id ), ARRAY_A );
		$this->assertIsArray( $row );

		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assert_done( $this->run_to_end(), 1 );

		$copies = self::rows( StoreSchema::EMAILS );
		$this->assertCount( 1, $copies );
		$copy = $copies[0];
		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', (string) $copy['attempt_uuid'] );
		unset( $copy['email_id'], $copy['attempt_uuid'] );
		$this->assertSame(
			array(
				'origin'            => 'migrated',
				'legacy_id'         => (string) $id,
				'legacy_key'        => LegacyIdentity::key( $row ),
				'created_gmt'       => '2026-12-19 12:00:00',
				'recipients'        => '["a@example.test","B <b@example.test>"]',
				'subject'           => 'Ünïcödé 📧 <b>subject</b>',
				'message'           => "<p>Body</p>\r\nline",
				'headers'           => '["From: Site <site@example.test>","Cc: c@example.test"]',
				'attachments'       => '[{"ref":"/2026/12/a.pdf"},{"ref":"/2026/12/b.pdf"}]',
				'embeds'            => '[]',
				'source_type'       => 'unknown',
				'source_slug'       => '',
				'source_confidence' => 'low',
				'context'           => 'unknown',
				'request_id'        => '',
				'call_no'           => '0',
			),
			$copy
		);
		$this->assertSame( array(), $this->uncopied_ids(), 'The copied row no longer shows in the old part.' );
	}

	/**
	 * Scopes, with ID gaps and out-of-scope rows after the last match.
	 *
	 * @return array<string, array{string, list<string>}>
	 */
	public static function scopes(): array {
		return array(
			'all'          => array( MigrationState::SCOPE_ALL, array( 'a', 'b', 'c', 'd', 'e' ) ),
			'last 30 days' => array( MigrationState::SCOPE_30_DAYS, array( 'b', 'c', 'd', 'e' ) ),
			'last 7 days'  => array( MigrationState::SCOPE_7_DAYS, array( 'c', 'd' ) ),
		);
	}

	/**
	 * Each scope copies exactly its rows (sent_date compared as site-local
	 * text; the site is in Asia/Kolkata), and leaves the others in the old part.
	 *
	 * @dataProvider scopes
	 *
	 * @param string   $scope    Scope.
	 * @param string[] $expected Subjects copied.
	 *
	 * @phpstan-param list<string> $expected
	 */
	public function test_scope_copies_its_rows( string $scope, array $expected ): void {
		global $wpdb;
		$sent = array(
			'a' => '2026-10-01 10:00:00', // Older than 30 days.
			'b' => '2026-11-20 17:30:00', // Exactly the 30-day cutoff.
			'c' => '2026-12-13 17:30:00', // Exactly the 7-day cutoff.
			'd' => '2026-12-20 17:00:00',
			'e' => '2026-12-13 17:29:59', // One second before the 7-day cutoff, after the last match.
		);
		$ids  = array();
		foreach ( $sent as $subject => $date ) {
			$ids[ $subject ] = $this->old(
				array(
					'subject'   => $subject,
					'sent_date' => $date,
				)
			);
			$this->old( array( 'subject' => 'gap' ) ); // Deleted below: an ID gap after each row.
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE subject = %s', self::legacy_table(), 'gap' ) );

		$state = $this->migration->start( $scope, self::NOW );
		$this->assertSame(
			MigrationState::SCOPE_ALL === $scope ? null : array(
				'30' => '2026-11-20 17:30:00',
				'7'  => '2026-12-13 17:30:00',
			)[ $scope ],
			$state->cutoff
		);
		$this->assert_done( $this->run_to_end(), count( $expected ) );

		$this->assertSame( $expected, array_column( self::rows( StoreSchema::EMAILS ), 'subject' ) );
		$left = array_values( array_diff( array_keys( $sent ), $expected ) );
		$this->assertSame( array_map( static fn( string $s ): int => $ids[ $s ], $left ), $this->uncopied_ids() );
	}

	/**
	 * A scope with no matching row ends at once, with nothing copied.
	 */
	public function test_scope_with_no_rows_ends_at_once(): void {
		$this->old( array( 'sent_date' => '2026-01-01 10:00:00' ) );

		$this->migration->start( MigrationState::SCOPE_7_DAYS, self::NOW );
		$state = $this->migration->run( 60 );

		$this->assertNotNull( $state );
		$this->assert_done( $state, 0 );
		$this->assertSame( 0, $state->in_scope );
	}

	/**
	 * Old-log sizes around the batch size.
	 *
	 * @return array<string, array{int}>
	 */
	public static function sizes(): array {
		return array(
			'0'   => array( 0 ),
			'1'   => array( 1 ),
			'499' => array( 499 ),
			'500' => array( 500 ),
			'501' => array( 501 ),
		);
	}

	/**
	 * Every row is copied once, in order, whatever the batch boundaries.
	 *
	 * @dataProvider sizes
	 *
	 * @param int $count Old rows.
	 */
	public function test_sizes_around_the_batch( int $count ): void {
		$ids = $this->olds( $count );

		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assert_done( $this->run_to_end(), $count );

		$this->assertSame( $ids, self::copied_ids() );
		$this->assertSame( array(), $this->uncopied_ids() );
	}

	/**
	 * A failed insert stops the run before that row; it is retried, and after
	 * three failures counted as copy_failed and left in the old part. It is
	 * never passed over silently.
	 */
	public function test_failed_insert_is_retried_then_skipped(): void {
		$first  = $this->old( array( 'subject' => 'Fine 1' ) );
		$broken = $this->old( array( 'subject' => 'Broken' ) );
		$last   = $this->old( array( 'subject' => 'Fine 2' ) );
		add_filter( 'query', array( $this, 'fail_broken' ) );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		wp_clear_scheduled_hook( MigrationService::CRON_HOOK );

		foreach ( array( 1, 2 ) as $try ) {
			$state = $this->migration->run( 60 );
			$this->assertNotNull( $state );
			$this->assertSame( MigrationState::RUNNING, $state->status );
			$this->assertSame( array( $first, $broken, $try ), array( $state->cursor, $state->failing_id, $state->failing_tries ), "Try {$try}: the cursor stays before the row." );
			$this->assertSame( array( $first ), self::copied_ids(), "Try {$try}: no later row is copied." );
			$this->assertGreaterThanOrEqual( time() + MigrationService::RETRY_DELAY - 5, (int) wp_next_scheduled( MigrationService::CRON_HOOK ), 'The retry waits.' );
			wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
		}

		$this->assert_done( $this->run_to_end(), 2, 0, 1 );
		$this->assertSame( 3, $this->failed_inserts );
		$this->assertSame( array( $first, $last ), self::copied_ids() );
		$this->assertSame( array( $broken ), $this->uncopied_ids(), 'The skipped row stays in the old part.' );
	}

	/**
	 * Fails the next batch read of the old table.
	 *
	 * @param string $query Query.
	 */
	public function fail_batch_read( string $query ): string {
		if ( str_starts_with( $query, 'SELECT e.*, ' ) ) {
			remove_filter( 'query', array( $this, 'fail_batch_read' ) );

			return 'SELECT * FROM `wml_missing_table_for_test`';
		}

		return $query;
	}

	/**
	 * A failed batch read is not taken for the end: the migration stays
	 * running, retries later, and then finishes with every row.
	 */
	public function test_failed_batch_read_is_retried(): void {
		$ids = $this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
		add_filter( 'query', array( $this, 'fail_batch_read' ) );

		$state = $this->migration->run( 60 );

		$this->assertNotNull( $state );
		$this->assertSame( array( MigrationState::RUNNING, 0, null ), array( $state->status, $state->handled(), $state->in_scope ) );
		$this->assertGreaterThanOrEqual( time() + MigrationService::RETRY_DELAY - 5, (int) wp_next_scheduled( MigrationService::CRON_HOOK ) );
		$this->assert_done( $this->run_to_end(), 2 );
		$this->assertSame( $ids, self::copied_ids() );
	}

	/**
	 * A run that reaches its time limit stops after the row it was on; the next run resumes after it.
	 */
	public function test_interrupted_run_resumes(): void {
		$ids = $this->olds( 7 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );

		$state = $this->migration->run( 3 ); // Each insert takes one test second.

		$this->assertNotNull( $state );
		$this->assertSame( array( MigrationState::RUNNING, $ids[2], 3 ), array( $state->status, $state->cursor, $state->copied ) );
		$this->assertEquals( $state, $this->migration->state(), 'Saved after each row.' );
		$this->assertNotFalse( wp_next_scheduled( MigrationService::CRON_HOOK ), 'The next cron run is chained.' );

		$this->assert_done( $this->run_to_end(), 7 );
		$this->assertSame( $ids, self::copied_ids() );
	}

	/**
	 * A row copied just before an interruption that lost its cursor (for
	 * example the process ended between the insert and the save) is found
	 * again on resume and counted as already copied, never copied twice.
	 */
	public function test_copy_before_lost_cursor_counts_as_already_copied(): void {
		$ids = $this->olds( 3 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->migration->run( 1 );
		$saved = $this->migration->state();
		$this->assertNotNull( $saved );
		$this->assertSame( array( $ids[0], 1 ), array( $saved->cursor, $saved->copied ) );
		$this->migration->run( 1 ); // Copies the second row ...
		update_option( MigrationService::STATE_OPTION, $saved->to_array(), false ); // ... whose cursor is then lost.

		$this->assert_done( $this->run_to_end(), 2, 1 );
		$this->assertSame( $ids, self::copied_ids() );
	}

	/**
	 * While another connection holds the lock, a run returns at once without
	 * copying, and start and a second run cannot overlap it.
	 */
	public function test_concurrent_runner_waits_for_the_lock(): void {
		global $wpdb;
		$this->olds( 3 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$other = self::other_connection();
		$name  = 'wml_mig_' . md5( (string) $wpdb->get_var( 'SELECT DATABASE()' ) . '|' . $wpdb->prefix );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );

		$state = $this->migration->run( 60 );

		$this->assertNotNull( $state );
		$this->assertSame( array( MigrationState::RUNNING, 0, 0 ), array( $state->status, $state->cursor, $state->copied ) );
		$this->assertSame( array(), self::copied_ids() );
		try {
			$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
			$this->fail( 'Start must be refused while the lock is held.' );
		} catch ( MigrationRefused $refused ) {
			$this->assertSame( MigrationRefused::MIGRATION_RUNNING, $refused->reason );
		}

		$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		$other->close();
		$this->assert_done( $this->run_to_end(), 3 );
	}

	/**
	 * A second migration over rows already copied copies nothing again.
	 */
	public function test_second_migration_counts_duplicates(): void {
		$ids = $this->olds( 4 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assert_done( $this->run_to_end(), 4 );

		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assert_done( $this->run_to_end(), 0, 4 );

		$this->assertSame( $ids, self::copied_ids() );
	}

	/**
	 * A row with neither date readable is skipped as unreadable_date and stays
	 * in the old part; a dated scope never selects it.
	 */
	public function test_unreadable_dates_are_skipped(): void {
		$bad  = $this->old(
			array(
				'sent_date'    => 'yesterday',
				'captured_gmt' => '',
			)
		);
		$good = $this->old(
			array(
				'sent_date'    => '2026-12-19 17:30:00',
				'captured_gmt' => '',
			)
		);

		$this->migration->start( MigrationState::SCOPE_7_DAYS, self::NOW );
		$this->assert_done( $this->run_to_end(), 1 );
		$this->assertSame( array( $good ), self::copied_ids() );
		$this->assertSame( '2026-12-19 12:00:00', self::rows( StoreSchema::EMAILS )[0]['created_gmt'], 'sent_date read in the site time zone.' );

		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assert_done( $this->run_to_end(), 0, 1, 0, 1 );
		$this->assertSame( array( $bad ), $this->uncopied_ids() );
	}

	/**
	 * Pause stops runs, resume continues, cancel ends the migration and keeps
	 * what was copied; none of them is possible without a migration.
	 */
	public function test_pause_resume_and_cancel(): void {
		$ids = $this->olds( 6 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->migration->run( 2 );

		$this->assertSame( MigrationState::PAUSED, $this->migration->request( MigrationState::PAUSED )->status );
		$this->assertNull( $this->migration->requested(), 'Applied at once while no batch runs.' );
		$paused = $this->migration->run( 60 );
		$this->assertNotNull( $paused );
		$this->assertSame( array( MigrationState::PAUSED, 2 ), array( $paused->status, $paused->copied ), 'A paused migration copies nothing.' );

		$this->assertSame( MigrationState::RUNNING, $this->migration->request( MigrationState::RUNNING )->status );
		$this->assertNotFalse( wp_next_scheduled( MigrationService::CRON_HOOK ) );
		$this->migration->run( 2 );

		$cancelled = $this->migration->request( MigrationState::CANCELLED );
		$this->assertSame( MigrationState::CANCELLED, $cancelled->status );
		$this->assertNotNull( $cancelled->finished_gmt );
		$this->assertFalse( wp_next_scheduled( MigrationService::CRON_HOOK ) );
		$this->assertSame( array_slice( $ids, 0, 4 ), self::copied_ids(), 'Copied rows are kept as log entries.' );
		$this->assertSame( array_slice( $ids, 4 ), $this->uncopied_ids() );

		try {
			$this->migration->request( MigrationState::RUNNING );
			$this->fail( 'A cancelled migration cannot be resumed.' );
		} catch ( MigrationRefused $refused ) {
			$this->assertSame( MigrationRefused::NO_MIGRATION, $refused->reason );
		}
	}

	/**
	 * A pause requested while another runner holds the lock is applied by
	 * that runner before its next batch.
	 */
	public function test_pause_requested_during_a_run_is_applied_by_the_runner(): void {
		global $wpdb;
		$this->olds( 3 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$other = self::other_connection();
		$name  = 'wml_mig_' . md5( (string) $wpdb->get_var( 'SELECT DATABASE()' ) . '|' . $wpdb->prefix );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );

		$state = $this->migration->request( MigrationState::PAUSED );

		$this->assertSame( MigrationState::RUNNING, $state->status, 'Not applied while the lock is held.' );
		$this->assertSame( MigrationState::PAUSED, $this->migration->requested() );
		$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		$other->close();

		$state = $this->migration->run( 60 );
		$this->assertNotNull( $state );
		$this->assertSame( array( MigrationState::PAUSED, 0 ), array( $state->status, $state->copied ) );
		$this->assertNull( $this->migration->requested() );
	}

	/**
	 * Start is refused for an unknown scope, a missing old table, and while
	 * another migration is running or paused.
	 */
	public function test_start_refusals(): void {
		$this->old();
		$reasons = array();
		foreach ( array( '90', 'All', '' ) as $scope ) {
			try {
				$this->migration->start( $scope, self::NOW );
			} catch ( MigrationRefused $refused ) {
				$reasons[] = $refused->reason;
			}
		}
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->migration->request( MigrationState::PAUSED );
		try {
			$this->migration->start( MigrationState::SCOPE_7_DAYS, self::NOW );
		} catch ( MigrationRefused $refused ) {
			$reasons[] = $refused->reason;
		}

		$this->assertSame( array( 'invalid_scope', 'invalid_scope', 'invalid_scope', 'migration_exists' ), $reasons );
	}

	/**
	 * Rows v1.1.6 writes after the start (after a downgrade) wait for a later migration.
	 */
	public function test_rows_after_the_snapshot_wait(): void {
		$before = $this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->migration->run( 1 );
		$after = $this->old( array( 'subject' => 'Written after the start' ) );

		$this->assert_done( $this->run_to_end(), 2 );
		$this->assertSame( $before, self::copied_ids() );
		$this->assertSame( array( $after ), $this->uncopied_ids() );
		$overview = $this->overview->get( self::NOW );
		$this->assertNotNull( $overview );
		$this->assertSame( 1, $overview['not_copied'] );

		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assert_done( $this->run_to_end(), 1, 2 );
		$this->assertSame( array_merge( $before, array( $after ) ), self::copied_ids() );
	}

	/**
	 * The migration never writes the old table, wml_db_version or wpv_wml_settings.
	 */
	public function test_migration_leaves_the_old_log_unchanged(): void {
		$this->seed_legacy();
		$this->olds( 3 );
		$before = $this->legacy_snapshot();

		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assert_done( $this->run_to_end(), 5 );

		$this->assertSame( $before, $this->legacy_snapshot() );
	}

	/**
	 * Identity (D35): copy; drop; a downgraded v1.1.6 recreates the table and
	 * row 1 with other content; re-upgrade shows and copies the new row 1 and
	 * keeps the earlier copy. A restore that reuses an ID with other content
	 * is a new row; one with identical content is already copied. Deleting a
	 * copied record brings the old row back, and it can be copied again.
	 */
	public function test_identity_across_drop_restore_and_delete(): void {
		global $wpdb;
		$first = $this->old( array( 'subject' => 'Original 1' ) );
		$this->assertSame( 1, $first );
		$this->old( array( 'subject' => 'Original 2' ) );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assert_done( $this->run_to_end(), 2 );

		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::legacy_table() ) );
		delete_option( 'wml_db_version' );
		\WML\Classes\DbTable::wml_plugin_activated();
		$this->assertSame( 1, $this->old( array( 'subject' => 'After downgrade 1' ) ) );
		$this->assertSame( array( 1 ), $this->uncopied_ids(), 'The new row 1 shows as an old row.' );

		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assert_done( $this->run_to_end(), 1 );
		$this->assertSame( array( 'Original 1', 'Original 2', 'After downgrade 1' ), array_column( self::rows( StoreSchema::EMAILS ), 'subject' ), 'The earlier copy is kept.' );

		// A backup restore: ID 1 with the original content, ID 2 reused with other content.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::legacy_table() ) );
		delete_option( 'wml_db_version' );
		\WML\Classes\DbTable::wml_plugin_activated();
		$this->old(
			array(
				'id'      => 1,
				'subject' => 'Original 1',
			)
		);
		$this->old(
			array(
				'id'      => 2,
				'subject' => 'Restored 2, changed',
			)
		);
		$this->assertSame( array( 2 ), $this->uncopied_ids(), 'Same ID and identical content counts as copied; other content does not.' );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assert_done( $this->run_to_end(), 1, 1 );

		$copy = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT email_id FROM %i WHERE subject = %s', self::table( StoreSchema::EMAILS ), 'Restored 2, changed' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email_id = %d', self::table( StoreSchema::EMAILS ), $copy ) );
		$this->assertSame( array( 2 ), $this->uncopied_ids(), 'Deleting the copy brings the old row back.' );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assert_done( $this->run_to_end(), 1, 1 );
		$this->assertSame( array(), $this->uncopied_ids() );
		$this->assertSame( array( 'Original 1', 'Original 2', 'After downgrade 1', 'Restored 2, changed' ), array_column( self::rows( StoreSchema::EMAILS ), 'subject' ) );
	}

	/**
	 * Makes the first query that $matches fail, once.
	 *
	 * @param Closure $matches Which query.
	 * @phpstan-param Closure(string): bool $matches
	 */
	private function fail_once( Closure $matches ): void {
		$this->fail_times( $matches, 1 );
	}

	/**
	 * Makes the first $times queries that $matches fail.
	 *
	 * @param Closure $matches Which queries.
	 * @param int     $times   How many.
	 * @phpstan-param Closure(string): bool $matches
	 */
	private function fail_times( Closure $matches, int $times ): void {
		$count  = 0;
		$filter = static function ( string $query ) use ( &$filter, &$count, $matches, $times ): string {
			if ( $matches( $query ) ) {
				if ( ++$count >= $times ) {
					remove_filter( 'query', $filter );
				}

				return 'SELECT * FROM `wml_missing_table_for_test`';
			}

			return $query;
		};
		add_filter( 'query', $filter );
	}

	/**
	 * Runs the cron event as WP-Cron does: the event is removed, then its hook runs.
	 */
	private function cron(): void {
		wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
		$this->migration->register();
		do_action( MigrationService::CRON_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own hook (wml_legacy_migration).
		remove_action( MigrationService::CRON_HOOK, array( $this->migration, 'run_cron' ) );
	}

	/**
	 * Asserts that a retry is scheduled RETRY_DELAY from now.
	 *
	 * @param string $message Message.
	 */
	private function assert_retry_scheduled( string $message ): void {
		$this->assertGreaterThanOrEqual( time() + MigrationService::RETRY_DELAY - 5, (int) wp_next_scheduled( MigrationService::CRON_HOOK ), $message );
	}

	/**
	 * F2, round 1 (PR #27 review): a cron run whose lock query fails, with
	 * the screen closed, schedules a retry; that retry copies everything.
	 *
	 * @dataProvider lock_queries
	 *
	 * @param string $prefix Start of the lock query that fails.
	 */
	public function test_cron_run_after_a_lock_query_error_is_retried( string $prefix ): void {
		$ids = $this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->fail_once( static fn( string $query ): bool => str_starts_with( $query, $prefix ) );

		$this->cron();

		$this->assert_retry_scheduled( 'A lock query error does not end the chain.' );
		$this->assertSame( array(), self::copied_ids() );

		$this->cron(); // The retry.

		$this->assert_done( $this->migration->state() ?? $this->fail( 'No state.' ), 2 );
		$this->assertSame( $ids, self::copied_ids() );
		$this->assertFalse( wp_next_scheduled( MigrationService::CRON_HOOK ) );
	}

	/**
	 * The lock queries.
	 *
	 * @return array<string, array{string}>
	 */
	public static function lock_queries(): array {
		return array(
			'database name' => array( 'SELECT DATABASE()' ),
			'GET_LOCK'      => array( 'SELECT GET_LOCK(' ),
		);
	}

	/**
	 * F2, round 1: lock contention is not an error; the holder chains the
	 * next run, so the waiting runner schedules nothing.
	 */
	public function test_lock_contention_schedules_nothing(): void {
		global $wpdb;
		$this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
		$other = self::other_connection();
		$name  = 'wml_mig_' . md5( (string) $wpdb->get_var( 'SELECT DATABASE()' ) . '|' . $wpdb->prefix );
		$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );

		$this->migration->run( 60 );

		$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		$other->close();
		$this->assertFalse( wp_next_scheduled( MigrationService::CRON_HOOK ) );
	}

	/**
	 * F2, round 1: a paused migration with a pending resume whose request
	 * cannot be read, by the run or by the chaining after it, keeps a retry;
	 * with the screen closed, that retry applies the resume and finishes.
	 */
	public function test_unreadable_request_on_a_paused_migration_is_retried(): void {
		global $wpdb;
		$ids = $this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->migration->request( MigrationState::PAUSED );
		( new OptionRow( $wpdb, MigrationService::CONTROL_OPTION ) )->put(
			array(
				'id'     => 'resume-from-another-request',
				'status' => MigrationState::RUNNING,
			)
		);
		$this->fail_times( static fn( string $query ): bool => str_starts_with( $query, 'SELECT option_value' ) && str_contains( $query, "'" . MigrationService::CONTROL_OPTION . "'" ), 2 );

		$this->cron();

		$this->assertSame( MigrationState::PAUSED, $this->migration->state()?->status );
		$this->assert_retry_scheduled( 'An unreadable request is treated as pending.' );

		$this->cron(); // The retry.

		$this->assert_done( $this->migration->state() ?? $this->fail( 'No state.' ), 2 );
		$this->assertSame( $ids, self::copied_ids() );
		$this->assertNull( $this->migration->requested() );
	}

	/**
	 * F2, round 1: a paused migration with no request schedules nothing.
	 */
	public function test_paused_without_a_request_schedules_nothing(): void {
		$this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->migration->request( MigrationState::PAUSED );

		$this->cron();

		$this->assertSame( MigrationState::PAUSED, $this->migration->state()?->status );
		$this->assertFalse( wp_next_scheduled( MigrationService::CRON_HOOK ) );
	}

	/**
	 * Matches the save of the migration state with a status.
	 *
	 * @param string $status Status.
	 * @return Closure(string): bool
	 */
	private static function state_save( string $status ): Closure {
		return static fn( string $query ): bool => str_starts_with( $query, 'INSERT INTO' )
			&& str_contains( $query, "'" . MigrationService::STATE_OPTION . "'" )
			&& str_contains( $query, addslashes( serialize( 'status' ) . serialize( $status ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Matches the stored option text, as escaped in the query.
	}

	/**
	 * Stores another control request while the state is being saved with
	 * $status, as a request from another process would (its own lock attempt
	 * having failed).
	 *
	 * @param string $status    Status whose save is interrupted.
	 * @param string $requested The newer request.
	 * @param int    $times     How many saves get a newer request.
	 */
	private function newer_request_during_save( string $status, string $requested, int $times = 1 ): void {
		global $wpdb;
		$matches = self::state_save( $status );
		$count   = 0;
		$filter  = static function ( string $query ) use ( &$filter, &$count, $matches, $requested, $times, $wpdb ): string {
			if ( $matches( $query ) ) {
				++$count;
				if ( $count >= $times ) {
					remove_filter( 'query', $filter );
				}
				( new OptionRow( $wpdb, MigrationService::CONTROL_OPTION ) )->put(
					array(
						'id'     => 'newer-' . $count,
						'status' => $requested,
					)
				);
			}

			return $query;
		};
		add_filter( 'query', $filter );
	}

	/**
	 * F1 (PR #27 review): a cancel stored while a pause is being applied is
	 * not lost; the runner applies it next.
	 */
	public function test_newer_cancel_during_a_pause_is_applied(): void {
		$this->olds( 3 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		( new OptionRow( $GLOBALS['wpdb'], MigrationService::CONTROL_OPTION ) )->put(
			array(
				'id'     => 'first',
				'status' => MigrationState::PAUSED,
			)
		);
		$this->newer_request_during_save( MigrationState::PAUSED, MigrationState::CANCELLED );

		$state = $this->migration->run( 60 );

		$this->assertNotNull( $state );
		$this->assertSame( array( MigrationState::CANCELLED, 0 ), array( $state->status, $state->copied ) );
		$this->assertNull( $this->migration->requested() );
		$this->assertFalse( wp_next_scheduled( MigrationService::CRON_HOOK ) );
	}

	/**
	 * F1: a resume stored while a pause is being applied wins, and the copy
	 * carries on in the same run.
	 */
	public function test_newer_resume_during_a_pause_is_applied(): void {
		$ids = $this->olds( 3 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		( new OptionRow( $GLOBALS['wpdb'], MigrationService::CONTROL_OPTION ) )->put(
			array(
				'id'     => 'first',
				'status' => MigrationState::PAUSED,
			)
		);
		$this->newer_request_during_save( MigrationState::PAUSED, MigrationState::RUNNING );

		$this->assert_done( $this->run_to_end(), 3 );
		$this->assertSame( $ids, self::copied_ids() );
		$this->assertNull( $this->migration->requested() );
	}

	/**
	 * F1: a pause stored while request() applies a resume is kept, and the
	 * migration ends paused.
	 */
	public function test_newer_pause_during_a_resume_is_applied(): void {
		$this->olds( 3 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->migration->request( MigrationState::PAUSED );
		$this->newer_request_during_save( MigrationState::RUNNING, MigrationState::PAUSED );

		$state = $this->migration->request( MigrationState::RUNNING );

		$this->assertSame( MigrationState::PAUSED, $state->status );
		$this->assertNull( $this->migration->requested() );
	}

	/**
	 * F1: when newer requests keep arriving, the last one stays stored and a
	 * run is scheduled for it; that run applies it.
	 */
	public function test_request_left_pending_gets_a_run(): void {
		$this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->migration->request( MigrationState::PAUSED );
		wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
		// Every save of a running or paused state is followed by a newer request.
		$this->newer_request_during_save( MigrationState::RUNNING, MigrationState::PAUSED, 2 );
		$this->newer_request_during_save( MigrationState::PAUSED, MigrationState::RUNNING, 2 );

		$this->migration->request( MigrationState::RUNNING );

		$this->assertNotNull( $this->migration->requested(), 'The newest request is still stored.' );
		$this->assertNotFalse( wp_next_scheduled( MigrationService::CRON_HOOK ), 'A run is scheduled for it.' );
		$state = $this->migration->run( 60 );
		$this->assertNotNull( $state );
		$this->assertNull( $this->migration->requested() );
	}

	/**
	 * F2 (PR #27 review): when the done state cannot be saved, nothing
	 * changes and a retry is scheduled; the retry finishes.
	 */
	public function test_failed_done_save_is_retried(): void {
		$this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
		$this->fail_once( self::state_save( MigrationState::DONE ) );

		$state = $this->migration->run( 60 );

		$this->assertNotNull( $state );
		$this->assertSame( MigrationState::RUNNING, $state->status, 'The returned state is the saved one.' );
		$this->assertSame( MigrationState::RUNNING, $this->migration->state()?->status );
		$this->assertGreaterThanOrEqual( time() + MigrationService::RETRY_DELAY - 5, (int) wp_next_scheduled( MigrationService::CRON_HOOK ), 'The retry is kept.' );
		$this->assert_done( $this->run_to_end(), 2 );
	}

	/**
	 * F2: when a pause or resume cannot be saved, the request stays and a
	 * run is scheduled; that run applies it.
	 *
	 * @dataProvider pause_and_resume
	 *
	 * @param string $from Status before.
	 * @param string $to   Requested status.
	 */
	public function test_failed_control_save_keeps_the_request( string $from, string $to ): void {
		$this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		if ( MigrationState::PAUSED === $from ) {
			$this->migration->request( MigrationState::PAUSED );
		}
		wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
		$this->fail_once( self::state_save( $to ) );

		$state = $this->migration->request( $to );

		$this->assertSame( $from, $state->status );
		$this->assertSame( $to, $this->migration->requested() );
		$this->assertNotFalse( wp_next_scheduled( MigrationService::CRON_HOOK ) );

		$this->migration->run( 0 );
		$this->assertSame( $to, $this->migration->state()?->status );
		$this->assertNull( $this->migration->requested() );
	}

	/**
	 * Pause and resume.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function pause_and_resume(): array {
		return array(
			'pause'  => array( MigrationState::RUNNING, MigrationState::PAUSED ),
			'resume' => array( MigrationState::PAUSED, MigrationState::RUNNING ),
		);
	}

	/**
	 * F2: a cron event whose state read fails schedules a retry, and so does
	 * one whose run throws; the lock is released and the retry finishes.
	 */
	public function test_cron_run_after_a_read_failure_or_an_exception_is_retried(): void {
		$this->olds( 2 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->migration->register();

		wp_clear_scheduled_hook( MigrationService::CRON_HOOK ); // As WP-Cron does before running an event.
		$this->fail_once( static fn( string $query ): bool => str_starts_with( $query, 'SELECT option_value' ) && str_contains( $query, "'" . MigrationService::STATE_OPTION . "'" ) );
		do_action( MigrationService::CRON_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own hook (wml_legacy_migration).
		$this->assertGreaterThanOrEqual( time() + MigrationService::RETRY_DELAY - 5, (int) wp_next_scheduled( MigrationService::CRON_HOOK ), 'A failed state read is retried.' );
		$this->assertSame( array(), self::copied_ids() );

		wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
		$throw = static function ( string $query ) use ( &$throw ): string {
			if ( str_starts_with( $query, 'SELECT e.*, ' ) ) {
				remove_filter( 'query', $throw );
				throw new RuntimeException( 'Simulated failure.' );
			}

			return $query;
		};
		add_filter( 'query', $throw );
		do_action( MigrationService::CRON_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own hook (wml_legacy_migration).
		remove_action( MigrationService::CRON_HOOK, array( $this->migration, 'run_cron' ) );
		$this->assertGreaterThanOrEqual( time() + MigrationService::RETRY_DELAY - 5, (int) wp_next_scheduled( MigrationService::CRON_HOOK ), 'A run that throws is retried.' );

		$this->assert_done( $this->run_to_end(), 2 );
	}

	/**
	 * The chained cron event runs batches; reactivation reschedules a running migration.
	 */
	public function test_cron_chain(): void {
		$this->olds( 3 );
		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		$this->assertNotFalse( wp_next_scheduled( MigrationService::CRON_HOOK ), 'Start schedules the first run.' );

		$this->migration->register();
		wp_clear_scheduled_hook( MigrationService::CRON_HOOK ); // As WP-Cron does before running an event.
		do_action( MigrationService::CRON_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own hook (wml_legacy_migration).
		remove_action( MigrationService::CRON_HOOK, array( $this->migration, 'run_cron' ) );

		$this->assert_done( $this->migration->state() ?? $this->fail( 'No state.' ), 3 );

		$this->migration->start( MigrationState::SCOPE_ALL, self::NOW );
		wp_clear_scheduled_hook( MigrationService::CRON_HOOK );
		$this->migration->reschedule();
		$this->assertNotFalse( wp_next_scheduled( MigrationService::CRON_HOOK ) );
	}
}

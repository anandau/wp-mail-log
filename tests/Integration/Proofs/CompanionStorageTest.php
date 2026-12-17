<?php
/**
 * Proofs: companion details keyed by legacy ID plus identity.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Data-layer proof against custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Integration\Proofs;

use WP_REST_Request;
use WPVibes\WPMailLog\Tests\Proofs\Storage\AttemptWriter;
use WPVibes\WPMailLog\Tests\Proofs\Storage\DetailsReader;
use WPVibes\WPMailLog\Tests\Proofs\Storage\EntryIdentity;
use WPVibes\WPMailLog\Tests\Proofs\Storage\OrphanSweeper;
use WPVibes\WPMailLog\Tests\Proofs\Storage\Provisioner;

/**
 * Details attach only to the exact legacy row they describe, survive a
 * downgrade/re-upgrade, and never attach to a reused ID or a stale insert ID.
 *
 * @coversNothing
 * @group proofs
 */
final class CompanionStorageTest extends ProofTestCase {

	/**
	 * Provisioner under test.
	 *
	 * @var Provisioner
	 */
	private Provisioner $provisioner;

	/**
	 * Provisions companion storage.
	 */
	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$this->provisioner = new Provisioner( $wpdb );
		$this->assertTrue( $this->provisioner->provision( time() )->is_ready() );
	}

	/**
	 * The SQL identity expression and the PHP identity key agree on stored bytes,
	 * including multibyte text, quotes, tabs and the separator character.
	 */
	public function test_sql_and_php_identity_keys_agree(): void {
		global $wpdb;
		$this->seed_legacy();

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT e.*, ' . EntryIdentity::SQL_EXPRESSION . ' AS sql_key FROM %i e ORDER BY e.id', self::legacy_table() ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Constant SQL fragment.
			ARRAY_A
		);

		$this->assertCount( 3, $rows );
		foreach ( $rows as $row ) {
			$this->assertSame( $row['sql_key'], EntryIdentity::key( $row ), 'Row ' . $row['id'] );
		}
	}

	/**
	 * Writer + reader: outcomes are matched by attempt UUID and shown per row;
	 * historical rows are "not_tracked".
	 */
	public function test_details_are_attached_and_read_by_identity(): void {
		$this->seed_legacy();
		$writer = $this->writer();

		$sent   = $writer->record( self::row( 'Sent mail' ), 'aaaaaaaa-0000-4000-8000-000000000001', '2026-01-01 10:00:00' );
		$failed = $writer->record( self::row( 'Failed mail' ), 'aaaaaaaa-0000-4000-8000-000000000002', '2026-01-01 10:00:01' );
		$this->assertTrue( $sent['details'] );
		$this->assertTrue( $failed['details'] );
		$this->assertTrue( $writer->complete( 'aaaaaaaa-0000-4000-8000-000000000001', 'sent', 'transport_reported_success', null, null, '2026-01-01 10:00:02', 120 ) );
		$this->assertTrue( $writer->complete( 'aaaaaaaa-0000-4000-8000-000000000002', 'failed', 'transport_reported_failure', 'phpmailer_42', '[redacted]', '2026-01-01 10:00:02', 80 ) );
		$this->assertFalse( $writer->complete( 'aaaaaaaa-0000-4000-8000-000000000002', 'sent', 'late', null, null, '2026-01-01 10:00:03', 1 ), 'A resolved attempt is not overwritten.' );

		$page = $this->reader()->page( 10, 0 );
		$this->assertSame(
			array(
				$failed['legacy_id'] => 'failed',
				$sent['legacy_id']   => 'sent',
				10003                => 'not_tracked',
				10002                => 'not_tracked',
				10001                => 'not_tracked',
			),
			array_column( $page, 'status', 'id' )
		);

		$entry = $this->reader()->entry( $failed['legacy_id'] );
		$this->assertSame( 'verified', $entry['identity'] );
		$this->assertSame( 'phpmailer_42', $entry['error_code'] );
	}

	/**
	 * An ID reused after deletion (restore, truncate or AUTO_INCREMENT reset)
	 * never inherits the deleted email's details; the sweeper removes the orphan.
	 */
	public function test_reused_id_never_inherits_details(): void {
		global $wpdb;
		$writer  = $this->writer();
		$written = $writer->record( self::row( 'Original email' ), 'bbbbbbbb-0000-4000-8000-000000000001', '2026-01-01 10:00:00' );
		$writer->complete( 'bbbbbbbb-0000-4000-8000-000000000001', 'failed', 'transport_reported_failure', 'phpmailer_42', null, '2026-01-01 10:00:01', 5 );
		$id = $written['legacy_id'];

		// Delete through the unmodified v1.1.6 REST handler, as a downgraded site would.
		$this->legacy_delete( array( $id ) );

		// A different email later receives the same ID.
		$reused       = self::row( 'Different email' );
		$reused['id'] = (string) $id;
		$this->assertSame( 1, $wpdb->insert( self::legacy_table(), $reused ) );

		$this->assertSame( 'not_tracked', array_column( $this->reader()->page( 10, 0 ), 'status', 'id' )[ $id ] );
		$entry = $this->reader()->entry( $id );
		$this->assertSame( 'mismatch', $entry['identity'] );
		$this->assertSame( 'not_tracked', $entry['status'] );

		$sweeper = new OrphanSweeper( $wpdb, $this->provisioner );
		$this->assertSame( 1, $sweeper->sweep( 100 )['deleted'] );
		$this->assertSame( 0, $sweeper->sweep( 100 )['deleted'] );
		$this->assertSame( 'Different email', $wpdb->get_var( $wpdb->prepare( 'SELECT subject FROM %i WHERE id = %d', self::legacy_table(), $id ) ) );
	}

	/**
	 * A reused ID whose row differs from the original in exactly one stored
	 * column never shows the original's (sent) status, in the list or the
	 * detail view (review F2 and D15 B: full identity on list rows).
	 *
	 * @dataProvider single_column_changes
	 *
	 * @param array<string, string> $change Columns that differ in the reusing row.
	 */
	public function test_reuse_differing_in_one_column_is_never_verified( array $change ): void {
		global $wpdb;
		$writer   = $this->writer();
		$original = self::row( 'Same everywhere' );
		$written  = $writer->record( $original, 'cccccccc-0000-4000-8000-000000000001', '2026-01-01 10:00:00' );
		$writer->complete( 'cccccccc-0000-4000-8000-000000000001', 'sent', 'transport_reported_success', null, null, '2026-01-01 10:00:01', 1 );
		$id = $written['legacy_id'];
		$this->legacy_delete( array( $id ) );

		$reused       = array_merge( $original, $change );
		$reused['id'] = (string) $id;
		$this->assertSame( 1, $wpdb->insert( self::legacy_table(), $reused ) );

		$this->assertSame( 'not_tracked', array_column( $this->reader()->page( 10, 0 ), 'status', 'id' )[ $id ] );
		$entry = $this->reader()->entry( $id );
		$this->assertSame( 'mismatch', $entry['identity'] );
		$this->assertSame( 'not_tracked', $entry['status'] );
	}

	/**
	 * One-column differences, including attachment-only and separator shifts.
	 *
	 * @return array<string, array{array<string, string>}>
	 */
	public static function single_column_changes(): array {
		return array(
			'attachment reference only' => array( array( 'attachments_file' => '/uploads/2026/01/other.pdf' ) ),
			'attachment flag only'      => array( array( 'attachments' => 'true' ) ),
			'body only'                 => array( array( 'message' => 'A different body' ) ),
			'headers only'              => array( array( 'headers' => 'X-Other: 1' ) ),
			'recipients only'           => array( array( 'to_email' => 'someone-else@example.test' ) ),
		);
	}

	/**
	 * Moving bytes between adjacent columns changes the identity: length framing
	 * makes "A" + "\x1fB" and "A\x1f" + "B" distinct (review F2).
	 */
	public function test_separator_shift_between_columns_is_not_verified(): void {
		global $wpdb;
		$writer              = $this->writer();
		$original            = self::row( 'Shift' );
		$original['message'] = 'A';
		$original['headers'] = "\x1fB";
		$written             = $writer->record( $original, 'cccccccc-0000-4000-8000-000000000002', '2026-01-01 10:00:00' );
		$writer->complete( 'cccccccc-0000-4000-8000-000000000002', 'sent', 'transport_reported_success', null, null, '2026-01-01 10:00:01', 1 );
		$id = $written['legacy_id'];
		$this->legacy_delete( array( $id ) );

		$shifted            = $original;
		$shifted['id']      = (string) $id;
		$shifted['message'] = "A\x1f";
		$shifted['headers'] = 'B';
		$this->assertSame( 1, $wpdb->insert( self::legacy_table(), $shifted ) );

		$this->assertSame( 'not_tracked', array_column( $this->reader()->page( 10, 0 ), 'status', 'id' )[ $id ] );
		$this->assertSame( 'mismatch', $this->reader()->entry( $id )['identity'] );
	}

	/**
	 * A reader whose readiness was cached falls back to legacy-only rows when the
	 * companion table disappears, instead of returning an empty page (review F6).
	 */
	public function test_same_reader_falls_back_when_companion_table_is_lost(): void {
		global $wpdb;
		$this->seed_legacy();
		$reader = $this->reader();
		$this->assertCount( 3, $reader->page( 10, 0 ) );

		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::details_table() ) );

		$page = $reader->page( 10, 0 );
		$this->assertSame( array( 10003, 10002, 10001 ), array_column( $page, 'id' ) );
		$this->assertSame( array( 'not_tracked' ), array_values( array_unique( array_column( $page, 'status' ) ) ) );
		$entry = $reader->entry( 10001 );
		$this->assertTrue( $entry['found'] );
		$this->assertSame( 'not_tracked', $entry['status'] );
		$this->assertFalse( $this->provisioner->is_ready(), 'Readiness is invalidated after the failure.' );
	}

	/**
	 * The sweeper's work per call is bounded by a resumable cursor, even with no
	 * orphans at all (review F9).
	 */
	public function test_sweeper_progresses_in_bounded_batches(): void {
		global $wpdb;
		$writer = $this->writer();
		for ( $i = 1; $i <= 25; $i++ ) {
			$writer->record( self::row( "Batch {$i}" ), sprintf( 'dddddddd-0000-4000-8000-%012d', $i ), '2026-01-01 10:00:00' );
		}
		$sweeper = new OrphanSweeper( $wpdb, $this->provisioner );

		$batches = array();
		$cursor  = 0;
		do {
			$result    = $sweeper->sweep( 10, $cursor );
			$batches[] = array( $result['examined'], $result['deleted'] );
			$cursor    = $result['next'];
		} while ( 0 !== $cursor );

		$this->assertSame( array( array( 10, 0 ), array( 10, 0 ), array( 5, 0 ) ), $batches );
	}

	/**
	 * A details row whose legacy row is restored between selection and deletion
	 * is kept: deletion re-checks orphan status (review F9).
	 */
	public function test_sweeper_rechecks_before_deleting(): void {
		global $wpdb;
		$written = $this->writer()->record( self::row( 'Restored mid-sweep' ), 'eeeeeeee-1111-4000-8000-000000000001', '2026-01-01 10:00:00' );
		$id      = $written['legacy_id'];
		$backup  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::legacy_table(), $id ), ARRAY_A );
		$this->assertIsArray( $backup );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', self::legacy_table(), $id ) );

		$sweeper = new OrphanSweeper(
			$wpdb,
			$this->provisioner,
			static function () use ( $wpdb, $backup ): void {
				$wpdb->insert( self::legacy_table(), $backup );
			}
		);
		$result  = $sweeper->sweep( 100 );

		$this->assertSame( 1, $result['examined'] );
		$this->assertSame( 0, $result['deleted'] );
		$this->assertSame( 'verified', $this->reader()->entry( $id )['identity'] );
	}

	/**
	 * Restoring exactly the same row (same bytes) keeps its details verified.
	 * A byte-identical row is indistinguishable by design: it is the same record.
	 */
	public function test_restored_identical_row_keeps_details(): void {
		global $wpdb;
		$written = $this->writer()->record( self::row( 'Restored email' ), 'dddddddd-0000-4000-8000-000000000001', '2026-01-01 10:00:00' );
		$id      = $written['legacy_id'];
		$backup  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::legacy_table(), $id ), ARRAY_A );
		$this->assertIsArray( $backup );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', self::legacy_table(), $id ) );
		$this->assertSame( 1, $wpdb->insert( self::legacy_table(), $backup ) );

		$this->assertSame( 'verified', $this->reader()->entry( $id )['identity'] );
	}

	/**
	 * A failed legacy insert (value too long for v1.1.6 columns) attaches no
	 * details, and never reuses the previous insert ID.
	 */
	public function test_failed_legacy_insert_never_uses_a_stale_insert_id(): void {
		global $wpdb;
		$writer = $this->writer();
		$first  = $writer->record( self::row( 'First' ), 'eeeeeeee-0000-4000-8000-000000000001', '2026-01-01 10:00:00' );
		$this->assertGreaterThan( 0, $first['legacy_id'] );

		$second = $writer->record( self::row( str_repeat( 'S', 251 ) ), 'eeeeeeee-0000-4000-8000-000000000002', '2026-01-01 10:00:01' );

		$this->assertSame( 0, $second['legacy_id'] );
		$this->assertSame( 'legacy_insert_failed', $second['reason'] );
		$this->assertSame( 0, $wpdb->insert_id, 'wpdb clears insert_id on a failed insert.' );
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::details_table() ) ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE attempt_uuid = %s', self::details_table(), 'eeeeeeee-0000-4000-8000-000000000002' ) ) );
		Evidence::record( 'storage.legacy_length_limit', 'A 251-character subject is rejected by wpdb before the query (v1.1.6 VARCHAR(250)); the attempt is not logged at all. Phase 1 must report this instead of dropping it silently.' );
	}

	/**
	 * If the companion table disappears after readiness was cached, the legacy
	 * row is still written and nothing throws.
	 */
	public function test_details_failure_keeps_the_legacy_row(): void {
		global $wpdb;
		$writer = $this->writer();
		$this->assertTrue( $this->provisioner->is_ready() );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::details_table() ) );

		$result = $writer->record( self::row( 'Details table vanished' ), 'ffffffff-0000-4000-8000-000000000001', '2026-01-01 10:00:00' );

		$this->assertGreaterThan( 0, $result['legacy_id'] );
		$this->assertFalse( $result['details'] );
		$this->assertSame( 'details_insert_failed', $result['reason'] );
	}

	/**
	 * Upgrade → downgrade → re-upgrade with the real v1.1.6 classes.
	 *
	 * Historical rows stay byte-identical throughout; rows the old version
	 * writes are "not_tracked"; rows it deletes leave orphans that the sweeper
	 * removes without touching anything else.
	 */
	public function test_downgrade_and_reupgrade_round_trip(): void {
		global $wpdb;
		$this->seed_legacy();
		$historical = $this->legacy_snapshot();

		// Candidate: writes two attempts with details.
		$writer = $this->writer();
		$kept   = $writer->record( self::row( 'Candidate kept' ), '11111111-0000-4000-8000-000000000001', '2026-01-01 10:00:00' );
		$gone   = $writer->record( self::row( 'Candidate deleted later' ), '11111111-0000-4000-8000-000000000002', '2026-01-01 10:00:01' );
		$writer->complete( '11111111-0000-4000-8000-000000000001', 'sent', 'transport_reported_success', null, null, '2026-01-01 10:00:02', 3 );

		// Downgrade: v1.1.6 boots (version is 1.1, so no dbDelta), captures and deletes.
		\WML\Classes\DbTable::wml_plugin_activated();
		add_filter( 'wp_mail', array( \WML\Classes\Capture_Mail::class, 'log_email' ) );
		$this->assertTrue( wp_mail( 'downgraded@example.test', 'Written by v1.1.6', 'Body' ) );
		remove_filter( 'wp_mail', array( \WML\Classes\Capture_Mail::class, 'log_email' ) );
		$this->legacy_delete( array( $gone['legacy_id'] ) );
		$legacy_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE subject = %s', self::legacy_table(), 'Written by v1.1.6' ) );

		// Re-upgrade: storage is verified again, not recreated.
		$again = new Provisioner( $wpdb );
		$this->assertTrue( $again->provision( time() )->is_ready() );
		$reader = new DetailsReader( $wpdb, $again );

		$statuses = array_column( $reader->page( 20, 0 ), 'status', 'id' );
		$this->assertSame( 'sent', $statuses[ $kept['legacy_id'] ] );
		$this->assertSame( 'not_tracked', $statuses[ $legacy_id ] );
		$this->assertArrayNotHasKey( $gone['legacy_id'], $statuses );
		$this->assertSame( 1, ( new OrphanSweeper( $wpdb, $again ) )->sweep( 100 )['deleted'] );

		// Historical rows, schema and options are unchanged.
		$after         = $this->legacy_snapshot();
		$after['rows'] = array_values( array_filter( $after['rows'], static fn ( array $row ): bool => (int) $row['id'] >= 10001 && (int) $row['id'] <= 10003 ) );
		$this->assertSame( $historical, $after );
	}

	/**
	 * The v1.1.6 dbDelta that runs on a version mismatch leaves both the
	 * legacy schema and the companion table unchanged.
	 */
	public function test_legacy_dbdelta_on_version_mismatch_is_harmless(): void {
		global $wpdb;
		$this->seed_legacy();
		$before_legacy  = $this->legacy_snapshot();
		$before_details = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', self::details_table() ), ARRAY_N );

		update_option( 'wml_db_version', '1.0' );
		\WML\Classes\DbTable::wml_plugin_activated();

		$this->assertSame( '1.1', get_option( 'wml_db_version' ) );
		$this->assertSame( $before_legacy, $this->legacy_snapshot() );
		$this->assertSame( $before_details, $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', self::details_table() ), ARRAY_N ) );
		$this->assertTrue( ( new Provisioner( $wpdb ) )->is_ready() );
	}

	/**
	 * Without companion storage the reader is legacy-only.
	 */
	public function test_reader_without_companion_storage_is_legacy_only(): void {
		global $wpdb;
		$this->seed_legacy();
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::details_table() ) );
		$reader = new DetailsReader( $wpdb, new Provisioner( $wpdb ) );

		$this->assertSame( array( 'not_tracked' ), array_values( array_unique( array_column( $reader->page( 10, 0 ), 'status' ) ) ) );
		$this->assertSame( 'none', $reader->entry( 10001 )['identity'] );
	}

	/**
	 * Writer for the provisioned storage.
	 */
	private function writer(): AttemptWriter {
		global $wpdb;

		return new AttemptWriter( $wpdb, $this->provisioner );
	}

	/**
	 * Reader for the provisioned storage.
	 */
	private function reader(): DetailsReader {
		global $wpdb;

		return new DetailsReader( $wpdb, $this->provisioner );
	}

	/**
	 * Deletes legacy rows through the unmodified v1.1.6 REST handler.
	 *
	 * @param int[] $ids Legacy IDs.
	 */
	private function legacy_delete( array $ids ): void {
		$request = new WP_REST_Request( 'POST', '/wml/v1/wml_logs/delete' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $ids ) );
		$response = ( new \WML\Classes\API() )->delete_log( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 'passed', $response->get_data()['status'] );
	}

	/**
	 * Legacy-format row for a synthetic attempt.
	 *
	 * @param string $subject Subject.
	 * @return array<string, string>
	 */
	private static function row( string $subject ): array {
		return array(
			'to_email'         => 'recipient@example.test',
			'subject'          => $subject,
			'message'          => 'Synthetic body for ' . $subject,
			'headers'          => '',
			'attachments'      => 'false',
			'sent_date'        => '2026-01-01 15:30:00',
			'captured_gmt'     => '2026-01-01 10:00:00',
			'attachments_file' => '',
		);
	}
}

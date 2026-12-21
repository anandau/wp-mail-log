<?php
/**
 * CSV export of the email log (Phase 2, 2C, D54).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPDieException;
use WPVibes\WPMailLog\Application\Logs\LogList;
use WPVibes\WPMailLog\Application\Logs\LogQuery;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\FailureStore;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\LogCsv;

/**
 * The export writes exactly what the list shows for the same query, details
 * only unless content is asked for, safe for spreadsheets, and capped.
 */
final class Phase2LogCsvTest extends V2TestCase {

	private const R1 = 'c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1';

	/**
	 * Starts every test with an empty old table.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->empty_legacy();
	}

	/**
	 * The list for the export.
	 */
	private function logs(): LogList {
		global $wpdb;

		return new LogList( new EmailRepository( $wpdb ), new LegacyEntryRepository( $wpdb ), new FailureStore( $wpdb ) );
	}

	/**
	 * Writes the CSV and returns its lines, parsed, without the byte order mark.
	 *
	 * @param array<string, mixed> $params  v2 list parameters.
	 * @param bool                 $content Whether to add the message and headers.
	 * @param int                  $limit   Most rows.
	 * @return list<list<string>>
	 */
	private function csv( array $params = array(), bool $content = false, int $limit = LogCsv::LIMIT ): array {
		$out = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream.
		$this->assertIsResource( $out );
		( new LogCsv( $this->logs() ) )->write( $out, LogQuery::from_v2( $params ), $content, $limit );
		rewind( $out );
		$raw = (string) stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.

		$this->assertStringStartsWith( "\xEF\xBB\xBF", $raw );
		$lines = array();
		$fp    = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream.
		$this->assertIsResource( $fp );
		fwrite( $fp, substr( $raw, 3 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In-memory stream.
		rewind( $fp );
		while ( false !== ( $line = fgetcsv( $fp, null, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- Reading every line.
			$lines[] = array_map( static fn( mixed $cell ): string => (string) $cell, $line );
		}
		fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.

		return $lines;
	}

	/**
	 * Subjects the list shows for the same parameters.
	 *
	 * @param array<string, mixed> $params v2 list parameters.
	 * @return list<string>
	 */
	private function listed_subjects( array $params = array() ): array {
		$items = $this->data( '/wml/v2/logs', $params + array( 'per_page' => 100 ) )['items'];
		$this->assertIsArray( $items );

		return array_values( array_map( static fn( array $item ): string => (string) $item['subject'], $items ) );
	}

	/**
	 * Details only by default: new emails newest first, then old rows not copied.
	 */
	public function test_details_of_new_emails_then_old_rows(): void {
		$this->insert_email(
			array(
				'created_gmt' => '2026-12-19 11:00:00',
				'subject'     => 'Older new',
				'recipients'  => array( 'a@example.test', 'b@example.test' ),
			)
		);
		$this->insert_email(
			array(
				'created_gmt' => '2026-12-19 12:00:00',
				'subject'     => 'Newest',
				'origin'      => 'test',
			)
		);
		$this->insert_legacy( array( 'subject' => 'Not copied' ) );
		$copied = $this->insert_legacy( array( 'subject' => 'Copied old' ) );
		$this->copy_legacy( $copied );

		$lines = $this->csv();

		$this->assertSame( array( 'Date', 'Recipients', 'Subject', 'Status', 'Source', 'Context', 'Failure' ), $lines[0] );
		$this->assertSame(
			array(
				array( '2026-12-19 12:00:00', 'to@example.test', 'Newest', 'Logged (test email)', 'Plugin: synthetic-plugin', 'Site front end', '' ),
				array( '2026-12-19 11:00:00', 'a@example.test, b@example.test', 'Older new', 'Logged', 'Plugin: synthetic-plugin', 'Site front end', '' ),
				array( '2026-12-19 09:00:00', 'old@example.test', 'Copied old', 'Logged', 'Unknown', 'unknown', '' ),
				array( '2026-12-19 09:00:00', 'old@example.test', 'Not copied', 'Not tracked (old table)', 'Not tracked', 'Not tracked', '' ),
			),
			array_map(
				static fn( array $line ): array => array_slice( $line, 0, 7 ),
				array_slice( $lines, 1 )
			),
			'Same rows and order as the list; a copied old row appears once, as its copy.'
		);
		$this->assertCount( 5, $lines );
		$this->assertSame( array( 'Newest', 'Older new', 'Copied old', 'Not copied' ), $this->listed_subjects() );
	}

	/**
	 * Message and headers only when asked for.
	 */
	public function test_content_only_when_asked(): void {
		$this->insert_email(
			array(
				'message' => '<p>New body</p>',
				'headers' => array( 'From: Shop <shop@example.test>', 'Reply-To: help@example.test' ),
			)
		);
		$this->insert_legacy( array( 'headers' => 'From: old@example.test' ) );

		$details = $this->csv();
		$this->assertCount( 7, $details[1] );
		$this->assertStringNotContainsString( 'New body', implode( '|', array_merge( ...$details ) ) );

		$full = $this->csv( array(), true );
		$this->assertSame( array( 'Message', 'Headers' ), array_slice( $full[0], 7 ) );
		$this->assertSame( array( '<p>New body</p>', "From: Shop <shop@example.test>\nReply-To: help@example.test" ), array_slice( $full[1], 7 ) );
		$this->assertSame( array( '<p>Old body</p>', 'From: old@example.test' ), array_slice( $full[2], 7 ) );
	}

	/**
	 * The search, status tab and filters apply as in the list.
	 */
	public function test_follows_the_list_filters(): void {
		$this->insert_email( array( 'subject' => 'Order 1001' ) );
		$this->insert_email( array( 'subject' => 'Welcome' ) );
		$this->insert_legacy( array( 'subject' => 'Old order' ) );

		$subjects = static fn( array $lines ): array => array_column( array_slice( $lines, 1 ), 2 );

		$this->assertSame( array( 'Order 1001', 'Old order' ), $subjects( $this->csv( array( 'search' => 'order' ) ) ) );
		$this->assertSame( array( 'Old order' ), $subjects( $this->csv( array( 'status' => 'old' ) ) ) );
		$this->assertSame(
			array( 'Welcome' ),
			$subjects(
				$this->csv(
					array(
						'filter' => array(
							array(
								'key'      => 'subject',
								'operator' => 'NOT LIKE',
								'value'    => 'order',
							),
						),
					)
				)
			)
		);
		foreach ( array( array( 'search' => 'order' ), array( 'status' => 'old' ) ) as $params ) {
			$this->assertSame( $subjects( $this->csv( $params ) ), $this->listed_subjects( $params ) );
		}
	}

	/**
	 * Failed emails carry the list's Failed label and failure; the failed
	 * tab exports only them.
	 */
	public function test_failures_as_the_list_marks_them(): void {
		$this->insert_email(
			array(
				'subject'    => 'Sent',
				'request_id' => self::R1,
				'call_no'    => 1,
			)
		);
		$this->insert_email(
			array(
				'subject'     => 'Not sent',
				'request_id'  => self::R1,
				'call_no'     => 2,
				'created_gmt' => '2026-12-19 12:00:01',
			)
		);
		$this->insert_failure( self::R1, 2, 'phpmailer_2', '2026-12-19 12:00:02' );

		$lines = $this->csv();
		$this->assertSame( array( 'Not sent', 'Failed', 'Critical mail library error (phpmailer_2) at 2026-12-19 12:00:02' ), array( $lines[1][2], $lines[1][3], $lines[1][6] ) );
		$this->assertSame( array( 'Sent', 'Logged', '' ), array( $lines[2][2], $lines[2][3], $lines[2][6] ) );

		$failed = $this->csv( array( 'status' => 'failed' ) );
		$this->assertSame( array( 'Not sent' ), array_column( array_slice( $failed, 1 ), 2 ) );
	}

	/**
	 * A failure the request recorded but could not tie to one email is
	 * reported as the list reports it.
	 */
	public function test_failure_in_the_request(): void {
		$this->insert_email(
			array(
				'subject'     => 'Same request',
				'request_id'  => self::R1,
				'call_no'     => 1,
				'source_type' => 'core',
				'context'     => 'cron',
			)
		);
		$this->insert_failure( self::R1, 0 );

		$line = $this->csv()[1];
		$this->assertSame(
			array( 'Failure in request', 'WordPress core', 'Scheduled task (cron)', '1 mail failure in the same request; it cannot be tied to this email.' ),
			array_slice( $line, 3, 4 )
		);
	}

	/**
	 * Cells a spreadsheet could run as formulas are made text.
	 */
	public function test_cells_are_safe_for_spreadsheets(): void {
		$this->insert_email( array( 'subject' => '=HYPERLINK("https://example.test","x")' ) );
		$this->insert_legacy( array( 'subject' => '@SUM(1+1)' ) );

		$lines = $this->csv();
		$this->assertSame( '\'=HYPERLINK("https://example.test","x")', $lines[1][2] );
		$this->assertSame( "'@SUM(1+1)", $lines[2][2] );
	}

	/**
	 * One file holds at most the limit, and says when it was cut short.
	 */
	public function test_cut_short_at_the_limit(): void {
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->insert_email( array( 'subject' => 'Email ' . $i ) );
		}
		$this->insert_legacy();

		$lines = $this->csv( array(), false, 3 );
		$this->assertCount( 5, $lines );
		$this->assertStringStartsWith( 'Cut short: one file holds at most 3 emails.', $lines[4][0] );

		$exact = $this->csv( array(), false, 4 );
		$this->assertCount( 5, $exact, 'No note when everything fits.' );
		$this->assertSame( 'Not tracked (old table)', $exact[4][3] );
	}

	/**
	 * Batches continue after the last row read: emails with the same time,
	 * across batch edges, each come out exactly once, in list order.
	 */
	public function test_batches_neither_repeat_nor_skip(): void {
		$ids = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$ids[] = $this->insert_email( array( 'created_gmt' => $i < 4 ? '2026-12-19 12:00:00' : '2026-12-19 11:00:00' ) );
		}
		$old = array( $this->insert_legacy(), $this->insert_legacy(), $this->insert_legacy() );

		$seen   = array();
		$result = $this->logs()->export(
			LogQuery::from_v2( array() ),
			static function ( array $row, string $type ) use ( &$seen ): void {
				$seen[] = $type . ':' . (string) ( 'old' === $type ? $row['id'] : $row['email_id'] );
			},
			100,
			false,
			2
		);

		$expected = array_merge(
			array_map( static fn( int $id ): string => 'email:' . $id, array( $ids[3], $ids[2], $ids[1], $ids[0], $ids[6], $ids[5], $ids[4] ) ),
			array_map( static fn( int $id ): string => 'old:' . $id, array_reverse( $old ) )
		);
		$this->assertSame( $expected, $seen );
		$this->assertSame(
			array(
				'written'  => 10,
				'complete' => true,
				'more'     => false,
			),
			$result
		);
	}

	/**
	 * Emails logged while the export runs are left out.
	 */
	public function test_emails_logged_during_the_export_are_left_out(): void {
		$this->insert_email( array( 'subject' => 'Before' ) );
		$this->insert_email( array( 'subject' => 'Also before' ) );
		$seen  = array();
		$added = false;
		$this->logs()->export(
			LogQuery::from_v2( array() ),
			function ( array $row ) use ( &$seen, &$added ): void {
				$seen[] = $row['subject'];
				if ( ! $added ) {
					$added = true;
					$this->insert_email(
						array(
							'subject'     => 'During',
							'created_gmt' => '2026-12-18 00:00:00',
						)
					);
				}
			},
			100,
			false,
			1
		);

		$this->assertSame( array( 'Also before', 'Before' ), $seen );
	}

	/**
	 * Runs the export with queries matching $break made to fail.
	 *
	 * @param callable $fails Whether a query must fail.
	 * @param int      $batch Rows per batch.
	 * @return array{0: list<string>, 1: array{written: int, complete: bool, more: bool}} Rows seen and the result.
	 *
	 * @phpstan-param callable(string): bool $fails
	 */
	private function export_breaking( callable $fails, int $batch = 500 ): array {
		$filter = static fn( string $query ): string => $fails( $query ) ? 'SELECT broken FROM' : $query;
		$seen   = array();
		add_filter( 'query', $filter );
		try {
			$result = $this->logs()->export(
				LogQuery::from_v2( array() ),
				static function ( array $row, string $type ) use ( &$seen ): void {
					$seen[] = $type . ':' . (string) ( 'old' === $type ? $row['id'] : $row['email_id'] );
				},
				100,
				false,
				$batch
			);
		} finally {
			remove_filter( 'query', $filter );
		}

		return array( $seen, $result );
	}

	/**
	 * Review F1: a check that decides what belongs in the file and cannot be
	 * read makes the export incomplete, with nothing written, instead of a
	 * file that looks complete.
	 *
	 * @dataProvider failing_probes
	 *
	 * @param string $needle  Text of the query that fails.
	 * @param string $needle2 More text it must contain.
	 */
	public function test_an_unreadable_check_makes_the_export_incomplete( string $needle, string $needle2 ): void {
		$this->insert_email();
		$copied = $this->insert_legacy();
		$this->copy_legacy( $copied );
		$this->insert_legacy();

		list( $seen, $result ) = $this->export_breaking( static fn( string $query ): bool => str_contains( $query, $needle ) && str_contains( $query, $needle2 ) );

		$this->assertSame( array(), $seen );
		$this->assertSame(
			array(
				'written'  => 0,
				'complete' => false,
				'more'     => false,
			),
			$result
		);
	}

	/**
	 * The checks the export depends on.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function failing_probes(): array {
		return array(
			'email table presence' => array( 'SHOW TABLES', 'emails' ),
			'highest email ID'     => array( 'MAX(email_id)', 'emails' ),
			'old table presence'   => array( 'SHOW TABLES', 'entries' ),
			'copied row count'     => array( 'COUNT(email_id)', 'legacy_id IS NOT NULL' ),
		);
	}

	/**
	 * Review F1: a batch that fails part way ends the file with the
	 * incomplete note, after the rows already written.
	 */
	public function test_a_failed_later_batch_is_reported(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->insert_email();
		}
		$batches               = 0;
		list( $seen, $result ) = $this->export_breaking(
			static function ( string $query ) use ( &$batches ): bool {
				if ( ! str_contains( $query, 'ORDER BY created_gmt DESC, email_id DESC LIMIT' ) ) {
					return false;
				}
				++$batches;

				return 2 === $batches;
			},
			2
		);

		$this->assertCount( 2, $seen );
		$this->assertFalse( $result['complete'] );
		$this->assertSame( 2, $result['written'] );

		$out = fopen( 'php://memory', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In-memory stream.
		$this->assertIsResource( $out );
		$filter = static fn( string $query ): string => str_contains( $query, 'ORDER BY created_gmt DESC, email_id DESC LIMIT' ) ? 'SELECT broken FROM' : $query;
		add_filter( 'query', $filter );
		try {
			( new LogCsv( $this->logs() ) )->write( $out, LogQuery::from_v2( array() ), false );
		} finally {
			remove_filter( 'query', $filter );
		}
		rewind( $out );
		$this->assertStringContainsString( 'Incomplete: the email log could not be read completely.', (string) stream_get_contents( $out ) );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In-memory stream.
	}

	/**
	 * Review F2: an old row migrated while the export runs is still
	 * exported, exactly once: its copy is beyond the export's boundary.
	 */
	public function test_an_old_row_migrated_during_the_export_appears_once(): void {
		$email       = $this->insert_email();
		$first       = $this->insert_legacy( array( 'subject' => 'Old one' ) );
		$last        = $this->insert_legacy( array( 'subject' => 'Old two' ) );
		$already     = $this->insert_legacy( array( 'subject' => 'Copied before' ) );
		$before_copy = $this->copy_legacy( $already ); // Its copy is listed; the old row is not.

		$seen   = array();
		$copied = false;
		$this->logs()->export(
			LogQuery::from_v2( array() ),
			function ( array $row, string $type ) use ( &$seen, &$copied, $first ): void {
				$seen[] = $type . ':' . (string) ( 'old' === $type ? $row['id'] : $row['email_id'] );
				if ( ! $copied ) {
					$copied = true;
					$this->copy_legacy( $first ); // Migrated mid-export.
				}
			},
			100,
			false,
			1
		);

		$this->assertSame( array( 'email:' . $email, 'email:' . $before_copy, 'old:' . $last, 'old:' . $first ), $seen );
	}

	/**
	 * Review F3: with content, each message is read on its own, so memory
	 * holds about one message at a time, not a batch of them.
	 */
	public function test_content_is_read_one_email_at_a_time(): void {
		$size = 2 * 1024 * 1024;
		for ( $i = 0; $i < 12; $i++ ) {
			$this->insert_email( array( 'message' => str_repeat( chr( 97 + $i ), $size ) ) );
		}
		$this->insert_legacy( array( 'message' => str_repeat( 'z', 60000 ) ) );

		$base    = memory_get_usage();
		$peak    = 0;
		$lengths = array();
		$result  = $this->logs()->export(
			LogQuery::from_v2( array() ),
			static function ( array $row ) use ( &$peak, &$lengths, $base ): void {
				$lengths[] = strlen( (string) $row['message'] );
				$peak      = max( $peak, memory_get_usage() - $base );
			},
			100,
			true
		);

		$this->assertTrue( $result['complete'] );
		$this->assertSame( array_merge( array_fill( 0, 12, $size ), array( 60000 ) ), $lengths );
		$this->assertLessThan( 4 * $size, $peak, 'A batch of 12 messages (24 MiB) is never held at once.' );
	}

	/**
	 * Review F3: a message over the per-cell limit is not read; a note with
	 * its size takes its place, and the headers are still exported.
	 */
	public function test_an_oversized_message_is_replaced_by_a_note(): void {
		$this->insert_email(
			array(
				'message' => str_repeat( 'x', 5000 ),
				'headers' => array( 'X-Test: yes' ),
			)
		);
		$rows = array();
		$this->logs()->export(
			LogQuery::from_v2( array() ),
			static function ( array $row ) use ( &$rows ): void {
				$rows[] = $row;
			},
			100,
			true,
			500,
			4000
		);

		$this->assertSame( '', $rows[0]['message'] );
		$this->assertSame( '[Not exported: 5,000 bytes, over the 4,000-byte limit for one cell.]', $rows[0]['message_note'] );
		$this->assertSame( '["X-Test: yes"]', $rows[0]['headers'] );
		$this->assertArrayNotHasKey( 'headers_note', $rows[0] );
	}

	/**
	 * Only administrators with a valid nonce get the file.
	 */
	public function test_download_needs_the_capability_and_nonce(): void {
		$csv = new LogCsv( $this->logs() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_GET['_wpnonce'] = wp_create_nonce( LogCsv::ACTION );
		try {
			$csv->download();
			$this->fail( 'An editor must be refused.' );
		} catch ( WPDieException $refused ) {
			$this->assertStringContainsString( 'not allowed', $refused->getMessage() );
		}

		wp_set_current_user( self::$admin_id );
		$_GET['_wpnonce'] = 'wrong';
		$_REQUEST         = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce check is what this test exercises.
		try {
			$csv->download();
			$this->fail( 'A wrong nonce must be refused.' );
		} catch ( WPDieException $refused ) {
			$this->assertNotSame( '', $refused->getMessage() );
		} finally {
			unset( $_GET['_wpnonce'], $_REQUEST['_wpnonce'] );
		}
	}

	/**
	 * The export address carries its own nonce.
	 */
	public function test_url_has_the_action_and_nonce(): void {
		$url = LogCsv::url();
		$this->assertStringContainsString( 'admin-post.php?action=wml_log_csv&_wpnonce=', $url );
		$this->assertStringNotContainsString( '&amp;', $url );
	}
}

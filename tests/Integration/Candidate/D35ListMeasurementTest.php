<?php
/**
 * Query plans and timings of the v2 list (D35: EXPLAIN at 100,000 and 1,000,000 rows).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Bulk fixtures and EXPLAIN in the disposable database.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Queries are prepared in the helpers and passed in as strings.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Application\Logs\LogList;
use WPVibes\WPMailLog\Application\Logs\LogQuery;
use WPVibes\WPMailLog\Domain\Storage\LegacyIdentity;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\FailureStore;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;
use WPVibes\WPMailLog\Tests\Integration\Proofs\Evidence;

/**
 * Seeds N captured emails, N old rows and copies of every second old row, so
 * the list has 1.5 N new emails, N / 2 old rows not copied and the copied-row
 * check is active. N is 100,000 by default (the CI measurement cell) and can
 * be raised with WML_MEASURE_ROWS for the 1,000,000-row run. Assertions cover
 * correctness only; timings and plans are evidence (WML_PROOF_EVIDENCE).
 *
 * @coversNothing
 * @group measurement
 */
final class D35ListMeasurementTest extends CandidateTestCase {

	/**
	 * Rows per seeding statement.
	 */
	private const BATCH = 1000;

	/**
	 * Plans and timings of every list query at N rows.
	 */
	public function test_list_query_plans(): void {
		global $wpdb;
		$wanted = getenv( 'WML_MEASURE_ROWS' );
		$rows   = max( 1000, false === $wanted || '' === $wanted ? 100000 : (int) $wanted );
		$rows   = $rows - $rows % 4;

		$seed_start = hrtime( true );
		$this->seed( $rows );
		$seed_ms = ( hrtime( true ) - $seed_start ) / 1e6;

		$emails   = new EmailRepository( $wpdb );
		$legacy   = new LegacyEntryRepository( $wpdb );
		$failures = new FailureStore( $wpdb );
		$list     = new LogList( $emails, $legacy, $failures );
		$new      = $rows + $rows / 2;
		$old      = $rows / 2;
		$query    = static fn( array $params ): LogQuery => LogQuery::from_v2( $params );

		// Correctness at this size.
		$first = $list->page( $query( array() ) );
		$this->assertNotNull( $first );
		$this->assertSame( array( $new, $old ), array( $first['total_new'], $first['total_old'] ) );
		$this->assertCount( 20, $first['emails'] );
		$spanning = $query(
			array(
				'page'     => intdiv( $new, 7 ) + 1,
				'per_page' => 7,
			)
		);
		$span     = $list->page( $spanning );
		$this->assertNotNull( $span );
		$this->assertNotSame( array(), $span['emails'], 'The page starts in the new part…' );
		$this->assertNotSame( array(), $span['old'], '…and ends in the old part.' );
		$this->assertSame( 7, count( $span['emails'] ) + count( $span['old'] ) );
		$this->assertSame( (string) ( $rows - 1 ), $span['old'][0]['id'], 'Even old IDs are copied; the newest not copied is N - 1.' );
		$detail_id = (int) $first['emails'][0]['email_id'];

		$deep_new  = $query(
			array(
				'page'     => (int) ( $new / 40 ),
				'per_page' => 20,
			)
		);
		$deep_old  = $query(
			array(
				'page'     => (int) ( ( $new + $old / 2 ) / 20 ),
				'per_page' => 20,
			)
		);
		$filtered  = $query(
			array(
				'filter' => array(
					array(
						'key'      => 'subject',
						'operator' => 'LIKE',
						'value'    => 'subject 1234',
					),
				),
			)
		);
		$dated     = $query(
			array(
				'start_date' => '2024-03-01',
				'end_date'   => '2024-03-31',
			)
		);
		$failed    = $query( array( 'with_failure' => true ) );
		$requests  = array_column( $failures->newest(), 'request_id' );
		$open      = array_column( $failures->newest(), 'open_call' );
		$offset    = static fn( LogQuery $q ): int => $q->page_size * $q->page_index;
		$old_start = static fn( LogQuery $q ): int => max( 0, $offset( $q ) - $new );

		$timings = array(
			'page_1_ms'                    => $this->median_ms( static fn() => $list->page( $query( array() ) ) ),
			'page_deep_new_ms'             => $this->median_ms( static fn() => $list->page( $deep_new ) ),
			'page_spanning_parts_ms'       => $this->median_ms( static fn() => $list->page( $spanning ) ),
			'page_deep_old_ms'             => $this->median_ms( static fn() => $list->page( $deep_old ) ),
			'filtered_subject_page_1_ms'   => $this->median_ms( static fn() => $list->page( $filtered ) ),
			'date_range_page_1_ms'         => $this->median_ms( static fn() => $list->page( $dated ) ),
			'with_failure_page_1_ms'       => $this->median_ms( static fn() => $list->page( $failed ) ),
			'old_total_recount_ms'         => $this->median_ms(
				static function () use ( $list, $query ): void {
					delete_transient( LogList::OLD_TOTAL_CACHE );
					$list->page( $query( array() ) );
				}
			),
			'new_totals_recount_ms'        => $this->median_ms(
				static function () use ( $list, $query ): void {
					delete_transient( LogList::NEW_TOTAL_CACHE );
					$list->page( $query( array() ) );
				}
			),
			'new_totals_full_count_ms'     => $this->median_ms( static fn() => $emails->totals( 0, PHP_INT_MAX, PHP_INT_MAX - 1000 ) ),
			'old_total_count_no_copies_ms' => $this->median_ms( static fn() => $legacy->count_uncopied( $query( array() ), false ) ),
			'new_count_ms'                 => $this->median_ms( static fn() => $emails->count( $query( array() ), array() ) ),
			'copied_count_ms'              => $this->median_ms( static fn() => $emails->copied() ),
			'old_max_id_ms'                => $this->median_ms( static fn() => $legacy->max_id() ),
			'new_summaries_page_1_ms'      => $this->median_ms( static fn() => $emails->summaries( $query( array() ), 0, 20, array() ) ),
			'new_summaries_deep_ms'        => $this->median_ms( static fn() => $emails->summaries( $deep_new, $offset( $deep_new ), 20, array() ) ),
			'old_page_deep_ms'             => $this->median_ms( static fn() => $legacy->uncopied( $deep_old, $old_start( $deep_old ), 20, true ) ),
			'detail_ms'                    => $this->median_ms( static fn() => $list->email( $detail_id ) ),
			'failure_panel_ms'             => $this->median_ms( static fn() => $list->failures() ),
		);

		$plans = array(
			'new_page_1'              => $this->plan( static fn() => $emails->summaries( $query( array() ), 0, 20, array() ) ),
			'new_page_deep'           => $this->plan( static fn() => $emails->summaries( $deep_new, $offset( $deep_new ), 20, array() ) ),
			'new_count'               => $this->plan( static fn() => $emails->count( $query( array() ), array() ) ),
			'new_count_date_range'    => $this->plan( static fn() => $emails->count( $dated, array() ) ),
			'new_with_failure'        => $this->plan( static fn() => $emails->summaries( $failed, 0, 20, $requests ) ),
			'request_sizes'           => $this->plan( static fn() => $emails->request_sizes( $requests ) ),
			'calls'                   => $this->plan( static fn() => $emails->calls( $requests, $open ) ),
			'copied_count'            => $this->plan( static fn() => $emails->copied() ),
			'totals_full_copied'      => $this->plan( static fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(email_id) FROM %i FORCE INDEX (legacy_source) WHERE legacy_id IS NOT NULL AND email_id <= %d', $wpdb->prefix . StoreSchema::EMAILS, PHP_INT_MAX ) ) ),
			'totals_full_emails'      => $this->plan( static fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(email_id) FROM %i FORCE INDEX (created_gmt) WHERE email_id <= %d', $wpdb->prefix . StoreSchema::EMAILS, PHP_INT_MAX ) ) ),
			'totals_increment'        => $this->plan( static fn() => $emails->totals( $new - 1000, PHP_INT_MAX, $new - 900 ) ),
			'new_page_last'           => $this->plan( static fn() => $emails->summaries( $spanning, $offset( $spanning ), 7, array() ) ),
			'old_page_deep_anti_join' => $this->plan( static fn() => $legacy->uncopied( $deep_old, $old_start( $deep_old ), 20, true ) ),
			'old_count_anti_join'     => $this->plan( static fn() => $legacy->count_uncopied( $query( array() ), true ) ),
			'old_count_filtered'      => $this->plan( static fn() => $legacy->count_uncopied( $filtered, true ) ),
		);

		foreach ( array( 'new_page_1', 'new_page_deep', 'new_page_last' ) as $name ) {
			$paging = array_values( array_filter( $plans[ $name ], static fn( string $line ): bool => str_starts_with( $line, 'DERIVED' ) ) );
			$this->assertCount( 1, $paging, $name );
			$this->assertStringContainsString( 'key=created_gmt', $paging[0], "{$name}: the page is found on the created_gmt index." );
			$this->assertStringContainsString( 'Using index', $paging[0], "{$name}: without reading rows." );
			$this->assertStringNotContainsString( 'filesort', $paging[0], $name );
		}
		foreach ( array( 'old_page_deep_anti_join', 'old_count_anti_join', 'old_count_filtered' ) as $name ) {
			$this->assertStringContainsString( 'DEPENDENT SUBQUERY m type=ref key=legacy_source', implode( "\n", $plans[ $name ] ), "{$name}: the copied-row check is one legacy_source lookup per old row." );
			$this->assertStringNotContainsString( 'MATERIALIZED', implode( "\n", $plans[ $name ] ), $name );
		}
		$this->assertStringContainsString( 'key=legacy_source', implode( ' ', $plans['totals_full_copied'] ) );
		$this->assertStringContainsString( 'Using index', implode( ' ', $plans['totals_full_copied'] ) );

		Evidence::record(
			"measurements.list_{$rows}",
			array(
				'rows_seeded'      => array(
					'captured_emails'  => $rows,
					'old_rows'         => $rows,
					'copied_old_rows'  => $old,
					'listed_total'     => $new + $old,
					'seed_ms'          => round( $seed_ms ),
					'mysql_version'    => $wpdb->db_server_info(),
					'buffer_pool_size' => $wpdb->get_var( 'SELECT @@innodb_buffer_pool_size' ),
				),
				'timings_median_5' => $timings,
				'plans'            => $plans,
			)
		);
	}

	/**
	 * Seeds N old rows, N captured emails, copies of the even old rows and 100 failures.
	 *
	 * Captured emails share each second in threes and each request in fours.
	 *
	 * @param int $rows N.
	 */
	private function seed( int $rows ): void {
		global $wpdb;
		$emails = $wpdb->prefix . StoreSchema::EMAILS;
		$body   = str_repeat( 'Synthetic body text. ', 20 );
		for ( $offset = 0; $offset < $rows; $offset += self::BATCH ) {
			$legacy   = array();
			$captured = array();
			$last     = min( $rows, $offset + self::BATCH );
			for ( $i = $offset + 1; $i <= $last; $i++ ) {
				$day        = sprintf( '2024-%02d-%02d %02d:%02d:00', 1 + $i % 12, 1 + $i % 28, $i % 24, $i % 60 );
				$legacy[]   = $wpdb->prepare( '(%d, %s, %s, %s, %s, %s, %s, %s, %s)', $i, "old{$i}@example.test", "Old subject {$i}", $body, '', 'false', $day, $day, '' );
				$captured[] = $wpdb->prepare(
					"(UUID(), 'captured', NULL, NULL, %s, %s, %s, %s, '[]', '[]', '[]', 'plugin', 'synthetic', 'medium', 'cron', %s, %d)",
					gmdate( 'Y-m-d H:i:s', 1735689600 + intdiv( $i, 3 ) ),
					"[\"user{$i}@example.test\"]",
					"Synthetic subject {$i}",
					$body,
					md5( 'request-' . intdiv( $i, 4 ) ),
					1 + $i % 4
				);
			}
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (id, to_email, subject, message, headers, attachments, sent_date, captured_gmt, attachments_file) VALUES ', self::table() ) . implode( ',', $legacy ) );
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (attempt_uuid, origin, legacy_id, legacy_key, created_gmt, recipients, subject, message, headers, attachments, embeds, source_type, source_slug, source_confidence, context, request_id, call_no) VALUES ', $emails ) . implode( ',', $captured ) );
		}
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (attempt_uuid, origin, legacy_id, legacy_key, created_gmt, recipients, subject, message, headers, attachments, embeds, source_type, source_slug, source_confidence, context, request_id, call_no) SELECT UUID(), 'migrated', e.id, " . LegacyIdentity::SQL_EXPRESSION . ", e.captured_gmt, CONCAT('[\"', e.to_email, '\"]'), e.subject, e.message, '[]', '[]', '[]', 'unknown', '', 'low', 'unknown', '', 0 FROM %i e WHERE MOD(e.id, 2) = 0",
				$emails,
				self::table()
			)
		);
		for ( $i = 0; $i < 100; $i++ ) {
			$wpdb->insert(
				$wpdb->prefix . StoreSchema::FAILURES,
				array(
					'failure_code' => 'phpmailer_1',
					'failed_gmt'   => '2026-12-19 10:00:00',
					'request_id'   => md5( 'request-' . intdiv( $rows - $i * 7, 4 ) ),
					'open_call'    => $i % 3,
				)
			);
		}
	}

	/**
	 * Compact EXPLAIN of the last query an operation ran.
	 *
	 * @param callable $operation Operation.
	 * @return list<string>
	 */
	private function plan( callable $operation ): array {
		global $wpdb;
		$operation();
		$plan = array();
		foreach ( (array) $wpdb->get_results( 'EXPLAIN ' . $wpdb->last_query, ARRAY_A ) as $row ) {
			$plan[] = sprintf( '%s %s type=%s key=%s rows=%s extra=%s', $row['select_type'], $row['table'] ?? '', $row['type'] ?? '', $row['key'] ?? 'NULL', $row['rows'] ?? '', $row['Extra'] ?? '' );
		}

		return $plan;
	}

	/**
	 * Median of five timed runs, in milliseconds.
	 *
	 * @param callable $operation Operation.
	 */
	private function median_ms( callable $operation ): float {
		$samples = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$start = hrtime( true );
			$operation();
			$samples[] = ( hrtime( true ) - $start ) / 1e6;
		}
		sort( $samples );

		return round( $samples[2], 2 );
	}
}

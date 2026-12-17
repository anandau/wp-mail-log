<?php
/**
 * Measurements for the Phase 0B-2 report (100k synthetic rows).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Data-layer proof against custom tables and real DDL; the object cache does not apply.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Queries are prepared in the helper methods below and passed in as strings.

namespace WPVibes\WPMailLog\Tests\Integration\Proofs;

use WPVibes\WPMailLog\Tests\Proofs\Correlation\AttemptObserver;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\LegacyRowMapper;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\Outcome;
use WPVibes\WPMailLog\Tests\Proofs\Storage\AttemptWriter;
use WPVibes\WPMailLog\Tests\Proofs\Storage\DetailsReader;
use WPVibes\WPMailLog\Tests\Proofs\Storage\EntryIdentity;
use WPVibes\WPMailLog\Tests\Proofs\Storage\OrphanSweeper;
use WPVibes\WPMailLog\Tests\Proofs\Storage\Provisioner;

/**
 * Records timings and query plans. Assertions cover correctness only; the
 * numbers are evidence for ADR-0002/0003 and Phase 1 budgets, not gates.
 * Excluded from the default integration run (see phpunit-integration.xml.dist).
 *
 * @coversNothing
 * @group measurement
 */
final class MeasurementTest extends ProofTestCase {

	private const ROWS = 100000;

	/**
	 * Query cost on 100k legacy rows with details for half of them.
	 */
	public function test_query_costs_on_100k_rows(): void {
		global $wpdb;
		$this->seed_bulk( self::ROWS );
		$this->assertSame( (string) self::ROWS, $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::legacy_table() ) ) );

		$provisioner = new Provisioner( $wpdb );
		$start       = hrtime( true );
		$this->assertTrue( $provisioner->provision( time() )->is_ready() );
		$provision_ms = ( hrtime( true ) - $start ) / 1e6;

		$start = hrtime( true );
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (entry_id, entry_key, attempt_uuid, status, captured_gmt) SELECT e.id, ' . EntryIdentity::SQL_EXPRESSION . ", UUID(), ELT(1 + MOD(e.id, 3), 'sent', 'failed', 'unknown'), e.captured_gmt FROM %i e WHERE MOD(e.id, 2) = 0",
				self::details_table(),
				self::legacy_table()
			)
		);
		$details_fill_ms = ( hrtime( true ) - $start ) / 1e6;
		$wpdb->query( $wpdb->prepare( 'ANALYZE TABLE %i, %i', self::legacy_table(), self::details_table() ) );

		$reader  = new DetailsReader( $wpdb, $provisioner );
		$sweeper = new OrphanSweeper( $wpdb, $provisioner );
		$legacy  = $this->legacy_list_sql( 0 );
		$count   = $this->legacy_count_sql();

		$page = $reader->page( 20, 0 );
		$this->assertCount( 20, $page );
		// Even IDs have details, odd IDs are historical.
		$this->assertSame( self::ROWS, $page[0]['id'] );
		$this->assertNotSame( 'not_tracked', $page[0]['status'] );
		$this->assertSame( 'not_tracked', $page[1]['status'] );
		$first = $sweeper->sweep( 1000 );
		$this->assertSame( 1000, $first['examined'] );
		$this->assertSame( 0, $first['deleted'] );

		Evidence::record(
			'measurements.queries_100k',
			array(
				'rows'                                  => self::ROWS,
				'details_rows'                          => self::ROWS / 2,
				'provision_ms'                          => round( $provision_ms, 1 ),
				'details_bulk_fill_ms'                  => round( $details_fill_ms, 1 ),
				'legacy_v116_list_page1_ms'             => $this->median_ms( static fn () => $wpdb->get_results( $legacy ) ),
				'legacy_v116_count_ms'                  => $this->median_ms( static fn () => $wpdb->get_var( $count ) ),
				'reader_page1_with_details_ms'          => $this->median_ms( static fn () => $reader->page( 20, 0 ) ),
				'reader_page_offset_50000_ms'           => $this->median_ms( static fn () => $reader->page( 20, 50000 ) ),
				'naive_join_offset_50000_ms'            => $this->median_ms( fn () => $wpdb->get_results( $this->naive_join_sql( 50000 ) ) ),
				'legacy_v116_list_offset_50000_ms'      => $this->median_ms( fn () => $wpdb->get_results( $this->legacy_list_sql( 50000 ) ) ),
				'reader_entry_detail_ms'                => $this->median_ms( static fn () => $reader->entry( 50000 ) ),
				'orphan_sweep_batch_1000_no_orphans_ms' => $this->median_ms( static fn () => $sweeper->sweep( 1000, 25000 ) ),
				'readiness_check_uncached_ms'           => $this->median_ms( static fn () => ( new Provisioner( $wpdb ) )->is_ready() ),
				'explain_legacy_list'                   => $this->explain( $legacy ),
				'explain_naive_join_page1'              => $this->explain( $this->naive_join_sql( 0 ) ),
			)
		);
	}

	/**
	 * Per-mail overhead with the fake transport, 300 sends per configuration.
	 */
	public function test_capture_overhead_per_mail(): void {
		global $wpdb;
		$provisioner = new Provisioner( $wpdb );
		$this->assertTrue( $provisioner->provision( time() )->is_ready() );
		$writer = new AttemptWriter( $wpdb, $provisioner );

		$configurations = array(
			'no_logging'          => static function (): callable {
				return static function (): void {};
			},
			'legacy_v116_capture' => static function (): callable {
				add_filter( 'wp_mail', array( \WML\Classes\Capture_Mail::class, 'log_email' ) );
				return static function (): void {
					remove_filter( 'wp_mail', array( \WML\Classes\Capture_Mail::class, 'log_email' ) );
				};
			},
			'observer_only'       => static function (): callable {
				$observer = new AttemptObserver( static function (): void {} );
				$observer->register();
				return static function () use ( $observer ): void {
					$observer->finish();
					$observer->unregister();
				};
			},
			'observer_and_writer' => static function () use ( $writer ): callable {
				$observer = new AttemptObserver(
					static function ( Outcome $outcome ) use ( $writer ): void {
						$writer->complete( $outcome->attempt_uuid, $outcome->status, $outcome->reason, $outcome->error_code, $outcome->error_message, gmdate( 'Y-m-d H:i:s' ), $outcome->duration_ms );
					},
					static function ( string $uuid, array $atts ) use ( $writer ): void {
						$writer->record( LegacyRowMapper::map( $atts, current_time( 'mysql' ), current_time( 'mysql', true ) ), $uuid, current_time( 'mysql', true ) );
					}
				);
				$observer->register();
				return static function () use ( $observer ): void {
					$observer->finish();
					$observer->unregister();
				};
			},
		);

		$results = array();
		foreach ( $configurations as $name => $configure ) {
			$cleanup = $configure();
			$samples = array();
			for ( $i = 0; $i < 300; $i++ ) {
				$GLOBALS['phpmailer'] = new ScriptedMailer( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Swaps the test suite's mock mailer, as reset_phpmailer_instance() does.
				$start                = hrtime( true );
				$this->assertTrue( wp_mail( 'perf@example.test', 'Overhead sample', 'Synthetic body' ) );
				$samples[] = ( hrtime( true ) - $start ) / 1e3;
			}
			$cleanup();
			sort( $samples );
			$results[ $name ] = array(
				'median_us' => round( $samples[150], 1 ),
				'p95_us'    => round( $samples[285], 1 ),
			);
		}

		$this->assertSame( '300', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::details_table() ) ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status <> %s', self::details_table(), 'sent' ) ) );
		Evidence::record( 'measurements.capture_overhead', $results );
	}

	/**
	 * Inserts $rows synthetic legacy rows in batches of 1000.
	 *
	 * @param int $rows Row count.
	 */
	private function seed_bulk( int $rows ): void {
		global $wpdb;
		for ( $offset = 0; $offset < $rows; $offset += 1000 ) {
			$values = array();
			$last   = min( $rows, $offset + 1000 );
			for ( $i = $offset + 1; $i <= $last; $i++ ) {
				$day      = sprintf( '2025-%02d-%02d %02d:%02d:00', 1 + $i % 12, 1 + $i % 28, $i % 24, $i % 60 );
				$values[] = $wpdb->prepare( '(%d, %s, %s, %s, %s, %s, %s, %s, %s)', $i, "user{$i}@example.test", "Synthetic subject {$i}", str_repeat( 'Synthetic body text. ', 20 ), 'Content-Type: text/html', 'false', $day, $day, '' );
			}
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (id, to_email, subject, message, headers, attachments, sent_date, captured_gmt, attachments_file) VALUES ', self::legacy_table() ) . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Each tuple prepared above.
		}
	}

	/**
	 * The exact v1.1.6 list query (classes/api.php view_log) for a wide date range.
	 *
	 * @param int $offset Offset.
	 */
	private function legacy_list_sql( int $offset ): string {
		global $wpdb;

		return (string) $wpdb->prepare(
			"SELECT DISTINCT id, to_email, subject, message, headers, attachments, DATE_FORMAT(sent_date, '%%Y/%%m/%%d %%H:%%i:%%S') as sent_date, attachments_file as files FROM %i WHERE 1 = 1 AND DATE_FORMAT(sent_date,GET_FORMAT(DATE,'JIS')) >= %s AND DATE_FORMAT(sent_date,GET_FORMAT(DATE,'JIS')) <= %s ORDER BY id DESC LIMIT %d OFFSET %d",
			self::legacy_table(),
			'2020-01-01',
			'2099-12-31',
			20,
			$offset
		);
	}

	/**
	 * The exact v1.1.6 count query.
	 */
	private function legacy_count_sql(): string {
		global $wpdb;

		return (string) $wpdb->prepare(
			"SELECT count(id) FROM %i WHERE 1 = 1 AND DATE_FORMAT(sent_date,GET_FORMAT(DATE,'JIS')) >= %s AND DATE_FORMAT(sent_date,GET_FORMAT(DATE,'JIS')) <= %s",
			self::legacy_table(),
			'2020-01-01',
			'2099-12-31'
		);
	}

	/**
	 * Join without the deferred page, kept for comparison with DetailsReader.
	 *
	 * @param int $offset Offset.
	 */
	private function naive_join_sql( int $offset ): string {
		global $wpdb;

		return (string) $wpdb->prepare(
			'SELECT e.id, e.subject, COALESCE(d.status, %s) AS status FROM %i e LEFT JOIN %i d ON d.detail_id = (SELECT MAX(x.detail_id) FROM %i x WHERE x.entry_id = e.id AND x.entry_key = ' . EntryIdentity::SQL_EXPRESSION . ') ORDER BY e.id DESC LIMIT %d OFFSET %d',
			'not_tracked',
			self::legacy_table(),
			self::details_table(),
			self::details_table(),
			20,
			$offset
		);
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

	/**
	 * Compact EXPLAIN output: table, access type, key and estimated rows.
	 *
	 * @param string $sql Query.
	 * @return list<string>
	 */
	private function explain( string $sql ): array {
		global $wpdb;
		$plan = array();
		foreach ( (array) $wpdb->get_results( 'EXPLAIN ' . $sql, ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql prepared by caller.
			$plan[] = sprintf( '%s %s type=%s key=%s rows=%s', $row['select_type'], $row['table'], $row['type'], $row['key'] ?? 'NULL', $row['rows'] );
		}

		return $plan;
	}
}

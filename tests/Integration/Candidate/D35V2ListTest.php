<?php
/**
 * D35 B: one v2 list, new emails first, then old rows that were not copied.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixtures in the disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Domain\Storage\LegacyIdentity;

/**
 * Order, paging, copied-row hiding, filters and totals of `GET wml/v2/logs`
 * (docs/PHASE_1C_STORAGE.md, D35).
 *
 * @covers \WPVibes\WPMailLog\Application\Logs\LogList
 * @covers \WPVibes\WPMailLog\Rest\V2\LogRoutes
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository
 * @group candidate
 * @group decision-d35
 */
final class D35V2ListTest extends V2TestCase {

	/**
	 * Whether the current test dropped the class-level legacy table.
	 *
	 * @var bool
	 */
	private bool $ran_ddl = false;

	/**
	 * Whether the current test dropped the class-level email table.
	 *
	 * @var bool
	 */
	private bool $dropped_store = false;

	/**
	 * Restores dropped tables after a DDL test, outside the rolled-back transaction.
	 */
	public function tear_down(): void {
		parent::tear_down();
		if ( $this->ran_ddl ) {
			self::drop_legacy_table();
			delete_option( 'wml_db_version' );
			\WML\Classes\DbTable::create_db_table();
			$this->ran_ddl = false;
		}
		if ( $this->dropped_store ) {
			$this->runtime->prepare_storage();
			$this->dropped_store = false;
		}
	}

	/**
	 * F1 (round 0): without a readable email table, every old row is listed and
	 * readable, with no database error printed and permissions unchanged.
	 */
	public function test_old_log_is_readable_without_the_email_table(): void {
		global $wpdb;
		$this->dropped_store = true;
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'wml_emails' ) ); // DDL first: its implicit commit must not keep any fixture.
		$first  = $this->insert_legacy( array( 'subject' => 'Old one' ) );
		$second = $this->insert_legacy( array( 'subject' => 'Old two' ) );

		$wpdb->show_errors();
		ob_start();
		$this->assertSame( array( "old:{$second}", "old:{$first}" ), $this->listed() );
		$data = $this->data( '/wml/v2/logs' );
		$this->assertSame( array( 2, 0, 2, false, true ), array( $data['total'], $data['total_new'], $data['total_old'], $data['new_available'], $data['old_available'] ) );
		$this->assertSame(
			array( "old:{$first}" ),
			$this->listed(
				array(
					'page'     => 2,
					'per_page' => 1,
				)
			)
		);
		$this->assertSame( 'Old one', $this->data( "/wml/v2/old-log/{$first}" )['subject'] );
		$this->assertSame( array(), $this->data( '/wml/v2/failures' )['failures'] );
		$this->assertSame( 404, $this->get( '/wml/v2/logs/1' )->get_status() );
		$this->assertSame( '', ob_get_clean(), 'No database error is printed.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assert_error( $this->get( '/wml/v2/logs' ), 'rest_forbidden', 403 );
		$this->assert_error( $this->get( "/wml/v2/old-log/{$first}" ), 'rest_forbidden', 403 );
	}

	/**
	 * F2 (round 0): a cached zero never hides an old row whose content changed
	 * at the same ID while the highest ID and the copy count stay the same.
	 */
	public function test_cached_total_never_hides_a_restored_row(): void {
		global $wpdb;
		$id = $this->insert_legacy( array( 'subject' => 'Original' ) );
		$this->copy_legacy( $id );
		$this->assertSame( 0, $this->data( '/wml/v2/logs' )['total_old'] );
		$this->assertSame( 0, get_transient( 'wml_old_log_total' )['total'] ?? null, 'The zero is cached.' );

		$wpdb->update( self::table(), array( 'subject' => 'Restored, different content' ), array( 'id' => $id ) );

		$data = $this->data( '/wml/v2/logs' );
		$this->assertSame( array( 'email', 'old' ), array_column( $data['items'], 'type' ) );
		$this->assertSame( 'Restored, different content', $data['items'][1]['subject'] );
		$this->assertSame( array( 1, 2 ), array( $data['total_old'], $data['total'] ) );
		$this->assertSame( 1, get_transient( 'wml_old_log_total' )['total'] ?? null, 'The disagreeing page recounted the cache.' );
	}

	/**
	 * F5 (round 1): pages past the end, an empty log and a filter with no
	 * match report the counted totals, in the body and in both headers.
	 */
	public function test_empty_pages_keep_the_counted_totals(): void {
		$totals = function ( array $params ): array {
			$response = $this->get( '/wml/v2/logs', $params );
			$this->assertSame( 200, $response->get_status() );
			$data    = $response->get_data();
			$headers = $response->get_headers();

			return array( count( $data['items'] ), $data['total'], $data['total_new'], $data['total_old'], $headers['X-WP-Total'], $headers['X-WP-TotalPages'] );
		};

		$this->assertSame( array( 0, 0, 0, 0, '0', '0' ), $totals( array( 'page' => 2 ) ), 'Empty log, page 2.' );

		for ( $i = 0; $i < 7; $i++ ) {
			$this->insert_email();
		}
		for ( $i = 0; $i < 5; $i++ ) {
			$this->insert_legacy();
		}
		$this->assertSame(
			array( 0, 12, 7, 5, '12', '4' ),
			$totals(
				array(
					'page'     => 6,
					'per_page' => 3,
				)
			),
			'Past the end, cache cold.'
		);
		$this->assertSame(
			array( 0, 12, 7, 5, '12', '4' ),
			$totals(
				array(
					'page'     => 6,
					'per_page' => 3,
				)
			),
			'Past the end, cache warm.'
		);
		$this->assertSame(
			array( 3, 12, 7, 5, '12', '4' ),
			$totals(
				array(
					'page'     => 4,
					'per_page' => 3,
				)
			),
			'Last page.'
		);

		$none = array(
			'page'   => 3,
			'filter' => array(
				array(
					'key'      => 'subject',
					'operator' => '=',
					'value'    => 'No such subject',
				),
			),
		);
		$this->assertSame( array( 0, 0, 0, 0, '0', '0' ), $totals( $none ), 'A filter with no match.' );
	}

	/**
	 * Activation clears the cached total, so a re-upgrade recounts (D35).
	 */
	public function test_activation_clears_the_cached_total(): void {
		$this->insert_legacy();
		$this->data( '/wml/v2/logs' );
		$this->assertIsArray( get_transient( 'wml_old_log_total' ) );
		$this->candidate()->plugin->activate();
		$this->assertFalse( get_transient( 'wml_old_log_total' ) );
	}

	/**
	 * New emails newest first by created_gmt, then email_id; then old rows by id.
	 */
	public function test_new_emails_then_old_rows(): void {
		$old_a = $this->insert_legacy( array( 'subject' => 'Old A' ) );
		$old_b = $this->insert_legacy( array( 'subject' => 'Old B' ) );
		$late  = $this->insert_email( array( 'created_gmt' => '2026-12-19 10:00:00' ) );
		$early = $this->insert_email( array( 'created_gmt' => '2026-12-18 10:00:00' ) );
		$tie_1 = $this->insert_email( array( 'created_gmt' => '2026-12-19 10:00:00' ) );

		$this->assertSame(
			array( "email:{$tie_1}", "email:{$late}", "email:{$early}", "old:{$old_b}", "old:{$old_a}" ),
			$this->listed()
		);
		$data = $this->data( '/wml/v2/logs' );
		$this->assertSame( array( 5, 3, 2 ), array( $data['total'], $data['total_new'], $data['total_old'] ) );
		$old = $data['items'][3];
		$this->assertTrue( $old['read_only'] );
		$this->assertNull( $old['source'] );
		$this->assertNull( $old['request_id'] );
		$this->assertSame( 'Old B', $old['subject'] );
		$this->assertArrayNotHasKey( 'message', $old, 'The list carries no body.' );
		$this->assertArrayNotHasKey( 'message', $data['items'][0] );
	}

	/**
	 * Many emails in one second and a page that spans both parts: every row
	 * appears exactly once over all pages, in the total order.
	 */
	public function test_paging_is_exact_across_ties_and_parts(): void {
		$expected = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$expected[] = 'email:' . $this->insert_email( array( 'created_gmt' => '2026-12-19 10:00:00' ) );
		}
		$expected = array_reverse( $expected );
		$old      = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$old[] = 'old:' . $this->insert_legacy();
		}
		$expected = array_merge( $expected, array_reverse( $old ) );

		$seen = array();
		for ( $page = 1; $page <= 4; $page++ ) {
			$data = $this->data(
				'/wml/v2/logs',
				array(
					'page'     => $page,
					'per_page' => 3,
				)
			);
			$this->assertSame( 12, $data['total'] );
			foreach ( $data['items'] as $item ) {
				$seen[] = $item['type'] . ':' . $item['id'];
			}
		}
		$this->assertSame( $expected, $seen );
		$this->assertSame(
			array(),
			$this->listed(
				array(
					'page'     => 5,
					'per_page' => 3,
				)
			)
		);

		$response = $this->get( '/wml/v2/logs', array( 'per_page' => 5 ) );
		$this->assertSame( '12', $response->get_headers()['X-WP-Total'] );
		$this->assertSame( '3', $response->get_headers()['X-WP-TotalPages'] );
	}

	/**
	 * A copied row is hidden only while its legacy ID and its current key match.
	 */
	public function test_copied_rows_are_hidden_by_id_and_key(): void {
		$copied  = $this->insert_legacy( array( 'subject' => 'Copied' ) );
		$changed = $this->insert_legacy( array( 'subject' => 'Same ID, other content' ) );
		$kept    = $this->insert_legacy( array( 'subject' => 'Not copied' ) );
		$copy    = $this->copy_legacy( $copied );
		$stale   = $this->copy_legacy( $changed, LegacyIdentity::key( array( 'id' => (string) $changed ) ) );

		$this->assertSame( array( "email:{$stale}", "email:{$copy}", "old:{$kept}", "old:{$changed}" ), $this->listed() );
		$data = $this->data( '/wml/v2/logs' );
		$this->assertSame( 2, $data['total_old'] );
		$this->assertSame( 'migrated', $data['items'][1]['origin'] );
		$this->assertSame( $copied, $data['items'][1]['legacy_id'] );
		$this->assertSame( 404, $this->get( "/wml/v2/old-log/{$copied}" )->get_status(), 'A copied row is not offered as an old row.' );
		$this->assertSame( 200, $this->get( "/wml/v2/old-log/{$changed}" )->get_status() );

		$this->assertSame( 200, $this->delete( "/wml/v2/logs/{$copy}" )->get_status() );
		$this->assertContains( "old:{$copied}", $this->listed(), 'Deleting the copy shows the old row again.' );
		$this->assertSame( 3, $this->data( '/wml/v2/logs' )['total_old'], 'The cached total follows the delete.' );
	}

	/**
	 * D59: once every old row has its copy, filtered lists and the old-log
	 * status do not search the old table. Deleting a copy brings its old row
	 * back, filtered too.
	 */
	public function test_fully_copied_old_table_is_not_searched(): void {
		$first  = $this->insert_legacy( array( 'subject' => 'Old order one' ) );
		$second = $this->insert_legacy( array( 'subject' => 'Old order two' ) );
		$copy   = $this->copy_legacy( $first );
		$this->copy_legacy( $second );
		$filter = array(
			'filter' => array(
				array(
					'key'      => 'subject',
					'operator' => 'LIKE',
					'value'    => 'order',
				),
			),
		);

		$this->assertSame( 0, $this->data( '/wml/v2/logs' )['total_old'] );
		$queries = array();
		$record  = static function ( string $query ) use ( &$queries ): string {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $record );
		$data = $this->data( '/wml/v2/logs', $filter );
		$this->data( '/wml/v2/logs', array( 'status' => 'old' ) );
		remove_filter( 'query', $record );
		$this->assertSame( 2, $data['total_new'] );
		$this->assertSame( 0, $data['total_old'] );
		$old_table = self::table();
		$this->assertSame(
			array(),
			array_values( array_filter( $queries, static fn( string $query ): bool => str_contains( $query, "`{$old_table}` e" ) ) ),
			'The old table is not searched.'
		);

		$this->assertSame( 200, $this->delete( "/wml/v2/logs/{$copy}" )->get_status() );
		$this->assertSame( array( "old:{$first}" ), array_values( array_filter( $this->listed( $filter ), static fn( string $item ): bool => str_starts_with( $item, 'old:' ) ) ) );
		$this->assertSame( 1, $this->data( '/wml/v2/logs', $filter )['total_old'] );
	}

	/**
	 * Identical content with the same ID counts as copied; NULL and '' differ.
	 */
	public function test_identity_key_matches_mysql(): void {
		global $wpdb;
		$null  = $this->insert_legacy(
			array(
				'subject'          => 'Ünïcödé 📧',
				'attachments_file' => null,
			)
		);
		$empty = $this->insert_legacy( array( 'attachments_file' => '' ) );
		foreach ( array( $null, $empty ) as $id ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
			$sql = $wpdb->get_var( $wpdb->prepare( 'SELECT ' . LegacyIdentity::SQL_EXPRESSION . ' FROM %i e WHERE e.id = %d', self::table(), $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed expression.
			$this->assertIsArray( $row );
			$this->assertSame( LegacyIdentity::key( $row ), $sql );
		}
		$this->assertNotSame( LegacyIdentity::key( array( 'attachments_file' => null ) ), LegacyIdentity::key( array( 'attachments_file' => '' ) ) );

		$this->copy_legacy( $null );
		$this->copy_legacy( $empty );
		$this->assertSame( 0, $this->data( '/wml/v2/logs' )['total_old'] );
	}

	/**
	 * Date and text filters apply to both parts; totals are counted per request.
	 */
	public function test_filters_apply_to_both_parts(): void {
		$new_match = $this->insert_email(
			array(
				'subject'     => 'Invoice 7',
				'created_gmt' => get_gmt_from_date( '2026-03-10 12:00:00' ),
			)
		);
		$this->insert_email(
			array(
				'subject'     => 'Invoice 8',
				'created_gmt' => get_gmt_from_date( '2026-04-10 12:00:00' ),
			)
		);
		$this->insert_email(
			array(
				'subject'     => 'Hello',
				'created_gmt' => get_gmt_from_date( '2026-03-11 12:00:00' ),
			)
		);
		$old_match = $this->insert_legacy(
			array(
				'subject'   => 'Invoice 3',
				'sent_date' => '2026-03-12 08:00:00',
			)
		);
		$this->insert_legacy(
			array(
				'subject'   => 'Invoice 4',
				'sent_date' => '2026-05-12 08:00:00',
			)
		);
		$this->insert_legacy(
			array(
				'subject'   => 'Other',
				'sent_date' => '2026-03-12 08:00:00',
			)
		);

		$params = array(
			'start_date' => '2026-03-01',
			'end_date'   => '2026-03-31',
			'filter'     => array(
				array(
					'key'      => 'subject',
					'operator' => 'LIKE',
					'value'    => 'Invoice',
				),
			),
		);
		$this->assertSame( array( "email:{$new_match}", "old:{$old_match}" ), $this->listed( $params ) );
		$data = $this->data( '/wml/v2/logs', $params );
		$this->assertSame( array( 2, 1, 1 ), array( $data['total'], $data['total_new'], $data['total_old'] ) );

		$params['filter'][] = array(
			'key'      => 'to_email',
			'operator' => '=',
			'value'    => 'old@example.test',
		);
		$params['relation'] = 'AND';
		$this->assertSame( array( "old:{$old_match}" ), $this->listed( $params ) );
	}

	/**
	 * Without the old table the list shows new emails only, and prints no database error.
	 */
	public function test_missing_old_table_lists_new_emails_only(): void {
		global $wpdb;
		$this->ran_ddl = true;
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		self::drop_legacy_table(); // DDL first: its implicit commit must not keep any fixture.
		$email = $this->insert_email();

		$wpdb->show_errors();
		ob_start();
		$this->assertSame( array( "email:{$email}" ), $this->listed() );
		$this->assertSame( 0, $this->data( '/wml/v2/logs' )['total_old'] );
		$this->assertSame( 404, $this->get( '/wml/v2/old-log/1' )->get_status() );
		$this->assertSame( '', ob_get_clean() );
		$this->assertFalse( get_transient( 'wml_old_log_total' ) );
	}

	/**
	 * The unfiltered old total is cached and recounted when its fingerprint changes.
	 */
	public function test_old_total_is_cached_by_fingerprint(): void {
		$this->insert_legacy();
		$this->assertSame( 1, $this->data( '/wml/v2/logs' )['total_old'] );
		$cached = get_transient( 'wml_old_log_total' );
		$this->assertIsArray( $cached );
		$this->assertSame( 1, $cached['total'] );

		$second = $this->insert_legacy();
		$this->assertSame( 2, $this->data( '/wml/v2/logs' )['total_old'], 'A new highest ID recounts.' );
		$this->copy_legacy( $second );
		$this->assertSame( 1, $this->data( '/wml/v2/logs' )['total_old'], 'A copy recounts.' );
	}

	/**
	 * Request and failure filters never match old rows (D38).
	 */
	public function test_request_filters_exclude_old_rows(): void {
		$this->insert_legacy();
		$email = $this->insert_email( array( 'request_id' => str_repeat( 'b', 32 ) ) );
		$this->insert_email( array( 'request_id' => str_repeat( 'c', 32 ) ) );

		$this->assertSame( array( "email:{$email}" ), $this->listed( array( 'request' => str_repeat( 'b', 32 ) ) ) );
		$this->assertSame( 0, $this->data( '/wml/v2/logs', array( 'request' => str_repeat( 'b', 32 ) ) )['total_old'] );
	}
}

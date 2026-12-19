<?php
/**
 * The cached email totals of the v2 list (1D-2 measurements).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixtures in the disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

/**
 * The unfiltered number of emails and of copied old rows is counted once,
 * then kept current from the IDs near and above the cached highest ID.
 * Late commits are counted, deletes and activation clear it, an overcount is
 * recounted from the page, and filtered totals are always counted.
 *
 * @covers \WPVibes\WPMailLog\Application\Logs\LogList
 * @covers \WPVibes\WPMailLog\Application\Logs\DeleteService
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository
 * @group candidate
 */
final class D35V2TotalsCacheTest extends V2TestCase {

	/**
	 * The cached value.
	 *
	 * @return array<string, int>
	 */
	private function cached(): array {
		$cached = get_transient( 'wml_email_totals' );
		$this->assertIsArray( $cached );

		return $cached;
	}

	/**
	 * Emails and copies after the first count are added by ID.
	 */
	public function test_new_ids_are_added_to_the_cached_totals(): void {
		$this->insert_email();
		$this->assertSame( 1, $this->data( '/wml/v2/logs' )['total_new'] );
		$first = $this->cached();
		$this->assertSame( 1, $first['total'] );
		$this->assertSame( 0, $first['copied'] );

		$second = $this->insert_email();
		$old    = $this->insert_legacy();
		$this->copy_legacy( $old );
		$this->assertSame( 3, $this->data( '/wml/v2/logs' )['total_new'] );
		$this->assertSame( 0, $this->data( '/wml/v2/logs' )['total_old'], 'The copy counts as copied.' );
		$after = $this->cached();
		$this->assertSame( array( 3, 1 ), array( $after['total'], $after['copied'] ) );
		$this->assertGreaterThan( $second, $after['max'] );
		$this->assertSame( $first['until'], $after['until'], 'Adding new IDs keeps the hourly recount.' );
		$this->assertSame( array( 3, 1 ), array( $after['window_total'], $after['window_copied'] ), 'All three IDs are inside the recount window.' );
	}

	/**
	 * An email committed after the count with an ID below the cached highest
	 * ID (allocated earlier by a slow transaction) is counted and listed.
	 */
	public function test_late_commit_below_the_cached_max_is_counted(): void {
		global $wpdb;
		$first = $this->insert_email( array( 'created_gmt' => '2026-12-19 12:00:03' ) );
		$late  = $this->insert_email( array( 'created_gmt' => '2026-12-19 12:00:02' ) );
		$last  = $this->insert_email( array( 'created_gmt' => '2026-12-19 12:00:01' ) );
		$old   = $this->insert_legacy();
		$wpdb->delete( $wpdb->prefix . 'wml_emails', array( 'email_id' => $late ) );
		$this->assertSame( 2, $this->data( '/wml/v2/logs' )['total_new'] );
		$this->assertSame( $last, $this->cached()['max'] );

		$this->insert_email(
			array(
				'email_id'    => $late,
				'created_gmt' => '2026-12-19 12:00:02',
			)
		);
		// The last page of the new part first: no full page has been read yet to disagree with the cache.
		$page = $this->data(
			'/wml/v2/logs',
			array(
				'page'     => 3,
				'per_page' => 1,
			)
		);
		$this->assertSame( "email:{$last}", $page['items'][0]['type'] . ':' . $page['items'][0]['id'], 'The new part still ends with the oldest email.' );
		$this->assertSame( 3, $page['total_new'] );
		$this->assertSame( array( "email:{$first}", "email:{$late}", "email:{$last}", "old:{$old}" ), $this->listed() );
	}

	/**
	 * A late commit further below the cached highest ID than the recount
	 * window (round 0 F1) is listed at the new/old boundary, with and without
	 * old rows, before the cache expires; the boundary page is read first.
	 *
	 * @dataProvider old_rows_provider
	 *
	 * @param bool $with_old Whether old rows follow the new emails.
	 */
	public function test_late_commit_outside_the_window_is_never_hidden( bool $with_old ): void {
		global $wpdb;
		$late  = $this->insert_email( array( 'created_gmt' => '2026-12-19 11:00:00' ) );
		$newer = 1100;
		$this->insert_emails( $newer, '2026-12-19 12:00:00' );
		$old = $with_old ? $this->insert_legacy() : null;
		$wpdb->delete( $wpdb->prefix . 'wml_emails', array( 'email_id' => $late ) );
		$this->assertSame( $newer, $this->data( '/wml/v2/logs', array( 'per_page' => 1 ) )['total_new'] );
		$this->assertGreaterThan( $late + 1000, $this->cached()['max'], 'The late ID is outside the recount window.' );

		$this->insert_email(
			array(
				'email_id'    => $late,
				'created_gmt' => '2026-12-19 11:00:00',
			)
		);
		$boundary = $this->data(
			'/wml/v2/logs',
			array(
				'page'     => $newer + 1,
				'per_page' => 1,
			)
		);
		$this->assertSame( array( "email:{$late}" ), array_map( static fn( array $item ): string => $item['type'] . ':' . $item['id'], $boundary['items'] ), 'The boundary page shows the late email, not an old row or nothing.' );
		$this->assertSame( $newer + 1, $boundary['total_new'] );
		$this->assertSame( $newer + 1, $this->cached()['total'], 'Recounted.' );

		$after = $this->data(
			'/wml/v2/logs',
			array(
				'page'     => $newer + 2,
				'per_page' => 1,
			)
		);
		$this->assertSame( null === $old ? array() : array( "old:{$old}" ), array_map( static fn( array $item ): string => $item['type'] . ':' . $item['id'], $after['items'] ) );
	}

	/**
	 * An old-only page requested first, right after a stale undercount (a late
	 * commit outside the window) or a stale overcount, starts at the newest old
	 * row and reports exact totals (review round 1 F1).
	 *
	 * @dataProvider stale_provider
	 *
	 * @param string $stale "under" or "over".
	 */
	public function test_old_only_page_first_with_a_stale_total( string $stale ): void {
		global $wpdb;
		$late  = $this->insert_email( array( 'created_gmt' => '2026-12-19 11:00:00' ) );
		$newer = 1100;
		$this->insert_emails( $newer, '2026-12-19 12:00:00' );
		$older  = $this->insert_legacy();
		$newest = $this->insert_legacy();
		$wpdb->delete( $wpdb->prefix . 'wml_emails', array( 'email_id' => $late ) );
		$this->assertSame( $newer, $this->data( '/wml/v2/logs', array( 'per_page' => 1 ) )['total_new'] );
		if ( 'under' === $stale ) {
			$this->insert_email(
				array(
					'email_id'    => $late,
					'created_gmt' => '2026-12-19 11:00:00',
				)
			);
			$this->assertGreaterThan( $late + 1000, $this->cached()['max'], 'The late ID is outside the recount window.' );
		} else {
			$cached          = $this->cached();
			$cached['total'] = $cached['total'] + 5;
			set_transient( 'wml_email_totals', $cached, HOUR_IN_SECONDS );
		}
		$actual = 'under' === $stale ? $newer + 1 : $newer;
		$ids    = static fn( array $page ): array => array_map( static fn( array $item ): string => $item['type'] . ':' . $item['id'], $page['items'] );

		$first = $this->data(
			'/wml/v2/logs',
			array(
				'page'     => $actual + 1,
				'per_page' => 1,
			)
		);
		$this->assertSame( array( "old:{$newest}" ), $ids( $first ), 'The first old-only page starts at the newest old row.' );
		$this->assertSame( array( $actual, 2 ), array( $first['total_new'], $first['total_old'] ) );

		$second = $this->data(
			'/wml/v2/logs',
			array(
				'page'     => $actual + 2,
				'per_page' => 1,
			)
		);
		$this->assertSame( array( "old:{$older}" ), $ids( $second ) );
		$this->assertSame( $actual, $this->cached()['total'] );
	}

	/**
	 * Stale in each direction.
	 *
	 * @return array<string, array{string}>
	 */
	public static function stale_provider(): array {
		return array(
			'undercount' => array( 'under' ),
			'overcount'  => array( 'over' ),
		);
	}

	/**
	 * With and without old rows.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function old_rows_provider(): array {
		return array(
			'with old rows'    => array( true ),
			'without old rows' => array( false ),
		);
	}

	/**
	 * Inserts emails in one statement, all at one time.
	 *
	 * @param int    $count   Number of emails.
	 * @param string $created created_gmt.
	 */
	private function insert_emails( int $count, string $created ): void {
		global $wpdb;
		$rows = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$rows[] = $wpdb->prepare( "(%s, 'captured', %s, '[\"to@example.test\"]', 'New subject', '<p>New body</p>', '[]', '[]', '[]', 'plugin', 'synthetic-plugin', 'medium', 'frontend', %s, 1)", wp_generate_uuid4(), $created, str_repeat( 'a', 32 ) );
		}
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (attempt_uuid, origin, created_gmt, recipients, subject, message, headers, attachments, embeds, source_type, source_slug, source_confidence, context, request_id, call_no) VALUES ', $wpdb->prefix . 'wml_emails' ) . implode( ',', $rows ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Each row is prepared above.
	}

	/**
	 * A cached total that is too high outside the recount window is
	 * recounted as soon as a page shows fewer emails than it promises.
	 */
	public function test_overcount_outside_the_window_is_recounted(): void {
		$this->insert_email();
		$this->insert_email();
		$this->insert_email();
		$this->data( '/wml/v2/logs' );
		$cached          = $this->cached();
		$cached['total'] = $cached['total'] + 5;
		set_transient( 'wml_email_totals', $cached, HOUR_IN_SECONDS );

		$this->assertSame( 3, $this->data( '/wml/v2/logs' )['total_new'] );
		$this->assertSame( 3, $this->cached()['total'] );
	}

	/**
	 * Emails removed outside the plugin inside the recount window are counted out at once.
	 */
	public function test_removal_inside_the_window_is_counted(): void {
		global $wpdb;
		$this->insert_email();
		$gone = $this->insert_email();
		$this->assertSame( 2, $this->data( '/wml/v2/logs' )['total_new'] );
		$wpdb->delete( $wpdb->prefix . 'wml_emails', array( 'email_id' => $gone ) );

		$this->assertSame( 1, $this->data( '/wml/v2/logs' )['total_new'] );
		$this->assertSame( 1, $this->cached()['total'] );
	}

	/**
	 * Deleting through the plugin and activating clear the cache; an expired value is recounted.
	 */
	public function test_delete_activation_and_expiry_recount(): void {
		$keep = $this->insert_email();
		$gone = $this->insert_email();
		$this->data( '/wml/v2/logs' );
		$this->assertSame( 200, $this->delete( "/wml/v2/logs/{$gone}" )->get_status() );
		$this->assertFalse( get_transient( 'wml_email_totals' ) );
		$this->assertSame( 1, $this->data( '/wml/v2/logs' )['total_new'] );

		$this->candidate()->plugin->activate();
		$this->assertFalse( get_transient( 'wml_email_totals' ) );

		$this->data( '/wml/v2/logs' );
		$cached          = $this->cached();
		$cached['total'] = 7;
		$cached['until'] = time() - 1;
		set_transient( 'wml_email_totals', $cached, HOUR_IN_SECONDS );
		$this->assertSame( 1, $this->data( '/wml/v2/logs' )['total_new'], 'Past its hour the cached value is ignored.' );
		$this->assertSame( array( "email:{$keep}" ), $this->listed() );
	}

	/**
	 * A cached highest ID above the table's (emptied and refilled) is recounted.
	 */
	public function test_cached_max_above_table_max_is_recounted(): void {
		$this->insert_email();
		$this->data( '/wml/v2/logs' );
		$cached          = $this->cached();
		$cached['max']  += 1000;
		$cached['total'] = 50;
		set_transient( 'wml_email_totals', $cached, HOUR_IN_SECONDS );
		$this->assertSame( 1, $this->data( '/wml/v2/logs' )['total_new'] );
	}

	/**
	 * Filtered totals are always counted; the cache only serves the unfiltered list.
	 */
	public function test_filtered_totals_ignore_the_cache(): void {
		$this->insert_email( array( 'subject' => 'Invoice 1' ) );
		$this->insert_email( array( 'subject' => 'Welcome' ) );
		$this->data( '/wml/v2/logs' );
		$cached          = $this->cached();
		$cached['total'] = 40;
		set_transient( 'wml_email_totals', $cached, HOUR_IN_SECONDS );

		$filtered = $this->data(
			'/wml/v2/logs',
			array(
				'filter' => array(
					array(
						'key'      => 'subject',
						'operator' => 'LIKE',
						'value'    => 'Invoice',
					),
				),
			)
		);
		$this->assertSame( 1, $filtered['total_new'] );
	}
}

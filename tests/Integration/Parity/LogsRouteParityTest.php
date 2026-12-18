<?php
/**
 * Parity: POST wml/v1/wml_logs.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

/**
 * Pins the list route's request parameters, response shape and filters.
 *
 * @coversNothing
 * @group parity
 * @group parity-1b
 */
class LogsRouteParityTest extends ParityTestCase {

	private const ROUTE = '/wml/v1/wml_logs';

	/**
	 * Boots the routes for every test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->boot_rest();
	}

	/**
	 * Posts a list request; the legacy admin always sends pageIndex.
	 *
	 * @param array<string, mixed> $params Body parameters.
	 */
	private function list( array $params ): \WP_REST_Response {
		return $this->post_json( self::ROUTE, array_merge( array( 'pageIndex' => 0 ), $params ) );
	}

	/**
	 * Response envelope and row fields.
	 */
	public function test_response_shape(): void {
		$id = $this->insert_row(
			array(
				'headers'   => 'X-Synthetic: 1',
				'sent_date' => '2026-12-01 09:05:07',
			)
		);
		$this->insert_row( array( 'sent_date' => '2026-12-02 10:00:00' ) );
		$this->insert_row( array( 'sent_date' => '2027-01-01 00:00:00' ) );

		$response = $this->list(
			array(
				'startDate' => '2026-11-01',
				'endDate'   => '2026-12-31',
				'pageSize'  => 10,
				'pageIndex' => 0,
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array( 'columns', 'data', 'totalRows', 'rowCount' ), array_keys( $data ) );
		$this->assertSame( array( 'id', 'to_email', 'subject', 'message', 'headers', 'sent_date', 'files' ), $data['columns'] );
		$this->assertSame( '2', $data['totalRows'] );
		$this->assertSame( 1, $data['rowCount'], 'rowCount is num_rows of the count query, not the page size.' );

		$this->assertCount( 2, $data['data'] );
		$oldest = $data['data'][1];
		$this->assertSame(
			array(
				'id'          => (string) $id,
				'to_email'    => 'recipient@example.test',
				'subject'     => 'Synthetic subject',
				'message'     => '<p>Synthetic body</p>',
				'headers'     => 'X-Synthetic: 1',
				'attachments' => 'false',
				'sent_date'   => '2026/12/01 09:05:07',
				'files'       => '',
			),
			$oldest
		);
	}

	/**
	 * Newest first, pageSize and pageIndex.
	 */
	public function test_ordering_and_paging(): void {
		$ids = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = $this->insert_row( array( 'subject' => "Row {$i}" ) );
		}

		$page = $this->list(
			array(
				'pageSize'  => 2,
				'pageIndex' => 1,
			)
		)->get_data();

		$this->assertSame( '5', $page['totalRows'] );
		$this->assertSame( array( (string) $ids[2], (string) $ids[1] ), array_column( $page['data'], 'id' ) );
	}

	/**
	 * Without dates the range is the last 30 days, compared by date only: day 30
	 * is included (any time of day), day 31 is not.
	 */
	public function test_default_range_is_last_30_days(): void {
		$now = time();
		$this->insert_row( array( 'sent_date' => gmdate( 'Y-m-d 23:59:59', $now - 31 * DAY_IN_SECONDS ) ) );
		$day30 = $this->insert_row( array( 'sent_date' => gmdate( 'Y-m-d 00:00:00', $now - 30 * DAY_IN_SECONDS ) ) );
		$today = $this->insert_row( array( 'sent_date' => gmdate( 'Y-m-d 23:59:59', $now ) ) );
		$this->insert_row( array( 'sent_date' => gmdate( 'Y-m-d 00:00:00', $now + DAY_IN_SECONDS ) ) );

		$data = $this->list( array( 'pageSize' => 10 ) )->get_data();

		$this->assertSame( array( (string) $today, (string) $day30 ), array_column( $data['data'], 'id' ) );
		$this->assertSame( '2', $data['totalRows'] );
	}

	/**
	 * Explicit dates are inclusive on both ends, compared by date only.
	 */
	public function test_explicit_range_is_inclusive(): void {
		$this->insert_row( array( 'sent_date' => '2026-03-09 23:59:59' ) );
		$first = $this->insert_row( array( 'sent_date' => '2026-03-10 00:00:00' ) );
		$last  = $this->insert_row( array( 'sent_date' => '2026-03-12 23:59:59' ) );
		$this->insert_row( array( 'sent_date' => '2026-03-13 00:00:00' ) );

		$data = $this->list(
			array(
				'pageSize'  => 10,
				'startDate' => '2026-03-10 15:00:00',
				'endDate'   => '2026-03-12 01:00:00',
			)
		)->get_data();

		$this->assertSame( array( (string) $last, (string) $first ), array_column( $data['data'], 'id' ) );
	}

	/**
	 * Filter cases: each field and operator, AND and OR within the range, and
	 * ignored keys and operators. Fixture rows are A, B, C (see test_filters).
	 *
	 * @return array<string, array{0: list<array<string, string>>, 1: string, 2: list<string>}>
	 */
	public static function filter_cases(): array {
		$f = static fn( string $key, string $operator, string $value ): array => array(
			'key'      => $key,
			'operator' => $operator,
			'value'    => $value,
		);

		return array(
			'to_email LIKE'     => array( array( $f( 'to_email', 'LIKE', 'beta@' ) ), 'AND', array( 'B' ) ),
			'to_email ='        => array( array( $f( 'to_email', '=', 'alpha@example.test' ) ), 'AND', array( 'A' ) ),
			'subject NOT LIKE'  => array( array( $f( 'subject', 'NOT LIKE', 'Alpha' ) ), 'AND', array( 'C', 'B' ) ),
			'subject !='        => array( array( $f( 'subject', '!=', 'Beta report' ) ), 'AND', array( 'C', 'A' ) ),
			'message LIKE'      => array( array( $f( 'message', 'LIKE', 'third' ) ), 'AND', array( 'C' ) ),
			'AND of two'        => array( array( $f( 'subject', 'LIKE', 'report' ), $f( 'message', 'LIKE', 'second' ) ), 'AND', array( 'B' ) ),
			'OR within range'   => array( array( $f( 'subject', '=', 'Alpha report' ), $f( 'subject', '=', 'Gamma 100% off' ) ), 'OR', array( 'C', 'A' ) ),
			'unknown relation'  => array( array( $f( 'subject', 'LIKE', 'report' ), $f( 'message', 'LIKE', 'second' ) ), 'XOR', array( 'B' ) ),
			'ignored key or op' => array( array( $f( 'headers', 'LIKE', 'x' ), $f( 'subject', 'REGEXP', 'x' ), $f( 'subject', 'LIKE', 'Alpha' ) ), 'AND', array( 'A' ) ),
		);
	}

	/**
	 * Conditional filters return exactly the matching rows and totals.
	 *
	 * @dataProvider filter_cases
	 *
	 * @param list<array<string, string>> $filter   Filter clauses.
	 * @param string                      $relation filterRelation.
	 * @param string[]                    $expected Expected fixture names, newest first.
	 */
	public function test_filters( array $filter, string $relation, array $expected ): void {
		$ids = array(
			'A' => $this->insert_row(
				array(
					'to_email' => 'alpha@example.test',
					'subject'  => 'Alpha report',
					'message'  => 'first body',
				)
			),
			'B' => $this->insert_row(
				array(
					'to_email' => 'beta@example.test',
					'subject'  => 'Beta report',
					'message'  => 'second body',
				)
			),
			'C' => $this->insert_row(
				array(
					'to_email' => 'gamma@example.test',
					'subject'  => 'Gamma 100% off',
					'message'  => 'third body',
				)
			),
		);

		$data = $this->list(
			array(
				'pageSize'       => 10,
				'filter'         => $filter,
				'filterRelation' => $relation,
			)
		)->get_data();

		$expected_ids = array_map( static fn( string $name ): string => (string) $ids[ $name ], $expected );
		$this->assertSame( $expected_ids, array_column( $data['data'], 'id' ) );
		$this->assertSame( (string) count( $expected ), $data['totalRows'] );
	}

	/**
	 * LIKE values are escaped: "100%" matches only a literal percent sign (review F8).
	 */
	public function test_like_escapes_percent(): void {
		$literal = $this->insert_row( array( 'subject' => 'Gamma 100% off' ) );
		$this->insert_row( array( 'subject' => 'Gamma 100 dollars' ) );

		$data = $this->list(
			array(
				'pageSize' => 10,
				'filter'   => array(
					array(
						'key'      => 'subject',
						'operator' => 'LIKE',
						'value'    => '100%',
					),
				),
			)
		)->get_data();

		$this->assertSame( array( (string) $literal ), array_column( $data['data'], 'id' ) );
		$this->assertSame( '1', $data['totalRows'], 'The count query escapes the percent sign too.' );
	}

	/**
	 * Defect: OR filter clauses are not grouped, so an OR clause escapes the date range.
	 *
	 * @group parity-change-d27
	 */
	public function test_or_filter_escapes_date_range(): void {
		$old = $this->insert_row(
			array(
				'subject'   => 'Old',
				'sent_date' => gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS ),
			)
		);

		$data = $this->list(
			array(
				'pageSize'       => 10,
				'filterRelation' => 'OR',
				'filter'         => array(
					array(
						'key'      => 'subject',
						'operator' => '=',
						'value'    => 'Nothing',
					),
					array(
						'key'      => 'subject',
						'operator' => '=',
						'value'    => 'Old',
					),
				),
			)
		)->get_data();

		$this->assertSame( array( (string) $old ), array_column( $data['data'], 'id' ) );
	}

	/**
	 * Defect: pageSize is not capped. 101 rows come back for pageSize 101, so a
	 * cap at 100 fails this test.
	 *
	 * @group parity-change-d27
	 */
	public function test_page_size_is_uncapped(): void {
		global $wpdb;
		$now    = current_time( 'mysql' );
		$values = array();
		for ( $i = 0; $i < 101; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %s, %s, %s, %s, %s, %s, %s)', 'r@example.test', "Row {$i}", 'M', '', 'false', $now, $now, '' );
		}
		$wpdb->query( 'INSERT INTO ' . self::table() . ' (to_email, subject, message, headers, attachments, sent_date, captured_gmt, attachments_file) VALUES ' . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Bulk fixture insert; each tuple is prepared.

		$data = $this->list( array( 'pageSize' => 101 ) )->get_data();

		$this->assertCount( 101, $data['data'] );
	}

	/**
	 * Attachment metadata: files are space-joined; missing files report exist=false.
	 */
	public function test_attachment_metadata(): void {
		$this->upload_file( '2026/01/present.pdf' );
		$this->insert_row(
			array(
				'attachments'      => 'true',
				'attachments_file' => '/2026/01/present.pdf,/2026/01/missing.pdf',
			)
		);

		$row = $this->list( array( 'pageSize' => 10 ) )->get_data()['data'][0];

		$this->assertSame( '/2026/01/present.pdf /2026/01/missing.pdf', $row['files'] );
		$this->assertSame(
			array(
				array(
					'name'  => 'present.pdf',
					'path'  => '/2026/01/present.pdf',
					'exist' => true,
				),
				array(
					'name'  => 'missing.pdf',
					'path'  => '/2026/01/missing.pdf',
					'exist' => false,
				),
			),
			$row['dataFile']
		);
	}

	/**
	 * The message is returned in the list, filtered by wp_kses (post + style).
	 */
	public function test_message_is_kses_filtered(): void {
		$this->insert_row( array( 'message' => '<p>Keep</p><script>drop()</script><style>p{}</style>' ) );

		$row = $this->list( array( 'pageSize' => 10 ) )->get_data()['data'][0];

		$this->assertSame( self::legacy_kses( '<p>Keep</p><script>drop()</script><style>p{}</style>' ), $row['message'] );
		$this->assertStringStartsWith( '<p>Keep</p>', $row['message'] );
		$this->assertStringNotContainsString( '<script', $row['message'] );
		$this->assertStringEndsWith( '<style>p{}</style>', $row['message'] );
	}

	/**
	 * Only manage_options may list logs.
	 */
	public function test_requires_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assert_error( $this->list( array() ), 'rest_forbidden', 401 );
	}
}

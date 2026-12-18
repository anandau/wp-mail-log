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
final class LogsRouteParityTest extends ParityTestCase {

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
		$this->insert_row();

		$response = $this->list(
			array(
				'startDate' => '2026-11-01',
				'endDate'   => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ),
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
	 * Without dates the range is the last 30 days, compared by date only.
	 */
	public function test_default_range_is_last_30_days(): void {
		$this->insert_row( array( 'sent_date' => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) ) );
		$recent = $this->insert_row( array( 'sent_date' => gmdate( 'Y-m-d H:i:s', time() - 29 * DAY_IN_SECONDS ) ) );

		$data = $this->list( array( 'pageSize' => 10 ) )->get_data();

		$this->assertSame( array( (string) $recent ), array_column( $data['data'], 'id' ) );
	}

	/**
	 * Conditional filters on allowed keys and operators; unknown ones are ignored.
	 */
	public function test_filters(): void {
		$this->insert_row( array( 'subject' => 'Order shipped' ) );
		$match = $this->insert_row( array( 'subject' => 'Password reset' ) );

		$like = $this->list(
			array(
				'pageSize' => 10,
				'filter'   => array(
					array(
						'key'      => 'subject',
						'operator' => 'LIKE',
						'value'    => 'Password',
					),
					array(
						'key'      => 'headers',
						'operator' => 'LIKE',
						'value'    => 'ignored',
					),
					array(
						'key'      => 'subject',
						'operator' => 'REGEXP',
						'value'    => 'ignored',
					),
				),
			)
		)->get_data();
		$this->assertSame( array( (string) $match ), array_column( $like['data'], 'id' ) );
		$this->assertSame( '1', $like['totalRows'] );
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
	 * Defect: pageSize is not capped.
	 *
	 * @group parity-change-d27
	 */
	public function test_page_size_is_uncapped(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->insert_row();
		}

		$data = $this->list( array( 'pageSize' => 100000 ) )->get_data();

		$this->assertCount( 3, $data['data'] );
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

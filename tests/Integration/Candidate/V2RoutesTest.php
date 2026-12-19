<?php
/**
 * The wml/v2 routes: permissions, detail views, delete and input validation (1D).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads fixtures in the disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Infrastructure\WordPress\OptionOmissionRecorder;

/**
 * Everything but the list order and the failure marks, which D35V2ListTest
 * and D38V2MarksTest cover.
 *
 * @covers \WPVibes\WPMailLog\Rest\V2\LogRoutes
 * @covers \WPVibes\WPMailLog\Application\Logs\DeleteService
 * @group candidate
 */
final class V2RoutesTest extends V2TestCase {

	/**
	 * Only manage_options users reach any route.
	 */
	public function test_routes_need_manage_options(): void {
		$email  = $this->insert_email();
		$routes = array(
			array( 'GET', '/wml/v2/logs' ),
			array( 'GET', "/wml/v2/logs/{$email}" ),
			array( 'DELETE', "/wml/v2/logs/{$email}" ),
			array( 'GET', '/wml/v2/old-log/1' ),
			array( 'GET', '/wml/v2/failures' ),
		);
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( array(
			0       => 401,
			$editor => 403,
		) as $user => $status ) {
			wp_set_current_user( $user );
			foreach ( $routes as $route ) {
				$this->assert_error( rest_do_request( new \WP_REST_Request( $route[0], $route[1] ) ), 'rest_forbidden', $status );
			}
		}
		wp_set_current_user( self::$admin_id );
		$this->assertSame( 200, $this->get( "/wml/v2/logs/{$email}" )->get_status(), 'Nothing was deleted.' );
	}

	/**
	 * The detail view returns the email as stored, with no absolute file path.
	 */
	public function test_email_detail(): void {
		$inside = $this->upload_file( '2026/12/report.pdf' );
		$root   = wp_get_upload_dir()['basedir'];
		$email  = $this->insert_email(
			array(
				'recipients'  => array( 'Ann <ann@example.test>', ' bob@example.test' ),
				'subject'     => 'Hello <b>World</b>',
				'message'     => '<p onclick="x()">Body</p><script>alert(1)</script>',
				'headers'     => array( 'From: Site <site@example.test>', 'X-Custom: 1' ),
				'attachments' => array(
					array(
						'path' => $root . '/' . $inside,
						'name' => 'Report.pdf',
					),
					array(
						'path' => '/etc/synthetic-outside.txt',
						'name' => null,
					),
				),
				'embeds'      => array(
					array(
						'cid'  => 'logo',
						'path' => '/srv/synthetic/logo.png',
					),
				),
				'context'     => 'cron',
			)
		);

		$data = $this->data( "/wml/v2/logs/{$email}" );
		$this->assertSame( 'Hello <b>World</b>', $data['subject'] );
		$this->assertSame( '<p onclick="x()">Body</p><script>alert(1)</script>', $data['message'], 'Stored raw; only the sandboxed preview renders it.' );
		$this->assertSame( array( 'Ann <ann@example.test>', ' bob@example.test' ), $data['recipients'] );
		$this->assertSame( array( 'From: Site <site@example.test>', 'X-Custom: 1' ), $data['headers'] );
		$this->assertSame(
			array(
				array(
					'name'            => 'Report.pdf',
					'reference'       => '/' . $inside,
					'exists'          => true,
					'outside_uploads' => false,
				),
				array(
					'name'            => 'synthetic-outside.txt',
					'reference'       => null,
					'exists'          => false,
					'outside_uploads' => true,
				),
			),
			$data['attachments']
		);
		$this->assertSame(
			array(
				array(
					'cid'  => 'logo',
					'name' => 'logo.png',
				),
			),
			$data['embeds']
		);
		$this->assertSame( 2, $data['attachment_count'] );
		$this->assertSame( 1, $data['embed_count'] );
		$this->assertSame( 'cron', $data['context'] );
		$this->assertSame(
			array(
				'type'       => 'plugin',
				'slug'       => 'synthetic-plugin',
				'confidence' => 'medium',
			),
			$data['source']
		);
		$this->assertSame( '2026-12-19 12:00:00', $data['date_gmt'] );
		$this->assertSame( get_date_from_gmt( '2026-12-19 12:00:00', 'Y-m-d H:i:s' ), $data['date'] );

		$json = (string) wp_json_encode( $data );
		$this->assertStringNotContainsString( $root, $json );
		$this->assertStringNotContainsString( '/etc/', $json );
		$this->assertStringNotContainsString( '/srv/', $json );
	}

	/**
	 * F3 (round 0): names, references and embeds never carry a directory,
	 * whatever was stored; stored bytes are unchanged.
	 */
	public function test_no_path_in_attachment_metadata(): void {
		global $wpdb;
		$email  = $this->insert_email(
			array(
				'attachments' => array(
					array(
						'path' => '/srv/synthetic/a.pdf',
						'name' => '/var/synthetic-secret/dir/override.pdf',
					),
					array(
						'path' => 'C:\\Synthetic\\Users\\b.pdf',
						'name' => 'D:\\Synthetic\\name.pdf',
					),
					array(
						'path' => '/srv/synthetic/c.pdf',
						'name' => "dir/ctl\x01name.pdf",
					),
				),
				'embeds'      => array(
					array(
						'cid'  => 'x',
						'path' => 'C:\\Synthetic\\logo.png',
					),
				),
			)
		);
		$copy   = $this->insert_email(
			array(
				'origin'      => 'migrated',
				'legacy_id'   => 999999,
				'legacy_key'  => str_repeat( '0', 64 ),
				'request_id'  => '',
				'call_no'     => 0,
				'attachments' => array(
					array( 'ref' => '/../../synthetic/escape.pdf' ),
					array( 'ref' => 'C:\\Synthetic\\win.pdf' ),
					array( 'ref' => '/2026/12/fine.pdf' ),
				),
			)
		);
		$old    = $this->insert_legacy( array( 'attachments_file' => '/var/synthetic-secret/x.pdf/../y.pdf,relative/z.pdf,/2025/01/ok.pdf' ) );
		$before = $wpdb->get_var( $wpdb->prepare( 'SELECT attachments FROM %i WHERE email_id = %d', $wpdb->prefix . 'wml_emails', $email ) );

		$detail = $this->data( "/wml/v2/logs/{$email}" );
		$this->assertSame( array( 'override.pdf', 'name.pdf', 'ctlname.pdf' ), array_column( $detail['attachments'], 'name' ) );
		$this->assertSame( array( null, null, null ), array_column( $detail['attachments'], 'reference' ) );
		$this->assertSame( array( true, true, true ), array_column( $detail['attachments'], 'outside_uploads' ) );
		$this->assertSame( 'logo.png', $detail['embeds'][0]['name'] );

		$copied = $this->data( "/wml/v2/logs/{$copy}" );
		$this->assertSame( array( 'escape.pdf', 'win.pdf', 'fine.pdf' ), array_column( $copied['attachments'], 'name' ) );
		$this->assertSame( array( null, null, '/2026/12/fine.pdf' ), array_column( $copied['attachments'], 'reference' ) );

		$legacy = $this->data( "/wml/v2/old-log/{$old}" );
		$this->assertSame( array( 'y.pdf', 'z.pdf', 'ok.pdf' ), array_column( $legacy['attachments'], 'name' ) );
		$this->assertSame( array( null, null, '/2025/01/ok.pdf' ), array_column( $legacy['attachments'], 'reference' ) );

		$json = (string) wp_json_encode( array( $detail, $copied, $legacy ) );
		foreach ( array( '/srv/', '/var/', 'synthetic-secret', 'Synthetic', 'C:', 'D:', '..', 'relative/' ) as $fragment ) {
			$this->assertStringNotContainsString( $fragment, $json, $fragment );
		}
		$this->assertSame( $before, $wpdb->get_var( $wpdb->prepare( 'SELECT attachments FROM %i WHERE email_id = %d', $wpdb->prefix . 'wml_emails', $email ) ), 'Stored bytes are unchanged.' );
	}

	/**
	 * The old-row detail view is read-only and keeps the stored text.
	 */
	public function test_old_entry_detail(): void {
		$file = $this->upload_file( '2025/01/old.pdf' );
		$id   = $this->insert_legacy(
			array(
				'to_email'         => 'a@example.test, b@example.test',
				'headers'          => "From: Old <old@example.test>\r\nCc: c@example.test",
				'attachments'      => 'true',
				'attachments_file' => '/' . $file . ',/2025/01/gone.pdf',
				'sent_date'        => '2025-01-05 08:30:00',
				'captured_gmt'     => '2025-01-05 07:30:00',
			)
		);

		$data = $this->data( "/wml/v2/old-log/{$id}" );
		$this->assertSame( 'old', $data['type'] );
		$this->assertTrue( $data['read_only'] );
		$this->assertSame( array( 'a@example.test', 'b@example.test' ), $data['recipients'] );
		$this->assertSame( '<p>Old body</p>', $data['message'] );
		$this->assertSame( array( 'From: Old <old@example.test>', 'Cc: c@example.test' ), $data['headers'] );
		$this->assertSame( array( true, false ), array_column( $data['attachments'], 'exists' ) );
		$this->assertSame( array( 'old.pdf', 'gone.pdf' ), array_column( $data['attachments'], 'name' ) );
		$this->assertSame( '2025-01-05 08:30:00', $data['date'] );
		$this->assertSame( '2025-01-05 07:30:00', $data['date_gmt'] );

		$this->assertSame( 404, $this->get( '/wml/v2/old-log/' . ( $id + 1000 ) )->get_status() );
	}

	/**
	 * An old row whose captured_gmt is unreadable falls back to its sent_date.
	 */
	public function test_old_row_time_falls_back_to_sent_date(): void {
		$id = $this->insert_legacy(
			array(
				'sent_date'    => '2025-02-01 10:00:00',
				'captured_gmt' => 'not a date',
			)
		);
		$this->assertSame( get_gmt_from_date( '2025-02-01 10:00:00' ), $this->data( "/wml/v2/old-log/{$id}" )['date_gmt'] );

		$broken = $this->insert_legacy(
			array(
				'sent_date'    => 'garbage',
				'captured_gmt' => '',
			)
		);
		$this->assertNull( $this->data( "/wml/v2/old-log/{$broken}" )['date_gmt'] );
	}

	/**
	 * Delete removes one new email; unknown IDs, old IDs and repeats get 404, and the old table never changes.
	 */
	public function test_delete(): void {
		$old    = $this->insert_legacy();
		$email  = $this->insert_email();
		$before = $this->legacy_rows();

		$response = $this->delete( "/wml/v2/logs/{$email}" );
		$this->assertSame(
			array(
				'deleted' => true,
				'id'      => $email,
			),
			$response->get_data()
		);
		$this->assert_error( $this->delete( "/wml/v2/logs/{$email}" ), 'wml_not_found', 404 );
		$this->assert_error( $this->get( "/wml/v2/logs/{$email}" ), 'wml_not_found', 404 );
		if ( $old !== $email ) {
			$this->assert_error( $this->delete( "/wml/v2/logs/{$old}" ), 'wml_not_found', 404 );
		}
		$this->assertSame( 404, rest_do_request( new \WP_REST_Request( 'DELETE', "/wml/v2/old-log/{$old}" ) )->get_status(), 'Old rows have no delete route.' );
		$this->assertSame( $before, $this->legacy_rows() );
	}

	/**
	 * Invalid list parameters are refused with 400.
	 */
	public function test_invalid_parameters(): void {
		$invalid = array(
			array( 'per_page' => 101 ),
			array( 'per_page' => 0 ),
			array( 'page' => 0 ),
			array( 'start_date' => '2026-02-30' ),
			array( 'end_date' => '19-12-2026' ),
			array( 'request' => 'not-a-request-id' ),
			array( 'relation' => 'XOR' ),
			array(
				'filter' => array(
					array(
						'key'      => 'headers',
						'operator' => 'LIKE',
						'value'    => 'x',
					),
				),
			),
			array(
				'filter' => array(
					array(
						'key'      => 'subject',
						'operator' => 'REGEXP',
						'value'    => 'x',
					),
				),
			),
		);
		foreach ( $invalid as $params ) {
			$this->assertSame( 400, $this->get( '/wml/v2/logs', $params )->get_status(), (string) wp_json_encode( $params ) );
		}
		$this->assertSame( 400, $this->get( '/wml/v2/logs/0' )->get_status() );
	}

	/**
	 * The failures route also returns the counts of emails that could not be logged (D31).
	 */
	public function test_failures_route_includes_omissions(): void {
		$this->assertEquals( new \stdClass(), $this->data( '/wml/v2/failures' )['omissions'] );

		( new OptionOmissionRecorder() )->record( 'insert_failed', 1766138400 );
		( new OptionOmissionRecorder() )->record( 'insert_failed', 1766138460 );
		$omissions = (array) $this->data( '/wml/v2/failures' )['omissions'];
		$this->assertSame(
			array(
				'insert_failed' => array(
					'count'         => 2,
					'last_date_gmt' => gmdate( 'Y-m-d H:i:s', 1766138460 ),
				),
			),
			$omissions
		);
	}

	/**
	 * Emails with damaged JSON are listed, flagged as not intact.
	 */
	public function test_damaged_rows_are_listed(): void {
		$email = $this->insert_email( array( 'recipients' => '{"0":"x@example.test"}' ) );
		$items = $this->data( '/wml/v2/logs' )['items'];
		$this->assertSame( $email, $items[0]['id'] );
		$this->assertFalse( $items[0]['intact'] );
		$this->assertSame( array(), $items[0]['recipients'] );
	}
}

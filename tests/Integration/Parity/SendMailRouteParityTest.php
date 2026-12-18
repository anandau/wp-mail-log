<?php
/**
 * Parity: POST wml/v1/wml_logs/send_mail (resend and forward).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

/**
 * Pins resend and forward through the fake transport. No mail is sent.
 *
 * Accepted multipart uploads are not characterized: the route moves them with
 * move_uploaded_file(), which only accepts real HTTP uploads. The extension
 * check that runs before the move is pinned (test_upload_with_disallowed_type).
 * Upload handling is replaced under D27.
 *
 * @coversNothing
 * @group parity
 * @group parity-1b
 */
final class SendMailRouteParityTest extends ParityTestCase {

	private const ROUTE = '/wml/v1/wml_logs/send_mail';

	/**
	 * Boots routes and capture for every test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->boot_rest();
		$this->runtime->boot_capture();
	}

	/**
	 * Uploads directory with a trailing slash.
	 */
	private static function uploads(): string {
		return trailingslashit( wp_get_upload_dir()['basedir'] );
	}

	/**
	 * Mixed error responses: plain strings with 200, and WP_Errors.
	 */
	public function test_error_responses(): void {
		$id = $this->insert_row();

		$invalid = $this->post_form( self::ROUTE, array( 'id' => '0' ) );
		$this->assertSame( 200, $invalid->get_status() );
		$this->assertSame( 'Invalid ID', $invalid->get_data() );

		$this->assert_error(
			$this->post_form(
				self::ROUTE,
				array(
					'id'       => '999999',
					'to_email' => 'r@example.test',
				)
			),
			'not_found',
			404
		);
		$this->assert_error(
			$this->post_form(
				self::ROUTE,
				array(
					'id'       => (string) $id,
					'type'     => 'bounce',
					'to_email' => 'r@example.test',
				)
			),
			'invalid_type',
			400
		);
		$this->assert_error(
			$this->post_form(
				self::ROUTE,
				array(
					'id'       => (string) $id,
					'to_email' => 'not-an-email',
				)
			),
			'invalid_email',
			400
		);
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Resend: stored subject and body, request headers, all stored attachments;
	 * returns the wp_mail() boolean and logs the new attempt.
	 */
	public function test_resend(): void {
		$this->upload_file( '2026/01/a.pdf' );
		$id = $this->insert_row(
			array(
				'subject'          => 'Original subject',
				'message'          => '<p>Original</p>',
				'headers'          => "Content-Type: text/html\r\nCc: stored@example.test",
				'attachments'      => 'true',
				'attachments_file' => '/2026/01/a.pdf',
			)
		);

		$response = $this->post_form(
			self::ROUTE,
			array(
				'id'       => (string) $id,
				'type'     => 'resend',
				'to_email' => 'again@example.test',
				'headers'  => 'X-Resent: 1',
			)
		);

		$this->assertTrue( $response->get_data() );
		$this->assertCount( 1, $this->sent );
		$sent = $this->sent[0];
		$this->assertSame( 'again@example.test', $sent['to'] );
		$this->assertSame( 'Original subject', $sent['subject'] );
		$this->assertSame( '<p>Original</p>', $sent['message'] );
		$this->assertSame( 'X-Resent: 1', $sent['headers'] );
		$this->assertSame( array( self::uploads() . '2026/01/a.pdf' ), $sent['attachments'] );
		$this->assertCount( 2, $this->rows(), 'The resend is logged as a new entry.' );
	}

	/**
	 * Forward: stored headers (default text/html) and only the requested attachments.
	 */
	public function test_forward(): void {
		$this->upload_file( '2026/01/a.pdf' );
		$this->upload_file( '2026/01/b.pdf' );
		$plain  = $this->insert_row(
			array(
				'attachments'      => 'true',
				'attachments_file' => '/2026/01/a.pdf,/2026/01/b.pdf',
			)
		);
		$custom = $this->insert_row( array( 'headers' => 'Content-Type: text/plain' ) );

		$this->post_form(
			self::ROUTE,
			array(
				'id'                => (string) $plain,
				'type'              => 'forward',
				'to_email'          => 'fwd@example.test',
				'includeAttachment' => (string) wp_json_encode( array( '2026/01/b.pdf' => true ) ),
			)
		);
		$this->post_form(
			self::ROUTE,
			array(
				'id'       => (string) $custom,
				'type'     => 'forward',
				'to_email' => 'fwd@example.test',
			)
		);

		$this->assertSame( 'Content-Type: text/html', $this->sent[0]['headers'] );
		$this->assertSame( array( self::uploads() . '2026/01/b.pdf' ), $this->sent[0]['attachments'] );
		$this->assertSame( 'Content-Type: text/plain', $this->sent[1]['headers'] );
		$this->assertSame( array(), $this->sent[1]['attachments'] );
	}

	/**
	 * Paths outside uploads are refused for includeAttachment.
	 */
	public function test_forward_refuses_paths_outside_uploads(): void {
		$id = $this->insert_row();

		$response = $this->post_form(
			self::ROUTE,
			array(
				'id'                => (string) $id,
				'type'              => 'forward',
				'to_email'          => 'fwd@example.test',
				'includeAttachment' => (string) wp_json_encode( array( '../index.php' => true ) ),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'File not found', $response->get_data() );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Uploads with a disallowed extension are refused before any move or send.
	 */
	public function test_upload_with_disallowed_type(): void {
		$id = $this->insert_row();

		$response = $this->post_form(
			self::ROUTE,
			array(
				'id'       => (string) $id,
				'type'     => 'forward',
				'to_email' => 'fwd@example.test',
			),
			array(
				'file' => array(
					'name'     => 'payload.php',
					'type'     => 'application/x-php',
					'tmp_name' => '/nonexistent/upload',
					'error'    => 0,
					'size'     => 9,
				),
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'File type not allowed', $response->get_data() );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * The route returns the wp_mail() result itself, including false.
	 */
	public function test_returns_false_when_sending_fails(): void {
		$id                     = $this->insert_row();
		$this->transport_result = false;

		$response = $this->post_form(
			self::ROUTE,
			array(
				'id'       => (string) $id,
				'type'     => 'resend',
				'to_email' => 'again@example.test',
			)
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data() );
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * Defect: any file inside uploads can be attached, even if it does not belong to the record.
	 *
	 * @group parity-change-d27
	 */
	public function test_forward_attaches_unrelated_upload(): void {
		$this->upload_file( '2026/01/unrelated.pdf' );
		$id = $this->insert_row();

		$this->post_form(
			self::ROUTE,
			array(
				'id'                => (string) $id,
				'type'              => 'forward',
				'to_email'          => 'fwd@example.test',
				'includeAttachment' => (string) wp_json_encode( array( '2026/01/unrelated.pdf' => true ) ),
			)
		);

		$this->assertSame( array( self::uploads() . '2026/01/unrelated.pdf' ), $this->sent[0]['attachments'] );
	}

	/**
	 * Defect: forward reuses stored routing headers, so unconfirmed Cc/Bcc recipients receive it.
	 *
	 * @group parity-change-d27
	 */
	public function test_forward_keeps_stored_routing_headers(): void {
		$id = $this->insert_row( array( 'headers' => "Cc: stored@example.test\r\nBcc: hidden@example.test" ) );

		$this->post_form(
			self::ROUTE,
			array(
				'id'       => (string) $id,
				'type'     => 'forward',
				'to_email' => 'fwd@example.test',
			)
		);

		$this->assertSame( "Cc: stored@example.test\r\nBcc: hidden@example.test", $this->sent[0]['headers'] );
	}

	/**
	 * Defect: resend attaches stored paths without a containment check.
	 *
	 * @group parity-change-d27
	 */
	public function test_resend_attaches_stored_traversal_path(): void {
		$id = $this->insert_row(
			array(
				'attachments'      => 'true',
				'attachments_file' => '/../index.php',
			)
		);

		$this->post_form(
			self::ROUTE,
			array(
				'id'       => (string) $id,
				'type'     => 'resend',
				'to_email' => 'again@example.test',
			)
		);

		$this->assertSame( array( self::uploads() . '../index.php' ), $this->sent[0]['attachments'] );
	}

	/**
	 * Only manage_options may send.
	 */
	public function test_requires_manage_options(): void {
		$id = $this->insert_row();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assert_error(
			$this->post_form(
				self::ROUTE,
				array(
					'id'       => (string) $id,
					'to_email' => 'r@example.test',
				)
			),
			'rest_forbidden',
			401
		);
		$this->assertSame( array(), $this->sent );
	}
}

<?php
/**
 * The wml/v2 resend and forward routes (checkpoint 1E-2).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WPMailLog\Domain\Capture\Omission;

/**
 * Resend goes only to the email's own recipients that were confirmed; forward
 * goes to one typed address with only the email's own attachments. Both drop
 * stored To, Cc and Bcc lines, refuse incomplete records (D27, D34) and do not
 * exist for old-log entries (D35 B). The fake transport records what would be
 * sent; no mail leaves the test.
 *
 * @covers \WPVibes\WPMailLog\Application\Replay\ReplayService
 * @covers \WPVibes\WPMailLog\Rest\V2\LogRoutes
 * @group candidate
 */
final class V2ReplayTest extends V2TestCase {

	/**
	 * Dispatches a POST with a JSON body.
	 *
	 * @param string               $route Route.
	 * @param array<string, mixed> $body  Body.
	 */
	private function post( string $route, array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_do_request( $request );
	}

	/**
	 * Asserts an error response.
	 *
	 * @param WP_REST_Response $response Response.
	 * @param int              $status   Expected status.
	 * @param string           $code     Expected code.
	 */
	private function assert_refused( WP_REST_Response $response, int $status, string $code ): void {
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertSame( $code, $data['code'] );
		$this->assertSame( array(), $this->sent, 'Nothing is sent.' );
	}

	/**
	 * An email with two recipients, routing headers and one attachment in uploads.
	 *
	 * @return array{id: int, ref: string}
	 */
	private function email_with_attachment(): array {
		$ref = $this->upload_file( 'wml-replay/report.pdf' );
		$id  = $this->insert_email(
			array(
				'recipients'  => array( 'Alice Example <alice@example.test>', 'bob@example.test' ),
				'subject'     => 'Monthly report',
				'message'     => '<p>Report</p>',
				'headers'     => array( 'Content-Type: text/html', 'Cc: carol@example.test', 'Bcc: hidden@example.test', 'Reply-To: desk@example.test' ),
				'attachments' => array(
					array(
						'path' => trailingslashit( wp_get_upload_dir()['basedir'] ) . $ref,
						'name' => 'Report.pdf',
					),
				),
			)
		);

		return array(
			'id'  => $id,
			'ref' => $ref,
		);
	}

	/**
	 * The first attachment reference as the detail route gives it to the admin.
	 *
	 * @param int $id Email ID.
	 */
	private function reference( int $id ): string {
		$attachments = $this->data( "/wml/v2/logs/{$id}" )['attachments'];
		$this->assertIsArray( $attachments );
		$this->assertIsString( $attachments[0]['reference'] ?? null );

		return $attachments[0]['reference'];
	}

	/**
	 * Resend goes to the confirmed recipients only, without stored routing headers, with every attachment.
	 */
	public function test_resend_to_confirmed_recipients(): void {
		$email    = $this->email_with_attachment();
		$response = $this->post( "/wml/v2/logs/{$email['id']}/resend", array( 'recipients' => array( 'Alice Example <alice@example.test>' ) ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame(
			array(
				'type' => 'resend',
				'sent' => true,
			),
			$response->get_data()
		);
		$this->assertCount( 1, $this->sent );
		$sent = $this->sent[0];
		$this->assertSame( array( 'Alice Example <alice@example.test>' ), $sent['to'] );
		$this->assertSame( 'Monthly report', $sent['subject'] );
		$this->assertSame( '<p>Report</p>', $sent['message'] );
		$this->assertSame( "Content-Type: text/html\r\nReply-To: desk@example.test", $sent['headers'] );
		$this->assertSame( array( 'Report.pdf' ), array_keys( $sent['attachments'] ) );
	}

	/**
	 * Resend refuses any address that is not one of the email's own recipients, and an empty confirmation.
	 */
	public function test_resend_refuses_other_recipients(): void {
		$email = $this->email_with_attachment();
		foreach ( array( array( 'eve@example.test' ), array( 'bob@example.test', 'eve@example.test' ), array( 'alice@example.test' ), array( 'carol@example.test' ) ) as $recipients ) {
			$this->assert_refused( $this->post( "/wml/v2/logs/{$email['id']}/resend", array( 'recipients' => $recipients ) ), 400, 'wml_unknown_recipient' );
		}
		$this->assert_refused( $this->post( "/wml/v2/logs/{$email['id']}/resend", array( 'recipients' => array() ) ), 400, 'wml_no_recipients' );
		$this->assert_refused( $this->post( "/wml/v2/logs/{$email['id']}/resend", array() ), 400, 'rest_missing_callback_param' );
	}

	/**
	 * Forward goes to one valid typed address with only the chosen attachments.
	 */
	public function test_forward_to_one_address(): void {
		$email = $this->email_with_attachment();

		$response = $this->post( "/wml/v2/logs/{$email['id']}/forward", array( 'to' => 'dave@example.test' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'dave@example.test' ), $this->sent[0]['to'] );
		$this->assertSame( array(), $this->sent[0]['attachments'], 'No attachment unless chosen.' );
		$this->assertStringNotContainsString( 'carol@', $this->sent[0]['headers'] );

		$response = $this->post(
			"/wml/v2/logs/{$email['id']}/forward",
			array(
				'to'          => 'dave@example.test',
				'attachments' => array( $this->reference( $email['id'] ) ),
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'Report.pdf' ), array_keys( $this->sent[1]['attachments'] ) );
	}

	/**
	 * Forward refuses invalid or several addresses and attachments that are not the email's own.
	 */
	public function test_forward_refusals(): void {
		$email = $this->email_with_attachment();
		$other = $this->upload_file( 'wml-replay/other.pdf' );
		foreach ( array( 'not-an-email', 'dave@example.test, eve@example.test', 'Dave <dave@example.test>', '' ) as $to ) {
			$this->assert_refused( $this->post( "/wml/v2/logs/{$email['id']}/forward", array( 'to' => $to ) ), 400, 'invalid_email' );
		}
		$this->assert_refused(
			$this->post(
				"/wml/v2/logs/{$email['id']}/forward",
				array(
					'to'          => 'dave@example.test',
					'attachments' => array( $other ),
				)
			),
			400,
			'wml_unknown_attachment'
		);
		$this->assert_refused(
			$this->post(
				"/wml/v2/logs/{$email['id']}/forward",
				array(
					'to'          => 'dave@example.test',
					'attachments' => array( '../../wp-config.php' ),
				)
			),
			400,
			'wml_unknown_attachment'
		);
	}

	/**
	 * Incomplete records are refused for both: embeds, an undecodable column, a missing attachment.
	 */
	public function test_incomplete_records_are_refused(): void {
		$embedded = $this->insert_email(
			array(
				'embeds' => array(
					array(
						'cid'  => 'logo',
						'path' => '/tmp/logo.png',
					),
				),
			)
		);
		$broken   = $this->insert_email( array( 'headers' => 'not json' ) );
		$missing  = $this->insert_email(
			array(
				'attachments' => array(
					array(
						'path' => trailingslashit( wp_get_upload_dir()['basedir'] ) . 'wml-replay/gone.pdf',
						'name' => null,
					),
				),
			)
		);
		foreach ( array( $embedded, $broken, $missing ) as $id ) {
			$this->assert_refused( $this->post( "/wml/v2/logs/{$id}/resend", array( 'recipients' => array( 'to@example.test' ) ) ), 409, 'wml_replay_incomplete' );
			$this->assert_refused( $this->post( "/wml/v2/logs/{$id}/forward", array( 'to' => 'dave@example.test' ) ), 409, 'wml_replay_incomplete' );
		}
	}

	/**
	 * A failed send is reported, not hidden.
	 */
	public function test_failed_send_is_reported(): void {
		$this->transport_result = false;
		$id                     = $this->insert_email();
		$response               = $this->post( "/wml/v2/logs/{$id}/resend", array( 'recipients' => array( 'to@example.test' ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'type' => 'resend',
				'sent' => false,
			),
			$response->get_data()
		);
	}

	/**
	 * The response states only the wp_mail() result. Capture may fail without
	 * stopping the mail, so a replay never promises a new log entry (PR #25
	 * round 0, F1): here the copy is sent (or refused by the transport) while
	 * its insert fails, and nothing new is stored.
	 *
	 * @dataProvider transport_results
	 *
	 * @param bool $result What the fake transport reports.
	 */
	public function test_replay_does_not_depend_on_its_copy_being_logged( bool $result ): void {
		$id = $this->insert_email();
		$this->runtime->boot_capture();
		$this->transport_result = $result;
		$table                  = $this->runtime->table();
		$break                  = static fn( string $query ): string => str_starts_with( $query, 'INSERT INTO `' . $table . '`' ) ? 'INSERT INTO `wml_missing_table` VALUES (1)' : $query;
		add_filter( 'query', $break );
		try {
			$response = $this->post( "/wml/v2/logs/{$id}/resend", array( 'recipients' => array( 'to@example.test' ) ) );
		} finally {
			remove_filter( 'query', $break );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'type' => 'resend',
				'sent' => $result,
			),
			$response->get_data()
		);
		$this->assertCount( 1, $this->sent, 'The copy reached the transport.' );
		$this->assertCount( 1, $this->stored(), 'No new log entry.' );
		$this->assertSame( array( Omission::INSERT_FAILED => 1 ), $this->omission_counts() );
	}

	/**
	 * Both transport results.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function transport_results(): array {
		return array(
			'sent'    => array( true ),
			'refused' => array( false ),
		);
	}

	/**
	 * Unknown IDs, old-log entries and other users get nothing sent.
	 */
	public function test_not_found_old_log_and_permissions(): void {
		$this->assert_refused( $this->post( '/wml/v2/logs/999999/resend', array( 'recipients' => array( 'to@example.test' ) ) ), 404, 'wml_not_found' );
		$old = $this->insert_legacy();
		$this->assert_refused( $this->post( "/wml/v2/old-log/{$old}/resend", array( 'recipients' => array( 'to@example.test' ) ) ), 404, 'rest_no_route' );
		$this->assert_refused( $this->post( "/wml/v2/old-log/{$old}/forward", array( 'to' => 'dave@example.test' ) ), 404, 'rest_no_route' );

		$id = $this->insert_email();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assert_refused( $this->post( "/wml/v2/logs/{$id}/resend", array( 'recipients' => array( 'to@example.test' ) ) ), 403, 'rest_forbidden' );
		$this->assert_refused( $this->post( "/wml/v2/logs/{$id}/forward", array( 'to' => 'dave@example.test' ) ), 403, 'rest_forbidden' );
	}
}

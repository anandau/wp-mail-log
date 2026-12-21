<?php
/**
 * The wml/v2 test email route (Phase 2, 2B, D57).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WPMailLog\Application\Diagnostics\TestEmailService;

/**
 * `POST wml/v2/test-email` (Phase 2, 2B, D57 A).
 *
 * The fake transport stands in for the site's mail setup: nothing leaves the
 * test site.
 */
final class Phase2TestEmailTest extends V2TestCase {

	/**
	 * Clears the administrator's rate limit and boots capture.
	 */
	public function set_up(): void {
		parent::set_up();
		delete_transient( 'wml_test_email_' . self::$admin_id );
		$this->runtime->boot_capture();
	}

	/**
	 * POSTs the test email form.
	 *
	 * @param array<string, mixed> $body Form fields.
	 */
	private function send( array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wml/v2/test-email' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_do_request( $request );
	}

	/**
	 * The 200 response's data.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array<string, mixed>
	 */
	private function result( WP_REST_Response $response ): array {
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertIsArray( $data );

		return $data;
	}

	/**
	 * The default subject and message go through wp_mail(); the copy is logged as `test`.
	 */
	public function test_sends_through_wp_mail_and_logs_it_as_a_test(): void {
		$data = $this->result( $this->send( array( 'to' => 'admin@example.test' ) ) );

		$this->assertTrue( $data['sent'] );
		$this->assertNull( $data['error'] );
		$this->assertCount( 1, $this->sent, 'One email reached the transport.' );
		$this->assertSame( 'admin@example.test', $this->sent[0]['to'] );
		$this->assertSame( 'Test email from WP Mail Log', $this->sent[0]['subject'] );
		$this->assertStringContainsString( 'This is a test email sent by WP Mail Log', $this->sent[0]['message'] );

		$stored = $this->stored();
		$this->assertCount( 1, $stored );
		$this->assertSame( 'test', $stored[0]['origin'] );
		$this->assertSame( (int) $stored[0]['email_id'], $data['email_id'] );

		$items = $this->data( '/wml/v2/logs' )['items'];
		$this->assertSame( 'test', $items[0]['origin'] );
	}

	/**
	 * The given subject and message are sanitized and sent as plain text.
	 */
	public function test_uses_the_given_subject_and_plain_text_message(): void {
		$this->result(
			$this->send(
				array(
					'to'      => 'admin@example.test',
					'subject' => 'Checking <b>mail</b>',
					'message' => "Line one\nLine <b>two</b>",
				)
			)
		);

		$this->assertSame( 'Checking mail', $this->sent[0]['subject'] );
		$this->assertSame( "Line one\nLine two", $this->sent[0]['message'] );
		$this->assertContains( 'Content-Type: text/plain; charset=UTF-8', (array) $this->sent[0]['headers'] );
	}

	/**
	 * The first wp_mail_failed error is reported without markup.
	 */
	public function test_reports_the_failure_wordpress_reported(): void {
		$this->transport_result = false;
		$fail                   = static function ( $short_circuit ) {
			do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'SMTP Error: Could not connect to <b>SMTP host</b>.' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

			return $short_circuit;
		};
		add_filter( 'pre_wp_mail', $fail, 9 );
		try {
			$data = $this->result( $this->send( array( 'to' => 'admin@example.test' ) ) );
		} finally {
			remove_filter( 'pre_wp_mail', $fail, 9 );
		}

		$this->assertFalse( $data['sent'] );
		$this->assertSame(
			array(
				'code'    => 'wp_mail_failed',
				'message' => 'SMTP Error: Could not connect to SMTP host.',
			),
			$data['error']
		);
		$this->assertSame( 'test', $this->stored()[0]['origin'], 'A failed test is still logged.' );
	}

	/**
	 * A false wp_mail() result without an error says so.
	 */
	public function test_not_sent_without_a_reason(): void {
		$this->transport_result = false;
		$data                   = $this->result( $this->send( array( 'to' => 'admin@example.test' ) ) );

		$this->assertFalse( $data['sent'] );
		$this->assertSame( 'not_sent', $data['error']['code'] );
	}

	/**
	 * Only the email to the test recipient is marked.
	 */
	public function test_an_email_another_plugin_sends_during_the_test_is_not_marked(): void {
		$nested = static function ( array $atts ): array {
			static $done = false;
			if ( ! $done ) {
				$done = true;
				wp_mail( 'other@example.test', 'Sent by another plugin', 'Body' );
			}

			return $atts;
		};
		add_filter( 'wp_mail', $nested, 5 );
		try {
			$data = $this->result( $this->send( array( 'to' => 'admin@example.test' ) ) );
		} finally {
			remove_filter( 'wp_mail', $nested, 5 );
		}

		$origins = array_column( $this->stored(), 'origin', 'subject' );
		$this->assertSame(
			array(
				'Sent by another plugin'      => 'captured',
				'Test email from WP Mail Log' => 'test',
			),
			$origins
		);
		$test = array_values( array_filter( $this->stored(), static fn( array $row ): bool => 'test' === $row['origin'] ) );
		$this->assertSame( (int) $test[0]['email_id'], $data['email_id'] );
	}

	/**
	 * The tag is one-shot.
	 */
	public function test_later_emails_are_not_marked(): void {
		$this->result( $this->send( array( 'to' => 'admin@example.test' ) ) );
		wp_mail( 'admin@example.test', 'Ordinary', 'Body' );

		$this->assertSame( array( 'test', 'captured' ), array_column( $this->stored(), 'origin' ) );
	}

	/**
	 * Invalid addresses and over-long fields are refused before sending.
	 */
	public function test_refuses_invalid_input_without_sending(): void {
		foreach ( array( '', 'not an address', 'a@example.test, b@example.test' ) as $to ) {
			$response = $this->send( array( 'to' => $to ) );
			$this->assertSame( 400, $response->get_status(), $to );
			$this->assertSame( 'invalid_email', $response->get_data()['code'] );
		}
		$response = $this->send(
			array(
				'to'      => 'admin@example.test',
				'subject' => str_repeat( 'a', TestEmailService::MAX_SUBJECT + 1 ),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'too_long', $response->get_data()['code'] );
		$this->assertSame( array(), $this->sent );
		$this->assertSame( array(), $this->stored() );
	}

	/**
	 * The sixth test within a minute is refused.
	 */
	public function test_at_most_five_a_minute_per_administrator(): void {
		for ( $i = 0; $i < TestEmailService::LIMIT; $i++ ) {
			$this->result( $this->send( array( 'to' => 'admin@example.test' ) ) );
		}
		$response = $this->send( array( 'to' => 'admin@example.test' ) );

		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( TestEmailService::RATE_LIMITED, $response->get_data()['code'] );
		$this->assertCount( TestEmailService::LIMIT, $this->sent );
	}

	/**
	 * Editors are refused.
	 */
	public function test_only_administrators(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$response = $this->send( array( 'to' => 'admin@example.test' ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( array(), $this->sent );
	}
}

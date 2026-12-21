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
use WPVibes\WPMailLog\Infrastructure\WordPress\MigrationLock;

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
	 * Review F1: a nested email to the same recipient, with identical
	 * content, is not marked; only the test's own copy is, and its ID is
	 * the one returned.
	 */
	public function test_a_nested_email_to_the_same_recipient_is_not_marked(): void {
		$nested = static function ( array $atts ): array {
			static $done = false;
			if ( ! $done ) {
				$done = true;
				wp_mail( $atts['to'], $atts['subject'], $atts['message'], $atts['headers'] );
			}

			return $atts;
		};
		add_filter( 'wp_mail', $nested, 5 );
		try {
			$data = $this->result( $this->send( array( 'to' => 'admin@example.test' ) ) );
		} finally {
			remove_filter( 'wp_mail', $nested, 5 );
		}

		$stored = $this->stored();
		$this->assertCount( 2, $stored );
		$this->assertSame( array( $stored[0]['subject'], $stored[0]['message'] ), array( $stored[1]['subject'], $stored[1]['message'] ), 'Identical content.' );
		// The nested email is logged first, inside the test's own call.
		$this->assertSame( array( 'captured', 'test' ), array_column( $stored, 'origin' ) );
		$this->assertSame( (int) $stored[1]['email_id'], $data['email_id'] );
	}

	/**
	 * An email sent from a `wp_mail` filter that runs before every other
	 * one is still nested inside the test's call, so only the test is marked.
	 */
	public function test_an_email_sent_from_the_earliest_filter_is_not_marked(): void {
		$early = static function ( array $atts ): array {
			static $done = false;
			if ( ! $done ) {
				$done = true;
				wp_mail( 'admin@example.test', 'Sent before the tag', 'Body' );
			}

			return $atts;
		};
		add_filter( 'wp_mail', $early, PHP_INT_MIN );
		try {
			$data = $this->result( $this->send( array( 'to' => 'admin@example.test' ) ) );
		} finally {
			remove_filter( 'wp_mail', $early, PHP_INT_MIN );
		}

		$this->assertTrue( $data['sent'] );
		$stored = $this->stored();
		$this->assertSame( array( 'captured', 'test' ), array_column( $stored, 'origin' ) );
		$this->assertSame( (int) $stored[1]['email_id'], $data['email_id'] );
	}

	/**
	 * Review round 1 F1: when the test's own copy was not logged (here its
	 * insert fails), an email to the same recipient sent later in the call,
	 * from `pre_wp_mail`, is not taken for it.
	 */
	public function test_a_later_nested_email_is_not_marked_when_the_test_was_not_logged(): void {
		$break_insert = static function ( string $query ): string {
			return str_starts_with( ltrim( $query ), 'INSERT' ) && str_contains( $query, 'Test email from WP Mail Log' ) ? 'SELECT broken FROM' : $query;
		};
		$later        = static function ( $short_circuit ) {
			static $done = false;
			if ( ! $done ) {
				$done = true;
				wp_mail( 'admin@example.test', 'Sent from pre_wp_mail', 'Body' );
			}

			return $short_circuit;
		};
		add_filter( 'query', $break_insert );
		add_filter( 'pre_wp_mail', $later, 1 );
		try {
			$data = $this->result( $this->send( array( 'to' => 'admin@example.test' ) ) );
		} finally {
			remove_filter( 'query', $break_insert );
			remove_filter( 'pre_wp_mail', $later, 1 );
		}

		$this->assertTrue( $data['sent'] );
		$this->assertNull( $data['email_id'] );
		$this->assertSame( array( 'Sent from pre_wp_mail' => 'captured' ), array_column( $this->stored(), 'origin', 'subject' ) );
	}

	/**
	 * Review round 1 F1: when a filter rewrites the test's recipient, an
	 * email to the original recipient sent later in the call is not taken
	 * for it, and the test is not marked.
	 */
	public function test_a_later_nested_email_is_not_marked_when_the_recipient_was_rewritten(): void {
		$redirect = static function ( array $atts ): array {
			if ( 'Test email from WP Mail Log' === $atts['subject'] ) {
				$atts['to'] = 'staging@example.test';
			}

			return $atts;
		};
		$later    = static function ( $short_circuit ) {
			static $done = false;
			if ( ! $done ) {
				$done = true;
				wp_mail( 'admin@example.test', 'Sent from pre_wp_mail', 'Body' );
			}

			return $short_circuit;
		};
		add_filter( 'wp_mail', $redirect, 10 );
		add_filter( 'pre_wp_mail', $later, 1 );
		try {
			$data = $this->result( $this->send( array( 'to' => 'admin@example.test' ) ) );
		} finally {
			remove_filter( 'wp_mail', $redirect, 10 );
			remove_filter( 'pre_wp_mail', $later, 1 );
		}

		$this->assertTrue( $data['sent'] );
		$this->assertNull( $data['email_id'] );
		$this->assertSame(
			array(
				'Test email from WP Mail Log' => 'captured',
				'Sent from pre_wp_mail'       => 'captured',
			),
			array_column( $this->stored(), 'origin', 'subject' )
		);
	}

	/**
	 * Sends the test through a mock PHPMailer whose send callback
	 * (`action_function`, run outside any WordPress hook) sends an email to
	 * the same recipient once.
	 *
	 * @param callable|null $setup Extra filters for the test's own call; removed after.
	 * @return array<string, mixed> The route's data.
	 */
	private function send_with_transport_callback( ?callable $setup = null ): array {
		remove_filter( 'pre_wp_mail', array( $this, 'fake_transport' ), 10 );
		$GLOBALS['phpmailer'] = new CallbackMailer( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Swaps the test suite's mock mailer, as reset_phpmailer_instance() does.
		$done                 = false;
		// One callback for every send: phpmailer_init runs again for the nested email.
		$send_once = static function () use ( &$done ): void {
			if ( ! $done ) {
				$done = true;
				wp_mail( 'admin@example.test', 'Sent from the transport callback', 'Body' );
			}
		};
		$callback  = static function ( $mailer ) use ( $send_once ): void {
			$mailer->action_function = $send_once;
		};
		add_action( 'phpmailer_init', $callback );
		$cleanup = null === $setup ? null : $setup();
		try {
			return $this->result( $this->send( array( 'to' => 'admin@example.test' ) ) );
		} finally {
			remove_action( 'phpmailer_init', $callback );
			if ( is_callable( $cleanup ) ) {
				$cleanup();
			}
			reset_phpmailer_instance();
		}
	}

	/**
	 * Review round 2 F1: a transport callback's email is not marked when the
	 * test's own insert failed.
	 */
	public function test_a_transport_callback_email_is_not_marked_when_the_test_was_not_logged(): void {
		$data = $this->send_with_transport_callback(
			static function (): callable {
				$break = static fn( string $query ): string => str_starts_with( ltrim( $query ), 'INSERT' ) && str_contains( $query, 'Test email from WP Mail Log' ) ? 'SELECT broken FROM' : $query;
				add_filter( 'query', $break );

				return static fn() => remove_filter( 'query', $break );
			}
		);

		$this->assertTrue( $data['sent'] );
		$this->assertNull( $data['email_id'] );
		$this->assertSame( array( 'Sent from the transport callback' => 'captured' ), array_column( $this->stored(), 'origin', 'subject' ) );
	}

	/**
	 * Review round 2 F1: a transport callback's email is not marked when a
	 * filter rewrote the test's recipient.
	 */
	public function test_a_transport_callback_email_is_not_marked_when_the_recipient_was_rewritten(): void {
		$data = $this->send_with_transport_callback(
			static function (): callable {
				$redirect = static function ( array $atts ): array {
					if ( 'Test email from WP Mail Log' === $atts['subject'] ) {
						$atts['to'] = 'staging@example.test';
					}

					return $atts;
				};
				add_filter( 'wp_mail', $redirect, 10 );

				return static fn() => remove_filter( 'wp_mail', $redirect, 10 );
			}
		);

		$this->assertTrue( $data['sent'] );
		$this->assertNull( $data['email_id'] );
		$this->assertSame(
			array(
				'Test email from WP Mail Log'      => 'captured',
				'Sent from the transport callback' => 'captured',
			),
			array_column( $this->stored(), 'origin', 'subject' )
		);
	}

	/**
	 * Review round 2 F1: with a transport callback, the test itself is still
	 * the one marked.
	 */
	public function test_the_test_is_marked_despite_a_transport_callback_email(): void {
		$data   = $this->send_with_transport_callback();
		$stored = $this->stored();

		$this->assertSame(
			array(
				'Test email from WP Mail Log'      => 'test',
				'Sent from the transport callback' => 'captured',
			),
			array_column( $stored, 'origin', 'subject' )
		);
		$this->assertSame( (int) $stored[0]['email_id'], $data['email_id'] );
	}

	/**
	 * Review round 1 F1: an email to the same recipient sent from a send
	 * result hook after the test is not marked; the test is.
	 */
	public function test_an_email_sent_from_a_result_hook_is_not_marked(): void {
		$this->transport_result = false;
		$after                  = static function (): void {
			static $done = false;
			if ( ! $done ) {
				$done = true;
				wp_mail( 'admin@example.test', 'Sent from wp_mail_failed', 'Body' );
			}
		};
		$fail                   = static function ( $short_circuit ) {
			do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'Synthetic failure' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

			return $short_circuit;
		};
		add_action( 'wp_mail_failed', $after );
		add_filter( 'pre_wp_mail', $fail, 9 );
		try {
			$data = $this->result( $this->send( array( 'to' => 'admin@example.test' ) ) );
		} finally {
			remove_action( 'wp_mail_failed', $after );
			remove_filter( 'pre_wp_mail', $fail, 9 );
		}

		$stored = $this->stored();
		$this->assertSame(
			array(
				'Test email from WP Mail Log' => 'test',
				'Sent from wp_mail_failed'    => 'captured',
			),
			array_column( $stored, 'origin', 'subject' )
		);
		$this->assertSame( (int) $stored[0]['email_id'], $data['email_id'] );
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
	 * Review F2: while another request holds the administrator's
	 * reservation lock, the test is refused and nothing is sent or counted.
	 */
	public function test_refused_while_another_request_reserves(): void {
		global $wpdb;
		$name = ( new MigrationLock( $wpdb, 'tst' . self::$admin_id ) )->name();
		$this->assertIsString( $name );
		$other = new \wpdb( (string) DB_USER, (string) DB_PASSWORD, (string) DB_NAME, (string) DB_HOST );
		$other->suppress_errors( true );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
		try {
			$response = $this->send( array( 'to' => 'admin@example.test' ) );
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$other->close();
		}

		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( TestEmailService::BUSY, $response->get_data()['code'] );
		$this->assertSame( array(), $this->sent );
		$this->assertFalse( get_transient( 'wml_test_email_' . self::$admin_id ) );

		$this->result( $this->send( array( 'to' => 'admin@example.test' ) ) );
		$this->assertCount( 1, $this->sent, 'Once the lock is free the test is sent.' );
	}

	/**
	 * Review F2: when the reservation cannot be saved, nothing is sent.
	 */
	public function test_not_sent_when_the_reservation_cannot_be_saved(): void {
		$key = 'wml_test_email_' . self::$admin_id;
		set_transient( $key, array( time() - 10 ), TestEmailService::WINDOW );
		$keep = static fn( mixed $value, mixed $old ): mixed => $old;
		add_filter( 'pre_update_option__transient_' . $key, $keep, 10, 2 );
		try {
			$response = $this->send( array( 'to' => 'admin@example.test' ) );
		} finally {
			remove_filter( 'pre_update_option__transient_' . $key, $keep, 10 );
		}

		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( TestEmailService::BUSY, $response->get_data()['code'] );
		$this->assertSame( array(), $this->sent );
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

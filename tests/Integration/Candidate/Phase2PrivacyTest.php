<?php
/**
 * Privacy rules for future emails (Phase 2, 2E, D53).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WPMailLog\Domain\Privacy\PrivacyRules;
use WPVibes\WPMailLog\Infrastructure\WordPress\PrivacySkipCounter;
use WPVibes\WPMailLog\Infrastructure\WordPress\SettingsStore;
use WPVibes\WPMailLog\Rest\V1\V1Id;

/**
 * Emails are always sent; rules decide only what the log keeps, for emails
 * sent after they are saved.
 *
 * @group candidate
 */
final class Phase2PrivacyTest extends V2TestCase {

	/**
	 * Starts with default settings and capture on.
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( SettingsStore::OPTION );
		delete_option( PrivacySkipCounter::OPTION );
		$this->runtime->boot_capture();
	}

	/**
	 * Saves the switch and rules through the route.
	 *
	 * @param bool                       $log_content Switch.
	 * @param list<array<string, mixed>> $rules       Rules.
	 */
	private function save( bool $log_content, array $rules ): WP_REST_Response {
		return $this->post_json(
			'/wml/v2/settings/privacy',
			array(
				'log_content' => $log_content,
				'rules'       => $rules,
			)
		);
	}

	/**
	 * Saves and expects success; returns the settings.
	 *
	 * @param bool                       $log_content Switch.
	 * @param list<array<string, mixed>> $rules       Rules.
	 * @return array<string, mixed>
	 */
	private function saved( bool $log_content, array $rules ): array {
		$response = $this->save( $log_content, $rules );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertIsArray( $data );

		return $data;
	}

	/**
	 * A rule.
	 *
	 * @param string $field  Field.
	 * @param string $value  Value.
	 * @param string $action Action.
	 * @return array<string, string>
	 */
	private static function rule( string $field, string $value, string $action ): array {
		return array(
			'field'  => $field,
			'value'  => $value,
			'action' => $action,
		);
	}

	/**
	 * By default every email is logged in full.
	 */
	public function test_defaults_log_everything(): void {
		$data = $this->data( '/wml/v2/settings' );
		$this->assertTrue( $data['log_content'] );
		$this->assertSame( array(), $data['privacy_rules'] );

		$this->assertTrue( wp_mail( 'a@example.test', 'Hello', 'Body', 'X-Synthetic: 1' ) );
		$row = $this->stored()[0];
		$this->assertSame( 'Body', $row['message'] );
		$this->assertSame( '["X-Synthetic: 1"]', $row['headers'] );
	}

	/**
	 * With the switch off, emails are logged without content: recipients,
	 * subject and source stay; message, headers, attachments and embeds do
	 * not. The list and detail say so; resend and forward are refused in v2
	 * and v1. Emails logged before are unchanged.
	 */
	public function test_switch_off_logs_without_content(): void {
		$this->assertTrue( wp_mail( 'before@example.test', 'Before', 'Kept body' ) );
		$this->saved( false, array() );
		$path = wp_upload_dir()['basedir'] . '/wml-privacy.txt';
		file_put_contents( $path, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Synthetic upload.
		try {
			$this->assertTrue( wp_mail( 'a@example.test', 'Secret subject', 'Secret body', 'X-Token: 123', array( $path ) ) );
		} finally {
			wp_delete_file( $path );
		}

		$rows = $this->stored();
		$this->assertSame( 'Kept body', $rows[0]['message'] );
		$row = $rows[1];
		$this->assertSame( '["a@example.test"]', $row['recipients'] );
		$this->assertSame( 'Secret subject', $row['subject'] );
		$this->assertSame( '', $row['message'] );
		foreach ( array( 'headers', 'attachments', 'embeds' ) as $column ) {
			$this->assertSame( PrivacyRules::MARKER, $row[ $column ] );
		}
		$this->assertStringNotContainsString( 'wml-privacy', implode( '', $row ) );

		$id   = (int) $row['email_id'];
		$item = $this->data( '/wml/v2/logs/' . $id );
		$this->assertSame( 'privacy', $item['content_not_logged'] );
		$this->assertFalse( $item['intact'] );
		$this->assertSame( '', $item['message'] );
		$this->assertSame( array(), $item['headers'] );
		$this->assertSame( array(), $item['attachments'] );
		$listed = $this->data( '/wml/v2/logs' )['items'];
		$this->assertIsArray( $listed );
		$this->assertSame( 'privacy', $listed[0]['content_not_logged'] );
		$this->assertNull( $listed[1]['content_not_logged'] );

		$request = new WP_REST_Request( 'POST', "/wml/v2/logs/{$id}/resend" );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'recipients' => array( 'a@example.test' ) ) ) );
		$response = rest_do_request( $request );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wml_replay_incomplete', $response->get_data()['code'] );
		$this->assertStringContainsString( 'privacy rule', $response->get_data()['message'] );

		$v1 = $this->post_form(
			'/wml/v1/wml_logs/send_mail',
			array(
				'id'       => (string) ( $id + V1Id::OFFSET ),
				'type'     => 'forward',
				'to_email' => 'confirmed@example.test',
			)
		);
		$this->assertSame( 409, $v1->get_status() );
		$this->assertCount( 2, $this->stored(), 'Nothing was resent.' );
	}

	/**
	 * "Don't log": the email is still sent, nothing is stored, and the rule's count grows.
	 */
	public function test_dont_log_counts_by_rule(): void {
		$data = $this->saved( true, array( self::rule( 'subject', 'PASSWORD', 'skip' ), self::rule( 'recipient', '@other.test', 'skip' ) ) );
		$this->assertIsArray( $data['privacy_rules'] );
		$first = $data['privacy_rules'][0]['id'];

		$this->assertTrue( wp_mail( 'a@example.test', 'Reset your password', 'Link' ) );
		$this->assertTrue( wp_mail( 'b@example.test', 'Your password changed', 'Done' ) );
		$this->assertTrue( wp_mail( 'c@example.test', 'Hello', 'Kept' ) );

		$rows = $this->stored();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Hello', $rows[0]['subject'] );

		$rules = $this->data( '/wml/v2/settings' )['privacy_rules'];
		$this->assertIsArray( $rules );
		$this->assertSame( $first, $rules[0]['id'] );
		$this->assertSame( 2, $rules[0]['skipped'] );
		$this->assertIsString( $rules[0]['last_skipped'] );
		$this->assertSame( 0, $rules[1]['skipped'] );
		$this->assertNull( $rules[1]['last_skipped'] );
		$this->assertStringNotContainsString( 'password', (string) wp_json_encode( get_option( PrivacySkipCounter::OPTION ) ), 'Counts hold no content.' );
		$this->assertSame( array(), ( new \WPVibes\WPMailLog\Infrastructure\WordPress\OptionOmissionRecorder() )->totals(), 'A rule is not a capture problem.' );

		// Saving the rules again keeps the ID and its count; removing the rule drops the count.
		$kept = $this->saved( true, array( $rules[0], $rules[1] ) );
		$this->assertSame( 2, $kept['privacy_rules'][0]['skipped'] );
		$this->saved( true, array( $rules[1] ) );
		$this->assertArrayNotHasKey( $first, ( new PrivacySkipCounter() )->counts() );
	}

	/**
	 * "Log without content" for one recipient only; other emails are logged in full.
	 */
	public function test_log_without_content_by_recipient(): void {
		$this->saved( true, array( self::rule( 'recipient', 'Private.Test', 'no_content' ) ) );

		wp_mail( array( 'a@example.test', 'b@private.test' ), 'One', 'Hidden' );
		wp_mail( 'c@example.test', 'Two', 'Shown' );

		$rows = $this->stored();
		$this->assertSame( '', $rows[0]['message'] );
		$this->assertSame( PrivacyRules::MARKER, $rows[0]['headers'] );
		$this->assertSame( 'Shown', $rows[1]['message'] );
	}

	/**
	 * Invalid rules are refused and nothing is saved.
	 */
	public function test_invalid_rules_are_refused(): void {
		$cases = array(
			array( self::rule( 'body', 'x', 'skip' ) ),
			array( self::rule( 'subject', '   ', 'skip' ) ),
			array( self::rule( 'subject', str_repeat( 'x', 201 ), 'skip' ) ),
			array( self::rule( 'subject', 'x', 'delete' ) ),
			array_fill( 0, 51, self::rule( 'subject', 'x', 'skip' ) ),
		);
		foreach ( $cases as $rules ) {
			$response = $this->save( true, $rules );
			$this->assertSame( 400, $response->get_status() );
		}
		$this->assertFalse( get_option( SettingsStore::OPTION ) );
	}

	/**
	 * Only administrators change privacy settings.
	 */
	public function test_administrators_only(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->save( false, array() )->get_status() );
		$this->assertFalse( get_option( SettingsStore::OPTION ) );
	}

	/**
	 * Privacy and clean-up share the option without overwriting each other.
	 */
	public function test_settings_are_merged(): void {
		$settings = new SettingsStore();
		$settings->save_retention( 30 );
		$this->saved( false, array( self::rule( 'subject', 'x', 'skip' ) ) );

		$this->assertSame( 30, $settings->retention_days() );
		$this->assertFalse( $settings->privacy()->log_content );
		$settings->save_retention( 0 );
		$this->assertCount( 1, $settings->privacy()->rules );
	}
}

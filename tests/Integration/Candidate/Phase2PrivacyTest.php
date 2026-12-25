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
	 * What wp_mail() went on to send, as pre_wp_mail receives it.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $outbound = array();

	/**
	 * Starts with default settings and capture on.
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( SettingsStore::OPTION );
		delete_option( PrivacySkipCounter::OPTION );
		$this->runtime->boot_capture();
		$this->outbound = array();
		add_filter( 'pre_wp_mail', array( $this, 'record_outbound' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Stops recording.
	 */
	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'record_outbound' ), PHP_INT_MAX );
		parent::tear_down();
	}

	/**
	 * Records each email's final arguments; changes nothing.
	 *
	 * @param mixed                $result Short-circuit value.
	 * @param array<string, mixed> $atts   wp_mail() arguments after the wp_mail filter.
	 * @return mixed
	 */
	public function record_outbound( mixed $result, array $atts ): mixed {
		$this->outbound[] = $atts;

		return $result;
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
	 * Writes the settings option the way another request does: in the
	 * database only, leaving this request's cache as it was.
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	private function save_elsewhere( array $settings ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", $wpdb->options, SettingsStore::OPTION, maybe_serialize( $settings ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Simulates another request in the disposable database.
	}

	/**
	 * The last email wp_mail() went on to send.
	 *
	 * @return array<string, mixed>
	 */
	private function sent(): array {
		$this->assertNotSame( array(), $this->outbound );

		return $this->outbound[ count( $this->outbound ) - 1 ];
	}

	/**
	 * Review F1: capture reads the rules from the database for every email,
	 * so a change saved by another request applies although this request
	 * cached the old settings. What is sent is unchanged.
	 */
	public function test_a_change_saved_elsewhere_applies_at_once(): void {
		$settings = new SettingsStore();
		$this->assertTrue( $settings->privacy()->log_content, 'Defaults cached in this request.' );
		$this->save_elsewhere(
			array(
				'log_content'   => false,
				'privacy_rules' => array(),
			)
		);
		$this->assertTrue( $settings->privacy()->log_content, 'The cache still says content is logged.' );

		$this->assertTrue( wp_mail( 'a@example.test', 'Private', 'Secret body', 'X-Token: 1' ) );
		$this->assertSame( 'Secret body', $this->sent()['message'] );
		$this->assertSame( 'X-Token: 1', $this->sent()['headers'] );
		$row = $this->stored()[0];
		$this->assertSame( '', $row['message'] );
		$this->assertSame( PrivacyRules::MARKER, $row['headers'] );

		$this->save_elsewhere(
			array(
				'log_content'   => true,
				'privacy_rules' => array( array( 'id' => 'r1' ) + self::rule( 'subject', 'drop', 'skip' ) ),
			)
		);
		$this->assertTrue( wp_mail( 'b@example.test', 'Drop me', 'Body' ) );
		$this->assertSame( 'Drop me', $this->sent()['subject'] );
		$this->assertCount( 1, $this->stored() );
	}

	/**
	 * Review F1: unreadable rules log nothing (counted as a capture error);
	 * the email is sent exactly as asked and wp_mail() returns as usual.
	 */
	public function test_unreadable_rules_log_nothing(): void {
		$filter = static fn( string $query ): string => str_contains( $query, 'SELECT option_value FROM' ) && str_contains( $query, SettingsStore::OPTION ) ? 'SELECT broken FROM' : $query;
		add_filter( 'query', $filter );
		try {
			$this->assertTrue( wp_mail( 'a@example.test', 'Hello', 'Body text', 'X-Token: 1' ) );
		} finally {
			remove_filter( 'query', $filter );
		}

		$this->assertSame( 'Hello', $this->sent()['subject'] );
		$this->assertSame( 'Body text', $this->sent()['message'] );
		$this->assertSame( array(), $this->stored() );
		$this->assertSame( 1, ( new \WPVibes\WPMailLog\Infrastructure\WordPress\OptionOmissionRecorder() )->totals()['capture_error']['count'] );
	}

	/**
	 * Review F2: a save merges into the stored settings, not into a stale
	 * copy, so saving retention keeps privacy saved elsewhere, and saving
	 * privacy keeps retention saved elsewhere.
	 */
	public function test_saves_never_revert_the_other_section(): void {
		$settings = new SettingsStore();
		$settings->save_retention( 30 );
		$this->assertSame( 30, $settings->retention_days() );
		$this->assertTrue( $settings->privacy()->log_content );

		// Privacy switched off elsewhere; this request saves retention.
		$this->save_elsewhere(
			array(
				'retention_days' => 30,
				'log_content'    => false,
				'privacy_rules'  => array(),
			)
		);
		$this->assertTrue( $settings->save_retention( 0 ) );
		$this->assertFalse( $settings->privacy()->log_content );
		$this->assertSame( 0, $settings->retention_days() );

		// Retention switched on elsewhere; this request saves privacy.
		$this->save_elsewhere(
			array(
				'retention_days' => 90,
				'log_content'    => false,
				'privacy_rules'  => array(),
			)
		);
		$this->saved( true, array() );
		$this->assertSame( 90, $settings->retention_days() );
		$this->assertTrue( $settings->privacy()->log_content );
	}

	/**
	 * Review F2: while another save holds the settings lock, a save fails
	 * with an error instead of writing, and nothing changes.
	 */
	public function test_a_busy_save_is_refused(): void {
		global $wpdb;
		( new SettingsStore() )->save_retention( 30 );
		$name = ( new \WPVibes\WPMailLog\Infrastructure\WordPress\MigrationLock( $wpdb, 'set' ) )->name();
		$this->assertIsString( $name );
		$other = new \wpdb( (string) DB_USER, (string) DB_PASSWORD, (string) DB_NAME, (string) DB_HOST );
		$other->suppress_errors( true );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
		try {
			$store = new SettingsStore( null, 0 );
			$this->assertFalse( $store->save_retention( 0 ) );
			$this->assertFalse( $store->save_privacy( PrivacyRules::from_settings( array( 'log_content' => false ) ) ) );
		} finally {
			$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$other->close();
		}

		$this->assertSame( 30, ( new SettingsStore() )->retention_days() );
		$this->assertTrue( ( new SettingsStore() )->privacy()->log_content );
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

	/**
	 * A rule ID of digits only counts like any other, survives a save that
	 * keeps the rule, and goes when the rule is removed (issue #65).
	 */
	public function test_digit_only_rule_id_counts(): void {
		$rule       = self::rule( 'subject', 'PASSWORD', 'skip' );
		$rule['id'] = '123456789012';
		$data       = $this->saved( true, array( $rule ) );
		$this->assertSame( '123456789012', $data['privacy_rules'][0]['id'] ?? null );

		$this->assertTrue( wp_mail( 'a@example.test', 'Reset your password', 'Link' ) );
		$this->assertTrue( wp_mail( 'b@example.test', 'Your password changed', 'Done' ) );

		$this->assertSame( 2, $this->data( '/wml/v2/settings' )['privacy_rules'][0]['skipped'] ?? null );
		$this->assertSame( 2, $this->saved( true, array( $rule ) )['privacy_rules'][0]['skipped'] ?? null, 'Kept on save.' );
		$this->saved( true, array() );
		$this->assertSame( array(), ( new PrivacySkipCounter() )->counts(), 'Dropped with the rule.' );
	}

	/**
	 * A cached copy of the counts whose database row is gone does not stop
	 * counting: the counter reads and writes the database.
	 */
	public function test_stale_cached_counts_do_not_stop_counting(): void {
		wp_cache_set(
			PrivacySkipCounter::OPTION,
			maybe_serialize(
				array(
					'old' => array(
						'count'    => 5,
						'last_gmt' => '2026-12-01 00:00:00',
					),
				)
			),
			'options'
		);
		$counter = new PrivacySkipCounter();
		$counter->record( 'abc', 1798000000 );
		$counter->record( 'abc', 1798000001 );

		$this->assertSame( 2, $counter->counts()['abc']['count'] ?? null );
		$this->assertArrayNotHasKey( 'old', $counter->counts() );
	}
}

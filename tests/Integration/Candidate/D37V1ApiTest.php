<?php
/**
 * D37: the wml/v1 routes over `wml_emails`, with v1 IDs above the legacy range.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixtures in a disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Rest\V1\V1Id;
use WPVibes\WPMailLog\Tests\Integration\Parity\CandidateRuntime;

/**
 * Replaces the parity-change-d37 case and covers the D37 rules: offset IDs,
 * stale legacy IDs, malformed and overflowing IDs, all-or-nothing bulk
 * delete, the 32-bit refusal, downgrade and re-upgrade, and replay of
 * renamed attachments and embeds.
 *
 * @coversNothing
 * @group candidate
 * @group decision-d37
 */
final class D37V1ApiTest extends CandidateTestCase {

	private const SEND = '/wml/v1/wml_logs/send_mail';

	/**
	 * Boots routes and capture for every test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->boot_rest();
		$this->runtime->boot_capture();
	}

	/**
	 * IDs of the v1 list, newest first.
	 *
	 * @return list<string>
	 */
	private function listed_ids(): array {
		$data = $this->post_json(
			'/wml/v1/wml_logs',
			array(
				'pageIndex' => 0,
				'pageSize'  => 100,
			)
		)->get_data();

		return array_column( $data['data'], 'id' );
	}

	/**
	 * Posts a delete request and returns its message.
	 *
	 * @param mixed $ids Request body.
	 */
	private function delete( mixed $ids ): string {
		return (string) $this->post_json( '/wml/v1/wml_logs/delete', $ids )->get_data()['message'];
	}

	/**
	 * Posts a send_mail request.
	 *
	 * @param string               $id    ID as the form sends it.
	 * @param string               $type  resend|forward.
	 * @param array<string, mixed> $extra Extra parameters.
	 */
	private function send( string $id, string $type = 'resend', array $extra = array() ): \WP_REST_Response {
		return $this->post_form(
			self::SEND,
			array_merge(
				array(
					'id'       => $id,
					'type'     => $type,
					'to_email' => 'confirmed@example.test',
				),
				$extra
			)
		);
	}

	/**
	 * Email IDs currently stored.
	 *
	 * @return list<int>
	 */
	private function email_ids(): array {
		return array_map( 'intval', array_column( $this->stored(), 'email_id' ) );
	}

	/**
	 * A v1 ID is the email ID plus 2147483648, as a string in lists.
	 */
	public function test_ids_are_offset(): void {
		$id    = $this->insert_row();
		$email = $this->email_ids()[0];

		$this->assertSame( $email + 2147483648, $id );
		$this->assertSame( array( (string) $id ), $this->listed_ids() );
		$this->assertGreaterThan( 2147483647, $id );
	}

	/**
	 * Deleting several emails by v1 ID deletes exactly those (replaces the
	 * v1.1.6 case, where unknown IDs in the list were skipped).
	 */
	public function test_delete_ids(): void {
		$a    = $this->insert_row();
		$b    = $this->insert_row();
		$keep = $this->insert_row();

		$this->assertSame( '2 entries deleted', $this->delete( array( $a, (string) $b ) ) );
		$this->assertSame( array( (string) $keep ), $this->listed_ids() );
	}

	/**
	 * A stale pre-upgrade ID never reaches a new email, even one whose email ID
	 * equals it: delete reports nothing deleted, resend and forward report not
	 * found, and neither table changes.
	 */
	public function test_stale_legacy_ids_never_reach_new_emails(): void {
		global $wpdb;
		$new   = $this->insert_row();
		$email = $this->email_ids()[0];
		$this->assertSame(
			1,
			$wpdb->insert(
				self::table(),
				array(
					'id'               => $email,
					'to_email'         => 'old@example.test',
					'subject'          => 'Old',
					'message'          => 'M',
					'headers'          => '',
					'attachments'      => 'false',
					'sent_date'        => current_time( 'mysql' ),
					'captured_gmt'     => current_time( 'mysql', true ),
					'attachments_file' => '',
				)
			)
		);
		$legacy = $this->legacy_rows();

		foreach ( array( $email, (string) $email, 2147483647, '2147483647' ) as $stale ) {
			$this->assertSame( '0 entries deleted', $this->delete( array( $stale ) ) );
			$this->assertSame( '0 entries deleted', $this->delete( array( $new, $stale ) ), 'A mixed list deletes nothing.' );
			$this->assert_error( $this->send( (string) $stale ), 'not_found', 404 );
			$this->assert_error( $this->send( (string) $stale, 'forward' ), 'not_found', 404 );
		}

		$this->assertSame( array( $email ), $this->email_ids() );
		$this->assertSame( $legacy, $this->legacy_rows() );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Malformed or out-of-range IDs name no email and are never rounded to one.
	 */
	public function test_malformed_ids_name_no_email(): void {
		$id   = $this->insert_row();
		$bad  = array(
			$id . '.0',
			'+' . $id,
			' ' . $id,
			$id . ' ',
			-$id,
			'-' . $id,
			true,
			'2.147483649e9',
			'9007199254740992',
			9007199254740992,
			'10000000000000000',
			'99999999999999999999',
		);
		$form = array( $id . '.0', '+' . $id, ' ' . $id . 'x', '-' . $id, '9007199254740992', '99999999999999999999', '2147483648' );

		foreach ( $bad as $value ) {
			$this->assertSame( '0 entries deleted', $this->delete( array( $value ) ), 'delete ' . wp_json_encode( $value ) );
			$this->assertSame( '0 entries deleted', $this->delete( array( $id, $value ) ), 'mixed delete ' . wp_json_encode( $value ) );
		}
		foreach ( $form as $value ) {
			$this->assert_error( $this->send( $value ), 'not_found', 404 );
		}
		$this->assertSame( '0 entries deleted', $this->delete( array( 2147483648 ) ), 'The lowest v1 ID names no email.' );
		foreach ( array( $id . '.0', $id . 'e0', '2.147483649E9' ) as $number ) {
			$request = new \WP_REST_Request( 'POST', '/wml/v1/wml_logs/delete' );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( '[' . $number . ']' );
			$this->assertIsFloat( json_decode( $number ) );
			$this->assertSame( '0 entries deleted', rest_do_request( $request )->get_data()['message'], 'JSON number ' . $number );
		}
		$this->assert_error( $this->post_json( '/wml/v1/wml_logs/delete', array( 'abc', 0 ) ), 'invalid_ids', 400 );
		$this->assertSame( 'Invalid ID', $this->send( 'abc' )->get_data() );

		$this->assertSame( array( (string) $id ), $this->listed_ids() );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * On 32-bit PHP every v1 route returns 501 and changes nothing (simulated
	 * through the injected integer size).
	 */
	public function test_32_bit_platform_is_refused(): void {
		$id = $this->insert_row();
		remove_action( 'rest_api_init', array( $this->runtime, 'boot_rest' ) );
		$this->runtime = new CandidateRuntime( null, 4 );
		$this->boot_rest();
		$settings = get_option( 'wpv_wml_settings' );

		$responses = array(
			$this->post_json(
				'/wml/v1/wml_logs',
				array(
					'pageIndex' => 0,
					'pageSize'  => 10,
				)
			),
			$this->post_json( '/wml/v1/wml_logs/delete', array( $id ) ),
			$this->post_json(
				'/wml/v1/settings',
				array(
					'callback'   => 'wml_save_config',
					'deleteLogs' => '1',
					'deleteDays' => '7',
				)
			),
			$this->send( (string) $id ),
		);
		foreach ( $responses as $response ) {
			$this->assert_error( $response, 'wml_v1_unsupported_platform', 501 );
		}

		$this->assertCount( 1, $this->stored() );
		$this->assertSame( $settings, get_option( 'wpv_wml_settings' ) );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Downgrade and re-upgrade: rows v1.1.6 writes to its own table while
	 * downgraded are never listed or acted on through v1 after re-upgrading,
	 * and emails logged before the downgrade keep their v1 IDs.
	 */
	public function test_downgrade_and_reupgrade(): void {
		global $wpdb;
		$before = $this->insert_row( array( 'subject' => 'Before downgrade' ) );

		// Downgraded: v1.1.6 logs into wml_entries with its own IDs.
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame(
				1,
				$wpdb->insert(
					self::table(),
					array(
						'to_email'         => 'old@example.test',
						'subject'          => "During downgrade {$i}",
						'message'          => 'M',
						'headers'          => '',
						'attachments'      => 'false',
						'sent_date'        => current_time( 'mysql' ),
						'captured_gmt'     => current_time( 'mysql', true ),
						'attachments_file' => '',
					)
				)
			);
		}
		$legacy = $this->legacy_rows();

		// Re-upgraded.
		$after = $this->insert_row( array( 'subject' => 'After re-upgrade' ) );
		$this->assertSame( array( (string) $after, (string) $before ), $this->listed_ids() );
		foreach ( array_column( $legacy, 'id' ) as $old ) {
			$this->assertSame( '0 entries deleted', $this->delete( array( (int) $old ) ) );
			$this->assert_error( $this->send( (string) $old ), 'not_found', 404 );
		}
		$this->assertTrue( $this->send( (string) $before )->get_data() );
		$this->assertSame( '1 entry deleted', $this->delete( array( $before ) ) );
		$this->assertSame( $legacy, $this->legacy_rows() );
	}

	/**
	 * Resend and forward of an email with any embed are refused as
	 * known-incomplete (D34); the email is still listed.
	 */
	public function test_embeds_are_refused_for_replay(): void {
		$this->upload_file( '2026/01/logo.png' );
		$id = $this->insert_row();
		$this->update_email(
			$id,
			array(
				'embeds' => array(
					array(
						'cid'  => 'logo',
						'path' => wp_get_upload_dir()['basedir'] . '/2026/01/logo.png',
					),
				),
			)
		);

		$this->assert_error( $this->send( (string) $id ), 'wml_replay_incomplete', 409 );
		$this->assert_error( $this->send( (string) $id, 'forward' ), 'wml_replay_incomplete', 409 );
		$this->assertSame( array( (string) $id ), $this->listed_ids() );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * A renamed attachment keeps its name on resend and forward.
	 */
	public function test_renamed_attachment_keeps_its_name(): void {
		$this->upload_file( '2026/01/a.pdf' );
		$this->upload_file( '2026/01/b.pdf' );
		$base = wp_get_upload_dir()['basedir'];
		$id   = $this->insert_row();
		$this->update_email(
			$id,
			array(
				'attachments' => array(
					array(
						'path' => $base . '/2026/01/a.pdf',
						'name' => 'Invoice March.pdf',
					),
					array(
						'path' => $base . '/2026/01/b.pdf',
						'name' => null,
					),
				),
			)
		);

		$this->assertTrue( $this->send( (string) $id )->get_data() );
		$this->assertTrue( $this->send( (string) $id, 'forward', array( 'includeAttachment' => (string) wp_json_encode( array( '/2026/01/a.pdf' => true ) ) ) )->get_data() );

		$this->assertSame(
			array(
				'Invoice March.pdf' => realpath( $base . '/2026/01/a.pdf' ),
				0                   => realpath( $base . '/2026/01/b.pdf' ),
			),
			$this->sent[0]['attachments']
		);
		$this->assertSame( array( 'Invoice March.pdf' => realpath( $base . '/2026/01/a.pdf' ) ), $this->sent[1]['attachments'] );
	}
}

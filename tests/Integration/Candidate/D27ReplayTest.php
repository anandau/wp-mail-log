<?php
/**
 * D27 and D25: replay safety on the rebuilt runtime.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

/**
 * Replaces the parity-change-d27 replay cases, through direct REST requests.
 *
 * @coversNothing
 * @group candidate
 * @group decision-d27
 */
final class D27ReplayTest extends CandidateTestCase {

	private const ROUTE = '/wml/v1/wml_logs/send_mail';

	/**
	 * Boots routes for every test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->boot_rest();
	}

	/**
	 * Sends a request.
	 *
	 * @param int                  $id     Record ID.
	 * @param string               $type   resend|forward.
	 * @param array<string, mixed> $extra  Extra body parameters.
	 * @param array<string, mixed> $files  File parameters.
	 * @return mixed Response data.
	 */
	private function send( int $id, string $type, array $extra = array(), array $files = array() ): mixed {
		return $this->post_form(
			self::ROUTE,
			array_merge(
				array(
					'id'       => (string) $id,
					'type'     => $type,
					'to_email' => 'confirmed@example.test',
				),
				$extra
			),
			$files
		)->get_data();
	}

	/**
	 * Forward refuses a file in uploads that does not belong to the record.
	 */
	public function test_unrelated_upload_is_refused(): void {
		$this->upload_file( '2026/01/unrelated.pdf' );
		$id = $this->insert_row();

		$result = $this->send( $id, 'forward', array( 'includeAttachment' => (string) wp_json_encode( array( '2026/01/unrelated.pdf' => true ) ) ) );

		$this->assertSame( 'File not found', $result );
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Forward keeps the record's own selected attachment.
	 */
	public function test_own_attachment_is_forwarded(): void {
		$this->upload_file( '2026/01/own.pdf' );
		$id = $this->insert_row(
			array(
				'attachments'      => 'true',
				'attachments_file' => '/2026/01/own.pdf',
			)
		);

		$this->assertTrue( $this->send( $id, 'forward', array( 'includeAttachment' => (string) wp_json_encode( array( '/2026/01/own.pdf' => true ) ) ) ) );
		$this->assertSame( array( wp_get_upload_dir()['basedir'] . '/2026/01/own.pdf' ), $this->sent[0]['attachments'] );
	}

	/**
	 * Stored and requested To, Cc and Bcc lines are removed; mail goes only to the confirmed address.
	 */
	public function test_routing_headers_are_removed(): void {
		$id = $this->insert_row( array( 'headers' => "Content-Type: text/html\r\nCc: stored@example.test\r\nBCC: hidden@example.test\r\nTo: other@example.test" ) );

		$this->send( $id, 'forward' );
		$this->send( $id, 'resend', array( 'headers' => "X-Resent: 1\nCc: injected@example.test" ) );

		$this->assertSame( 'confirmed@example.test', $this->sent[0]['to'] );
		$this->assertSame( 'Content-Type: text/html', $this->sent[0]['headers'] );
		$this->assertSame( 'X-Resent: 1', $this->sent[1]['headers'] );
	}

	/**
	 * Records with a stored reference outside uploads, mangled by v1.1.6,
	 * missing on disk, or naming a directory are refused for resend and forward (D25).
	 */
	public function test_incomplete_records_are_refused(): void {
		$records = array(
			$this->insert_row( array( 'attachments_file' => '/../index.php' ) ),
			$this->insert_row( array( 'attachments_file' => 'erated/invoice.pdf' ) ),
			$this->insert_row( array( 'attachments_file' => '/2026/01/missing.pdf' ) ),
			$this->insert_row( array( 'attachments_file' => '/2026/01' ) ),
		);
		$this->upload_file( '2026/01/present.pdf' );

		foreach ( $records as $id ) {
			$this->assertSame( 'File not found', $this->send( $id, 'resend' ) );
			$this->assertSame( 'File not found', $this->send( $id, 'forward' ) );
		}
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Uploads go to a private random temporary file, keep their name, and are deleted after sending.
	 */
	public function test_upload_uses_private_temporary_file(): void {
		$id     = $this->insert_row();
		$source = wp_tempnam( 'wml-fixture' );
		file_put_contents( $source, "%PDF-1.4\nsynthetic\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable fixture.

		$result = $this->send(
			$id,
			'forward',
			array(),
			array(
				'file' => array(
					'name'     => 'report.pdf',
					'type'     => 'application/pdf',
					'tmp_name' => $source,
					'error'    => 0,
					'size'     => 20,
				),
			)
		);
		wp_delete_file( $source );

		$this->assertTrue( $result );
		$attachments = $this->sent[0]['attachments'];
		$this->assertSame( array( 'report.pdf' ), array_keys( $attachments ) );
		$temporary = $attachments['report.pdf'];
		$this->assertStringStartsWith( trailingslashit( get_temp_dir() ), $temporary );
		$this->assertStringNotContainsString( wp_get_upload_dir()['basedir'], $temporary );
		$this->assertFileDoesNotExist( $temporary, 'The temporary upload is deleted after sending.' );
	}

	/**
	 * Without manage_options nothing is sent, whatever the record.
	 */
	public function test_requires_manage_options(): void {
		$id = $this->insert_row();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->send( $id, 'resend' );

		$this->assertSame( array(), $this->sent );
	}
}

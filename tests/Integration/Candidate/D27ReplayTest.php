<?php
/**
 * D27: replay safety on the rebuilt runtime, over `wml_emails` (D37).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\SiteUploads;
use WPVibes\WPMailLog\Rest\V1\V1Id;
use WPVibes\WPMailLog\Tests\Integration\Parity\CandidateRuntime;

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
	 * Emails with an attachment outside uploads, given as a relative path,
	 * missing on disk, or naming a directory are refused for resend and forward.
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

	/**
	 * Recipient fields are removed as core parses them, including names padded
	 * with characters trim() strips (review F1). Runs through core's PHPMailer
	 * handling with the test suite's mock mailer.
	 */
	public function test_routing_headers_follow_core_parsing(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'fake_transport' ), 10 );
		reset_phpmailer_instance();
		$id = $this->insert_row( array( 'headers' => "Content-Type: text/html\r\nCc\0: nul@example.test\r\n\0Bcc: lead@example.test\r\n  cC  : spaced@example.test\r\nX-Control: a\x01b\r\nX-Note: keep" ) );

		$this->assertTrue( $this->send( $id, 'forward' ) );
		$this->assertTrue( $this->send( $id, 'resend', array( 'headers' => "X-A: 1\n\tBcc: tab@example.test\nCC:upper@example.test" ) ) );

		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertInstanceOf( \MockPHPMailer::class, $mailer );
		foreach ( array( 0, 1 ) as $index ) {
			$sent = $mailer->get_sent( $index );
			$this->assertIsObject( $sent );
			$this->assertSame( array( array( 'confirmed@example.test', '' ) ), $sent->to );
			$this->assertSame( array(), $sent->cc );
			$this->assertSame( array(), $sent->bcc );
		}
		$this->assertStringContainsString( 'X-Note: keep', $mailer->get_sent( 0 )->header );
		$this->assertStringNotContainsString( 'X-Control', $mailer->get_sent( 0 )->header, 'Lines with control characters are dropped.' );
		reset_phpmailer_instance();
	}

	/**
	 * The confirmed address is validated as typed; cleanup cannot turn it into another mailbox (review F2).
	 */
	public function test_recipient_is_validated_before_cleanup(): void {
		$id = $this->insert_row();

		foreach ( array( 'con firmed@example.test', "confirmed@example.test\0", 'confirmed@exa mple.test' ) as $address ) {
			$response = $this->post_form(
				self::ROUTE,
				array(
					'id'       => (string) $id,
					'type'     => 'resend',
					'to_email' => $address,
				)
			);
			$this->assert_error( $response, 'invalid_email', 400 );
		}
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Temporary uploads are deleted when sending throws and when the move fails (review F3).
	 */
	public function test_temporary_uploads_are_always_deleted(): void {
		$pattern = trailingslashit( get_temp_dir() ) . 'wml-upload*';
		$before  = (array) glob( $pattern );
		$id      = $this->insert_row();
		$source  = wp_tempnam( 'wml-fixture' );
		file_put_contents( $source, "%PDF-1.4\nsynthetic\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable fixture.
		$upload = static fn( string $tmp ): array => array(
			'file' => array(
				'name'     => 'report.pdf',
				'type'     => 'application/pdf',
				'tmp_name' => $tmp,
				'error'    => 0,
				'size'     => 20,
			),
		);

		add_filter(
			'pre_wp_mail',
			static function (): never {
				throw new \RuntimeException( 'Synthetic transport exception' );
			},
			1
		);
		$thrown = false;
		try {
			$this->send( $id, 'forward', array(), $upload( $source ) );
		} catch ( \RuntimeException $e ) {
			$thrown = 'Synthetic transport exception' === $e->getMessage();
		}
		remove_all_filters( 'pre_wp_mail', 1 );
		$this->assertTrue( $thrown );
		$this->assertSame( $before, (array) glob( $pattern ), 'No temporary upload remains after an exception.' );

		$this->assertSame( 'File not found', $this->send( $id, 'forward', array(), $upload( '/nonexistent/upload.pdf' ) ) );
		$this->assertSame( $before, (array) glob( $pattern ), 'No temporary upload remains after a failed move.' );
		wp_delete_file( $source );
	}

	/**
	 * Empty attachment paths, and attachment, header or recipient columns that
	 * do not decode as capture writes them, are refused; nothing is sent
	 * (review F5, now on the email table).
	 */
	public function test_damaged_records_are_refused(): void {
		$this->upload_file( '2026/01/a.pdf' );
		foreach ( array( '/2026/01/a.pdf,,/2026/01/a.pdf', '/2026/01/a.pdf,' ) as $references ) {
			$id = $this->insert_row(
				array(
					'attachments'      => 'true',
					'attachments_file' => $references,
				)
			);
			$this->assertSame( 'File not found', $this->send( $id, 'resend' ) );
			$this->assertSame( 'File not found', $this->send( $id, 'forward' ) );
		}

		$damaged = array(
			array( 'attachments' => 'not json' ),
			array( 'attachments' => '[{"path":5}]' ),
			array( 'attachments' => '{"path":"/x"}' ),
			array( 'headers' => '[1]' ),
			array( 'recipients' => 'r@example.test' ),
			array( 'embeds' => 'null' ),
			// Round-0 F2: JSON objects, including empty and numeric-key ones, are not lists.
			array( 'recipients' => '{}' ),
			array( 'headers' => '{}' ),
			array( 'attachments' => '{}' ),
			array( 'embeds' => '{}' ),
			array( 'headers' => '{"0":"X-A: 1"}' ),
			array( 'recipients' => '{"0":"r@example.test"}' ),
			array( 'attachments' => '{"0":{"path":"/x"}}' ),
			array( 'embeds' => '{"0":{"cid":"a"}}' ),
		);
		foreach ( $damaged as $columns ) {
			$id = $this->insert_row();
			$this->update_email( $id, $columns );
			foreach ( array( 'resend', 'forward' ) as $type ) {
				$response = $this->post_form(
					self::ROUTE,
					array(
						'id'       => (string) $id,
						'type'     => $type,
						'to_email' => 'confirmed@example.test',
					)
				);
				$this->assert_error( $response, 'wml_replay_incomplete', 409 );
			}
		}
		$this->assertSame( array(), $this->sent );

		// Valid empty lists still replay.
		$id = $this->insert_row();
		$this->update_email(
			$id,
			array(
				'subject'     => 'Empty lists',
				'headers'     => '[]',
				'attachments' => '[]',
				'embeds'      => '[]',
			)
		);
		$this->assertTrue( $this->send( $id, 'resend' ) );
		$this->assertTrue( $this->send( $id, 'forward' ) );
		$this->assertCount( 2, $this->sent );
	}

	/**
	 * Existence flags the v1 list reports for the newest row.
	 *
	 * @return list<bool>
	 */
	private function newest_exist_flags(): array {
		$data = $this->post_json(
			'/wml/v1/wml_logs',
			array(
				'pageIndex' => 0,
				'pageSize'  => 10,
			)
		)->get_data();

		return array_column( $data['data'][0]['dataFile'] ?? array(), 'exist' );
	}

	/**
	 * A reference resolves only to the exact file it names: a "/uploads/…"
	 * reference never falls back to a namesake without that component, even
	 * when the original was deleted (review round 1 F2).
	 */
	public function test_nested_uploads_reference_is_exact(): void {
		$base = wp_get_upload_dir()['basedir'];
		$row  = array(
			'attachments'      => 'true',
			'attachments_file' => '/uploads/2026/01/x.pdf',
		);

		$this->upload_file( 'uploads/2026/01/x.pdf' );
		$this->upload_file( '2026/01/x.pdf' );
		$this->assertTrue( $this->send( $this->insert_row( $row ), 'resend' ) );
		$this->assertSame( array( realpath( $base . '/uploads/2026/01/x.pdf' ) ), $this->sent[0]['attachments'] );

		wp_delete_file( $base . '/uploads/2026/01/x.pdf' );
		$orphan = $this->insert_row( $row );
		$this->assertSame( array( false ), $this->newest_exist_flags() );
		$this->assertSame( 'File not found', $this->send( $orphan, 'resend' ) );
		$this->assertSame( 'File not found', $this->send( $orphan, 'forward', array( 'includeAttachment' => (string) wp_json_encode( array( '/uploads/2026/01/x.pdf' => true ) ) ) ) );
		$this->assertCount( 1, $this->sent, 'A surviving namesake is never mailed.' );
	}

	/**
	 * An unreadable attachment is refused before wp_mail() for resend and
	 * forward, and the list reports it as absent: PHPMailer would drop it and
	 * the message would go out without it (review round 2 F1). A filesystem
	 * double marks one file unreadable, so the test does not depend on file
	 * permissions or the user running it; a readable file is the control.
	 */
	public function test_unreadable_attachment_is_refused(): void {
		$base     = wp_get_upload_dir()['basedir'];
		$locked   = '/' . $this->upload_file( '2026/01/locked.pdf' );
		$readable = '/' . $this->upload_file( '2026/01/readable.pdf' );
		$this->use_uploads(
			new SiteUploads( static fn( string $path ): bool => realpath( $base . $locked ) !== $path && is_readable( $path ) )
		);

		$denied = $this->insert_row(
			array(
				'attachments'      => 'true',
				'attachments_file' => $locked,
			)
		);
		$this->assertSame( array( false ), $this->newest_exist_flags() );
		$this->assertSame( 'File not found', $this->send( $denied, 'resend' ) );
		$this->assertSame( 'File not found', $this->send( $denied, 'forward', array( 'includeAttachment' => (string) wp_json_encode( array( $locked => true ) ) ) ) );
		$this->assertSame( array(), $this->sent );

		$allowed = $this->insert_row(
			array(
				'attachments'      => 'true',
				'attachments_file' => $readable,
			)
		);
		$this->assertSame( array( true ), $this->newest_exist_flags() );
		$this->assertTrue( $this->send( $allowed, 'resend' ) );
		$this->assertTrue( $this->send( $allowed, 'forward', array( 'includeAttachment' => (string) wp_json_encode( array( $readable => true ) ) ) ) );
		$expected = array( realpath( $base . $readable ) );
		$this->assertSame( $expected, $this->sent[0]['attachments'] );
		$this->assertSame( $expected, $this->sent[1]['attachments'] );
	}

	/**
	 * Replaces the runtime with one using the given uploads service and reboots its routes.
	 *
	 * @param SiteUploads $uploads Uploads service.
	 */
	private function use_uploads( SiteUploads $uploads ): void {
		remove_action( 'rest_api_init', array( $this->runtime, 'boot_rest' ) );
		$this->runtime = new CandidateRuntime( $uploads );
		$this->boot_rest();
	}

	/**
	 * Stored paths are used exactly: a trailing space or control byte is never
	 * trimmed to reach a namesake (review round 1 F3). A path v1 cannot name is
	 * left out of the list; none is ever reported as existing.
	 */
	public function test_references_are_not_trimmed(): void {
		$this->upload_file( '2026/01/a.pdf' );
		foreach ( array( '/2026/01/a.pdf ', "/2026/01/a.pdf\t", "/2026/01/a.pdf\x01", ' /2026/01/a.pdf' ) as $reference ) {
			$id = $this->insert_row(
				array(
					'attachments'      => 'true',
					'attachments_file' => $reference,
				)
			);
			$this->assertNotContains( true, $this->newest_exist_flags(), 'exist for ' . wp_json_encode( $reference ) );
			$this->assertSame( 'File not found', $this->send( $id, 'resend' ) );
			$this->assertSame( 'File not found', $this->send( $id, 'forward', array( 'includeAttachment' => (string) wp_json_encode( array( trim( $reference ) => true ) ) ) ) );
		}
		$this->assertSame( array(), $this->sent );
	}

	/**
	 * Paths with ".", ".." or empty segments are refused for replay and never
	 * listed (review round 1 F1). Capture stores such a path exactly as passed
	 * (D34: nothing is skipped), and v1 still cannot name or replay it.
	 */
	public function test_noncanonical_paths_are_refused(): void {
		$base = wp_get_upload_dir()['basedir'];
		$this->upload_file( '2026/01/a.pdf' );
		foreach ( array( '/./2026/01/a.pdf', '/2026//01/a.pdf', '/2026/x/../01/a.pdf' ) as $reference ) {
			$id = $this->insert_row(
				array(
					'attachments'      => 'true',
					'attachments_file' => $reference,
				)
			);
			$this->assertSame( array(), $this->newest_exist_flags() );
			$this->assertSame( 'File not found', $this->send( $id, 'resend' ) );
		}
		$this->assertSame( array(), $this->sent );

		$this->runtime->boot_capture();
		wp_mail( 'one@example.test', 'Dot path', 'M', '', array( $base . '/2026/./01/a.pdf' ) );
		$stored = $this->stored();
		$this->assertSame(
			array(
				array(
					'path' => $base . '/2026/./01/a.pdf',
					'name' => null,
				),
			),
			json_decode( (string) end( $stored )['attachments'], true )
		);
		$this->assertSame( array(), $this->newest_exist_flags() );
		$this->assertSame( 'File not found', $this->send( (int) end( $stored )['email_id'] + V1Id::OFFSET, 'resend' ) );

		wp_mail( 'one@example.test', 'Canonical path', 'M', '', array( $base . '/2026/01/a.pdf' ) );
		$rows_after = $this->rows();
		$this->assertSame( '/2026/01/a.pdf', end( $rows_after )['attachments_file'] );
		$this->assertSame( array( true ), $this->newest_exist_flags() );
	}

	/**
	 * A symlink inside uploads that points outside them is stored as passed,
	 * never listed and refused for replay (review round 1 F1, D34).
	 */
	public function test_escaping_symlink_is_never_resolved(): void {
		$base    = wp_get_upload_dir()['basedir'];
		$outside = wp_tempnam( 'wml-outside' );
		file_put_contents( $outside, 'outside' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable fixture.
		wp_mkdir_p( $base . '/2026/01' );
		$link = $base . '/2026/01/escape.pdf';
		symlink( $outside, $link );
		$this->runtime->boot_capture();
		try {
			wp_mail( 'one@example.test', 'Escaping symlink', 'M', '', array( $link ) );
			$stored = $this->stored();
			$id     = (int) end( $stored )['email_id'] + V1Id::OFFSET;
			$this->assertSame( array(), $this->newest_exist_flags() );
			$this->assertSame( 'File not found', $this->send( $id, 'resend' ) );
			$this->assertSame( 'File not found', $this->send( $id, 'forward', array( 'includeAttachment' => (string) wp_json_encode( array( '/2026/01/escape.pdf' => true ) ) ) ) );
		} finally {
			unlink( $link ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the fixture symlink itself.
			wp_delete_file( $outside );
		}
		$this->assertCount( 1, $this->sent, 'Only the logged original was sent.' );
	}

	/**
	 * Two uploads whose sanitized names collide are refused, nothing is sent and
	 * both temporary files are deleted (review round 1 F4).
	 */
	public function test_colliding_upload_names_are_refused(): void {
		$pattern = trailingslashit( get_temp_dir() ) . 'wml-upload*';
		$before  = (array) glob( $pattern );
		$id      = $this->insert_row();
		$sources = array();
		$upload  = static function ( string $name ) use ( &$sources ): array {
			$source = wp_tempnam( 'wml-fixture' );
			file_put_contents( $source, "%PDF-1.4\nsynthetic\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable fixture.
			$sources[] = $source;

			return array(
				'name'     => $name,
				'type'     => 'application/pdf',
				'tmp_name' => $source,
				'error'    => 0,
				'size'     => 20,
			);
		};

		foreach ( array( array( 'report.pdf', 'report.pdf' ), array( 'my report.pdf', 'my-report.pdf' ) ) as $names ) {
			$result = $this->send(
				$id,
				'forward',
				array(),
				array(
					'file'  => $upload( $names[0] ),
					'file2' => $upload( $names[1] ),
				)
			);
			$this->assertSame( 'Duplicate file name', $result );
		}
		foreach ( $sources as $source ) {
			wp_delete_file( $source );
		}

		$this->assertSame( array(), $this->sent );
		$this->assertSame( $before, (array) glob( $pattern ), 'Both staged uploads are deleted.' );
	}

	/**
	 * List metadata never names a file outside uploads, including through a symlink (review F6).
	 */
	public function test_list_metadata_is_contained(): void {
		$base    = wp_get_upload_dir()['basedir'];
		$outside = wp_tempnam( 'wml-outside' );
		file_put_contents( $outside, 'outside' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable fixture.
		wp_mkdir_p( $base . '/2026/01' );
		$link = $base . '/2026/01/link.pdf';
		symlink( $outside, $link );
		$this->upload_file( '2026/01/real.pdf' );
		$this->insert_row(
			array(
				'attachments'      => 'true',
				'attachments_file' => '/../' . basename( dirname( $base ) ) . '/index.php,/2026/01/link.pdf,erated/x.pdf,/2026/01/real.pdf',
			)
		);

		$row = $this->post_json(
			'/wml/v1/wml_logs',
			array(
				'pageIndex' => 0,
				'pageSize'  => 10,
			)
		)->get_data()['data'][0];
		unlink( $link ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the fixture symlink itself.
		wp_delete_file( $outside );

		$this->assertSame( '/2026/01/real.pdf', $row['files'], 'Paths outside uploads, relative paths and escaping symlinks are not named.' );
		$this->assertSame( array( true ), array_column( $row['dataFile'], 'exist' ) );
	}

	/**
	 * References resolve against the site that is current at call time, and a
	 * main site never resolves another site's files (review F4). Each site has
	 * its own email table (D34), so v1 IDs act only on the current site's emails.
	 */
	public function test_uploads_follow_the_current_site(): void {
		global $wpdb;
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs in the multisite CI job (WP_MULTISITE=1).' );
		}
		$main_base = wp_get_upload_dir()['basedir'];
		$this->upload_file( '2026/01/same.pdf' );
		file_put_contents( $main_base . '/2026/01/same.pdf', 'site-a' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable fixture.
		$main_row = $this->insert_row(
			array(
				'attachments'      => 'true',
				'attachments_file' => '/2026/01/same.pdf',
			)
		);

		$blog = (int) self::factory()->blog->create();
		add_user_to_blog( $blog, get_current_user_id(), 'administrator' );
		switch_to_blog( $blog );
		$wpdb->query( StoreSchema::emails()->create_sql( $wpdb->prefix . StoreSchema::EMAILS, $wpdb->get_charset_collate() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Fixed DDL for the subsite (the suite's query filter makes it TEMPORARY).
		$site_base = wp_get_upload_dir()['basedir'];
		$this->upload_file( '2026/01/same.pdf' );
		file_put_contents( $site_base . '/2026/01/same.pdf', 'site-b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable fixture.
		$reference = '/sites/' . $blog . '/2026/01/same.pdf';

		$site_row  = $this->insert_with_paths( array( $site_base . '/2026/01/same.pdf' ) );
		$main_file = $this->insert_with_paths( array( $main_base . '/2026/01/same.pdf' ) );
		$this->assertSame( array(), $this->newest_exist_flags(), 'The main site\'s file is never named from the subsite.' );
		$this->assertSame( 'File not found', $this->send( $main_file, 'resend' ) );

		$this->assertTrue( $this->send( $site_row, 'forward', array( 'includeAttachment' => (string) wp_json_encode( array( $reference => true ) ) ) ) );
		$attached = end( $this->sent )['attachments'];
		$this->assertSame( 'site-b', file_get_contents( $attached[0] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the fixture.
		restore_current_blog();

		$this->assertTrue( $this->send( $main_row, 'resend' ) );
		$attached = end( $this->sent )['attachments'];
		$this->assertSame( 'site-a', file_get_contents( $attached[0] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the fixture.

		$foreign = $this->insert_with_paths( array( $site_base . '/2026/01/same.pdf' ) );
		$this->assertSame( array(), $this->newest_exist_flags() );
		$this->assertSame( 'File not found', $this->send( $foreign, 'resend' ), 'The main site never resolves a subsite file.' );

		// Aliases of the subsite file from the main site (review round 1 F1).
		$alias = $main_base . '/2026/01/alias.pdf';
		symlink( $site_base . '/2026/01/same.pdf', $alias );
		try {
			foreach ( array( $main_base . '/./sites/' . $blog . '/2026/01/same.pdf', $main_base . '/uploads' . $reference, $alias ) as $path ) {
				$id = $this->insert_with_paths( array( $path ) );
				$this->assertNotContains( true, $this->newest_exist_flags(), 'exist for ' . $path );
				$this->assertSame( 'File not found', $this->send( $id, 'resend' ) );
				$this->assertSame( 'File not found', $this->send( $id, 'forward', array( 'includeAttachment' => (string) wp_json_encode( array( substr( $path, strlen( $main_base ) ) => true ) ) ) ) );
			}
		} finally {
			unlink( $alias ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Removes the fixture symlink itself.
		}
	}
}

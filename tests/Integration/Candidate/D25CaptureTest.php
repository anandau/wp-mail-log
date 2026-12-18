<?php
/**
 * D25: attempts the legacy schema cannot represent are omitted and counted.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Reads the legacy table in a disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

/**
 * Replaces the parity-change-d25 cases for the rebuilt runtime.
 *
 * @coversNothing
 * @group candidate
 * @group decision-d25
 */
final class D25CaptureTest extends CandidateTestCase {

	/**
	 * Boots capture for every test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->runtime->boot_capture();
	}

	/**
	 * Each unrepresentable attempt: no row, one counted reason, mail unchanged.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function omitted_cases(): array {
		$recipients = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$recipients[] = "recipient{$i}@example.test";
		}

		return array(
			'attachment outside uploads' => array( array( 'attachments' => array( '/tmp/generated/invoice.pdf' ) ), 'attachment_outside_uploads' ),
			'subject over 250'           => array( array( 'subject' => str_repeat( 'S', 251 ) ), 'subject_too_long' ),
			'recipients over 100'        => array( array( 'to' => $recipients ), 'recipients_too_long' ),
			'header line with newline'   => array( array( 'headers' => array( "X-A: 1\r\nX-B: 2" ) ), 'unsupported_headers' ),
			'message over 64 KiB'        => array( array( 'message' => str_repeat( 'm', 65536 ) ), 'message_too_long' ),
			'embeds'                     => array( array( 'embeds' => array( 'logo' => '/tmp/logo.png' ) ), 'embeds_unsupported' ),
			'attachment name override'   => array( array( 'attachments' => array( 'report.pdf' => '/tmp/report.pdf' ) ), 'attachment_name_override' ),
		);
	}

	/**
	 * Unrepresentable attempts are omitted and counted, and still sent unchanged.
	 *
	 * @dataProvider omitted_cases
	 *
	 * @param array<string, mixed> $override wp_mail() argument overrides.
	 * @param string               $reason   Expected omission reason.
	 */
	public function test_unrepresentable_attempt_is_omitted( array $override, string $reason ): void {
		$atts = array_merge(
			array(
				'to'          => 'one@example.test',
				'subject'     => 'S',
				'message'     => 'M',
				'headers'     => '',
				'attachments' => array(),
				'embeds'      => array(),
			),
			$override
		);

		$this->assertTrue( wp_mail( $atts['to'], $atts['subject'], $atts['message'], $atts['headers'], $atts['attachments'], $atts['embeds'] ) );

		$this->assertSame( array(), $this->rows() );
		$this->assertSame( array( $reason => 1 ), $this->omission_counts() );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( $atts['subject'], $this->sent[0]['subject'] );
		$this->assertSame( $atts['attachments'], $this->sent[0]['attachments'] );
		$this->assertSame( $atts['embeds'], $this->sent[0]['embeds'] );
	}

	/**
	 * A file in uploads whose name contains the reference delimiter is omitted (review F7).
	 */
	public function test_attachment_with_comma_is_omitted(): void {
		$this->upload_file( '2026/01/a,b.pdf' );

		$this->assertTrue( wp_mail( 'one@example.test', 'S', 'M', '', array( wp_get_upload_dir()['basedir'] . '/2026/01/a,b.pdf' ) ) );

		$this->assertSame( array(), $this->rows() );
		$this->assertSame( array( 'attachment_outside_uploads' => 1 ), $this->omission_counts() );
	}

	/**
	 * A recorder that always throws cannot interrupt mail (review F10).
	 */
	public function test_failing_recorder_never_reaches_mail(): void {
		global $wpdb;
		$recorder = new class() implements \WPVibes\WPMailLog\Application\Capture\OmissionRecorder {
			/**
			 * Always fails.
			 *
			 * @param string $reason Reason.
			 * @param int    $time   Time.
			 * @throws \RuntimeException Always.
			 */
			public function record( string $reason, int $time ): void {
				throw new \RuntimeException( 'Synthetic recorder failure' );
			}

			/**
			 * No totals.
			 *
			 * @return array<string, array{count: int, last_seen: int}>
			 */
			public function totals(): array {
				return array();
			}
		};
		remove_all_filters( 'wp_mail' );
		( new \WPVibes\WPMailLog\Bootstrap\Plugin( $wpdb, $recorder ) )->register_capture();
		$throw = static function ( string $query ): string {
			if ( str_starts_with( $query, 'INSERT INTO `' . self::table() . '`' ) ) {
				throw new \RuntimeException( 'Synthetic storage failure' );
			}
			return $query;
		};

		$this->transport_result = false;
		$this->assertFalse( wp_mail( 'one@example.test', str_repeat( 'S', 251 ), 'M' ) );
		add_filter( 'query', $throw );
		$this->assertFalse( wp_mail( 'one@example.test', 'Storage', 'M' ) );
		remove_filter( 'query', $throw );

		$this->assertCount( 2, $this->sent );
		$this->assertSame( str_repeat( 'S', 251 ), $this->sent[0]['subject'] );
		$this->assertSame( 'Storage', $this->sent[1]['subject'] );
	}

	/**
	 * Omission counters hold a reason, a count and a time only; no mail content.
	 */
	public function test_counters_hold_no_payload(): void {
		wp_mail( 'secret-recipient@example.test', str_repeat( 'Secret subject ', 20 ), 'Secret body' );

		$encoded = (string) wp_json_encode( $this->candidate()->omissions->totals() );
		$this->assertStringNotContainsString( 'secret', strtolower( $encoded ) );
		$this->assertSame( array( 'subject_too_long' ), array_keys( $this->candidate()->omissions->totals() ) );
	}

	/**
	 * Array headers are stored joined with CRLF, exactly as wp_mail() reads them.
	 */
	public function test_array_headers_are_stored_faithfully(): void {
		wp_mail( 'one@example.test', 'S', 'M', array( 'Content-Type: text/html', 'Cc: two@example.test' ) );

		$this->assertSame( "Content-Type: text/html\r\nCc: two@example.test", $this->rows()[0]['headers'] );
		$this->assertSame( array(), $this->omission_counts() );
	}

	/**
	 * String attachments are expanded as wp_mail() expands them.
	 */
	public function test_string_attachments_are_stored(): void {
		$base = wp_get_upload_dir()['basedir'];
		$this->upload_file( '2026/01/a.pdf' );
		$this->upload_file( '2026/01/b.pdf' );

		wp_mail( 'one@example.test', 'S', 'M', '', "{$base}/2026/01/a.pdf\r\n{$base}/2026/01/b.pdf" );

		$row = $this->rows()[0];
		$this->assertSame( 'true', $row['attachments'] );
		$this->assertSame( '/2026/01/a.pdf,/2026/01/b.pdf', $row['attachments_file'] );
	}

	/**
	 * A failed insert is counted as insert_failed and mail still goes out.
	 */
	public function test_insert_failure_is_counted(): void {
		$break = static fn( string $query ): string => str_starts_with( $query, 'INSERT INTO `' . self::table() . '`' ) ? 'INSERT INTO `wml_parity_missing_table` VALUES (1)' : $query;
		add_filter( 'query', $break );

		$this->assertTrue( wp_mail( 'one@example.test', 'S', 'M' ) );

		remove_filter( 'query', $break );
		$this->assertSame( array(), $this->rows() );
		$this->assertSame( array( 'insert_failed' => 1 ), $this->omission_counts() );
	}

	/**
	 * An exception inside capture is counted; mail is unaffected.
	 */
	public function test_capture_error_never_reaches_mail(): void {
		global $wpdb;
		$throw = static function ( string $query ): string {
			if ( str_starts_with( $query, 'INSERT INTO `' . self::table() . '`' ) ) {
				throw new \RuntimeException( 'Synthetic storage failure' );
			}
			return $query;
		};
		add_filter( 'query', $throw );

		foreach ( array( false, true ) as $initial ) {
			$wpdb->suppress_errors( $initial );
			$this->assertTrue( wp_mail( 'one@example.test', 'S', 'M' ) );
			$this->assertSame( $initial, $wpdb->suppress_errors, 'Error suppression is restored after a throwing insert (review F9).' );
		}
		$wpdb->suppress_errors( false );

		remove_filter( 'query', $throw );
		$this->assertCount( 2, $this->sent );
		$this->assertSame( array( 'capture_error' => 2 ), $this->omission_counts() );
	}
}

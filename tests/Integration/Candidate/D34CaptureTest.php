<?php
/**
 * D34: every email is stored in full in `wml_emails`; v1 shows it in the v1.1.6 format.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Domain\Capture\Omission;

/**
 * Replaces the parity-change-d34 cases: v1.1.6 sanitized, cut or dropped what
 * it stored; the rebuilt runtime stores the raw values and applies the
 * v1.1.6 output format only in v1 responses (D37).
 *
 * @coversNothing
 * @group candidate
 * @group decision-d34
 */
final class D34CaptureTest extends CandidateTestCase {

	/**
	 * Boots capture and routes for every test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->runtime->boot_capture();
		$this->boot_rest();
	}

	/**
	 * The v1 list, newest first.
	 *
	 * @param array<string, mixed> $params Extra list parameters.
	 * @return list<array<string, mixed>>
	 */
	private function listed( array $params = array() ): array {
		return $this->post_json(
			'/wml/v1/wml_logs',
			array_merge(
				array(
					'pageIndex' => 0,
					'pageSize'  => 100,
				),
				$params
			)
		)->get_data()['data'];
	}

	/**
	 * A JSON column of a stored row.
	 *
	 * @param array<string, string|null> $row    Stored row.
	 * @param string                     $column Column.
	 * @return mixed
	 */
	private static function decoded( array $row, string $column ): mixed {
		return json_decode( (string) $row[ $column ], true );
	}

	/**
	 * Raw values are stored; v1 shows them as v1.1.6 did: subject sanitized,
	 * message through wp_kses, headers joined with CRLF.
	 */
	public function test_stored_raw_and_listed_in_v1_format(): void {
		$subject = "Hello <b>World</b>\n  again";
		$message = '<p>Hi</p><script>alert(1)</script><style>p{color:red}</style>';
		wp_mail( 'one@example.test,two@example.test', $subject, $message, "Content-Type: text/html\r\nX-Synthetic: 1" );

		$row = $this->stored()[0];
		$this->assertSame( array( 'one@example.test', 'two@example.test' ), self::decoded( $row, 'recipients' ) );
		$this->assertSame( $subject, $row['subject'] );
		$this->assertSame( $message, $row['message'] );
		$this->assertSame( array( 'Content-Type: text/html', 'X-Synthetic: 1' ), self::decoded( $row, 'headers' ) );
		$this->assertSame( array(), self::decoded( $row, 'attachments' ) );

		$item = $this->listed()[0];
		$this->assertSame( 'one@example.test, two@example.test', $item['to_email'] );
		$this->assertSame( 'Hello World again', $item['subject'] );
		$this->assertSame( self::legacy_kses( $message ), $item['message'] );
		$this->assertStringNotContainsString( '<script', $item['message'] );
		$this->assertSame( "Content-Type: text/html\r\nX-Synthetic: 1", $item['headers'] );
		$this->assertSame( 'false', $item['attachments'] );
		$this->assertSame( '', $item['files'] );
		$this->assertArrayNotHasKey( 'dataFile', $item );
		$this->assertMatchesRegularExpression( '#^\d{4}/\d{2}/\d{2} \d{2}:\d{2}:\d{2}$#', $item['sent_date'] );
	}

	/**
	 * Recipients are kept as passed, display names included; v1 joins them
	 * trimmed, and the to_email filter matches that form.
	 */
	public function test_recipients_are_kept_as_passed(): void {
		wp_mail( array( 'a@example.test', ' b@example.test ' ), 'S', 'M' );
		wp_mail( 'Jane Doe <jane@example.test>', 'S', 'M' );

		$rows = $this->stored();
		$this->assertSame( array( 'a@example.test', ' b@example.test ' ), self::decoded( $rows[0], 'recipients' ) );
		$this->assertSame( array( 'Jane Doe <jane@example.test>' ), self::decoded( $rows[1], 'recipients' ) );
		$this->assertSame( array( 'Jane Doe <jane@example.test>', 'a@example.test, b@example.test' ), array_column( $this->listed(), 'to_email' ) );

		$filter = static fn( string $operator, string $value ): array => array(
			'filter' => array(
				array(
					'key'      => 'to_email',
					'operator' => $operator,
					'value'    => $value,
				),
			),
		);
		$this->assertSame( array( 'Jane Doe <jane@example.test>' ), array_column( $this->listed( $filter( '=', 'Jane Doe <jane@example.test>' ) ), 'to_email' ) );
		$this->assertSame( array( 'Jane Doe <jane@example.test>' ), array_column( $this->listed( $filter( 'LIKE', 'Doe <jane' ) ), 'to_email' ) );
		$this->assertSame( array( 'a@example.test, b@example.test' ), array_column( $this->listed( $filter( '!=', 'Jane Doe <jane@example.test>' ) ), 'to_email' ) );
		$this->assertSame( array( 'a@example.test, b@example.test' ), array_column( $this->listed( $filter( 'NOT LIKE', 'jane' ) ), 'to_email' ) );
		$this->assertSame( array( 'a@example.test, b@example.test' ), array_column( $this->listed( $filter( 'LIKE', ' b@example' ) ), 'to_email' ) );
		$this->assertSame( array(), $this->listed( $filter( 'LIKE', 'test","' ) ), 'A value never matches across recipients.' );
	}

	/**
	 * Recipient equality matches the list form and the string form core
	 * splits, as typed; LIKE escapes JSON and wildcards. As in v1.1.6, "=" does
	 * not ignore spacing after commas that the stored recipients lack or have.
	 */
	public function test_recipient_filters_on_string_input(): void {
		wp_mail( 'x@example.test, y@example.test', 'S', 'M' );
		wp_mail( 'quote"100%@example.test', 'S', 'M' );
		wp_mail( array( 'p@example.test', 'q@example.test' ), 'S', 'M' );

		$filter = static fn( string $operator, string $value ): array => array(
			'filter' => array(
				array(
					'key'      => 'to_email',
					'operator' => $operator,
					'value'    => $value,
				),
			),
		);
		$this->assertSame( array( 'x@example.test, y@example.test' ), array_column( $this->listed( $filter( '=', 'x@example.test, y@example.test' ) ), 'to_email' ) );
		$this->assertSame( array(), $this->listed( $filter( '=', 'x@example.test,y@example.test' ) ) );
		$this->assertSame( array( 'p@example.test, q@example.test' ), array_column( $this->listed( $filter( '=', 'p@example.test, q@example.test' ) ), 'to_email' ) );
		$this->assertSame( array( 'p@example.test, q@example.test' ), array_column( $this->listed( $filter( '=', 'p@example.test,q@example.test' ) ), 'to_email' ) );
		$this->assertSame( array( 'quote"100%@example.test' ), array_column( $this->listed( $filter( 'LIKE', 'e"100%' ) ), 'to_email' ) );
		$this->assertSame( array(), $this->listed( $filter( 'LIKE', 'e"1000' ) ) );
	}

	/**
	 * Capture time is stored in UTC; v1 shows it, and filters the date range,
	 * in the site's time zone as v1.1.6 did with its local sent_date.
	 */
	public function test_time_is_utc_and_shown_in_site_time(): void {
		$original = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'Asia/Kolkata' );
		try {
			wp_mail( 'one@example.test', 'Now', 'M' );
			$created = (string) $this->stored()[0]['created_gmt'];
			$this->assertEqualsWithDelta( time(), (int) strtotime( $created . ' UTC' ), 5 );
			$item = $this->listed()[0];
			$this->assertSame( get_date_from_gmt( $created, 'Y/m/d H:i:s' ), $item['sent_date'] );
			$this->assertSame( 19800, (int) strtotime( str_replace( '/', '-', $item['sent_date'] ) . ' UTC' ) - (int) strtotime( $created . ' UTC' ) );

			$early  = $this->insert_row(
				array(
					'subject'   => 'Early',
					'sent_date' => '2026-03-10 01:30:00',
				)
			);
			$stored = $this->stored();
			$this->assertSame( '2026-03-09 20:00:00', end( $stored )['created_gmt'] );
			$day = static fn( string $date ): array => array(
				'startDate' => $date,
				'endDate'   => $date,
			);
			$this->assertSame( array( (string) $early ), array_column( $this->listed( $day( '2026-03-10' ) ), 'id' ) );
			$this->assertSame( array(), $this->listed( $day( '2026-03-09' ) ) );
		} finally {
			update_option( 'timezone_string', $original );
		}
	}

	/**
	 * An attachment outside uploads is stored exactly; v1 cannot name it, so
	 * it is not listed and the email is refused for replay.
	 */
	public function test_attachment_outside_uploads_is_stored_exactly(): void {
		wp_mail( 'one@example.test', 'S', 'M', '', array( '/tmp/generated/invoice.pdf' ) );

		$row = $this->stored()[0];
		$this->assertSame(
			array(
				array(
					'path' => '/tmp/generated/invoice.pdf',
					'name' => null,
				),
			),
			self::decoded( $row, 'attachments' )
		);
		$item = $this->listed()[0];
		$this->assertSame( 'true', $item['attachments'] );
		$this->assertSame( '', $item['files'] );
		$this->assertArrayNotHasKey( 'dataFile', $item );
		$this->assertSame(
			'File not found',
			$this->post_form(
				'/wml/v1/wml_logs/send_mail',
				array(
					'id'       => $item['id'],
					'type'     => 'resend',
					'to_email' => 'again@example.test',
				)
			)->get_data()
		);
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * Array headers are stored and shown, not lost.
	 */
	public function test_array_headers_are_stored(): void {
		wp_mail( 'one@example.test', 'S', 'M', array( 'Cc: two@example.test', 'X-A: 1' ) );

		$this->assertSame( array( 'Cc: two@example.test', 'X-A: 1' ), self::decoded( $this->stored()[0], 'headers' ) );
		$this->assertSame( "Cc: two@example.test\r\nX-A: 1", $this->listed()[0]['headers'] );
	}

	/**
	 * Subjects and recipient lists past the old column sizes are stored in full and listed.
	 */
	public function test_long_values_are_stored_in_full(): void {
		$to = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$to[] = "recipient{$i}@example.test";
		}
		$subject = str_repeat( 'S', 251 );

		$this->assertTrue( wp_mail( $to, $subject, 'M' ) );

		$this->assertCount( 1, $this->sent );
		$this->assertSame( $subject, $this->stored()[0]['subject'] );
		$item = $this->listed()[0];
		$this->assertSame( $subject, $item['subject'] );
		$this->assertSame( implode( ', ', $to ), $item['to_email'] );
		$this->assertSame( array(), $this->omission_counts() );
	}

	/**
	 * The review-reminder counter is incremented once per stored email, never
	 * for an email that could not be stored.
	 */
	public function test_review_reminder_counts_stored_emails(): void {
		$class = 'WPVibes\\WPMailLog\\Vendor\\WPVibes\\ReviewReminder\\ReviewReminder';
		if ( ! class_exists( $class, false ) ) {
			require_once dirname( __DIR__ ) . '/Parity/Fixtures/ReviewReminderDouble.php';
		}
		\WPVibes\WPMailLog\Vendor\WPVibes\ReviewReminder\ReviewReminder::$increments = array();

		$this->assertTrue( wp_mail( 'one@example.test', 'Stored', 'M' ) );
		$table = $this->runtime->table();
		$break = static fn( string $query ): string => str_starts_with( $query, 'INSERT INTO `' . $table . '`' ) ? 'INSERT INTO `wml_missing_table` VALUES (1)' : $query;
		add_filter( 'query', $break );
		try {
			$this->assertTrue( wp_mail( 'one@example.test', 'Refused', 'M' ) );
		} finally {
			remove_filter( 'query', $break );
		}

		$this->assertSame( array( array( 'wp-mail-log', 'emails_logged' ) ), \WPVibes\WPMailLog\Vendor\WPVibes\ReviewReminder\ReviewReminder::$increments );
		$this->assertSame( array( Omission::INSERT_FAILED => 1 ), $this->omission_counts() );
		$this->assertCount( 1, $this->stored() );
	}

	/**
	 * Capture runs after every lower-priority wp_mail callback (priority
	 * PHP_INT_MAX instead of 10), through the runtime's normal bootstrap.
	 */
	public function test_capture_runs_last(): void {
		$this->runtime->boot_admin();
		$counts = array();
		foreach ( array( 9, 11, PHP_INT_MAX - 1 ) as $priority ) {
			add_filter(
				'wp_mail',
				function ( array $atts ) use ( &$counts, $priority ): array {
					$counts[ $priority ] = count( $this->stored() );
					return $atts;
				},
				$priority
			);
		}

		$this->assertTrue( wp_mail( 'one@example.test', 'S', 'M' ) );

		$this->assertSame(
			array(
				9               => 0,
				11              => 0,
				PHP_INT_MAX - 1 => 0,
			),
			$counts
		);
		$this->assertCount( 1, $this->stored() );
	}
}

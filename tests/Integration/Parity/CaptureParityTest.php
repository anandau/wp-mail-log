<?php
/**
 * Parity: capture on the wp_mail filter.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Characterization of the legacy table.

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

/**
 * Pins what v1.1.6 stores for each wp_mail() call, and that mail is untouched.
 *
 * @coversNothing
 * @group parity
 * @group parity-1b
 */
class CaptureParityTest extends ParityTestCase {

	/**
	 * Boots capture for every test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->runtime->boot_capture();
	}

	/**
	 * Stored columns for a typical HTML email.
	 *
	 * @group parity-change-d34
	 */
	public function test_stored_row_format(): void {
		wp_mail(
			'one@example.test,two@example.test',
			"Hello <b>World</b>\n  again",
			'<p>Hi</p><script>alert(1)</script><style>p{color:red}</style>',
			"Content-Type: text/html\r\nX-Synthetic: 1"
		);

		$row = $this->rows()[0];
		$this->assertSame( 'one@example.test, two@example.test', $row['to_email'] );
		$this->assertSame( 'Hello World again', $row['subject'] );
		$this->assertSame( self::legacy_kses( '<p>Hi</p><script>alert(1)</script><style>p{color:red}</style>' ), $row['message'] );
		$this->assertStringStartsWith( '<p>Hi</p>', (string) $row['message'] );
		$this->assertStringNotContainsString( '<script', (string) $row['message'] );
		$this->assertStringEndsWith( '<style>p{color:red}</style>', (string) $row['message'] );
		$this->assertSame( "Content-Type: text/html\r\nX-Synthetic: 1", $row['headers'] );
		$this->assertSame( 'false', $row['attachments'] );
		$this->assertSame( '', $row['attachments_file'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $row['sent_date'] );
	}

	/**
	 * Recipients: arrays are joined, each address goes through sanitize_email,
	 * which mangles display names.
	 *
	 * @group parity-change-d34
	 */
	public function test_recipient_normalization(): void {
		wp_mail( array( 'a@example.test', ' b@example.test ' ), 'S', 'M' );
		wp_mail( 'Jane Doe <jane@example.test>', 'S', 'M' );

		$rows = $this->rows();
		$this->assertSame( 'a@example.test, b@example.test', $rows[0]['to_email'] );
		$this->assertSame( sanitize_email( 'Jane Doe <jane@example.test>' ), $rows[1]['to_email'] );
	}

	/**
	 * Timestamps: sent_date is site-local time, captured_gmt is UTC.
	 *
	 * @group parity-change-d34
	 */
	public function test_local_and_utc_timestamps(): void {
		$original = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'Asia/Kolkata' );
		wp_mail( 'one@example.test', 'S', 'M' );
		update_option( 'timezone_string', $original );

		$row  = $this->rows()[0];
		$diff = strtotime( (string) $row['sent_date'] ) - strtotime( (string) $row['captured_gmt'] );
		$this->assertEqualsWithDelta( 19800, $diff, 2 );
	}

	/**
	 * Attachments under uploads are stored relative to the uploads directory.
	 */
	public function test_attachment_inside_uploads(): void {
		$relative = $this->upload_file( '2026/01/invoice.pdf' );
		$path     = trailingslashit( wp_get_upload_dir()['basedir'] ) . $relative;

		wp_mail( 'one@example.test', 'S', 'M', '', array( $path ) );

		$row = $this->rows()[0];
		$this->assertSame( 'true', $row['attachments'] );
		$this->assertSame( '/2026/01/invoice.pdf', $row['attachments_file'] );
	}

	/**
	 * Lossy: attachment paths outside uploads are mangled.
	 *
	 * @group parity-change-d34
	 */
	public function test_attachment_outside_uploads_is_mangled(): void {
		wp_mail( 'one@example.test', 'S', 'M', '', array( '/tmp/generated/invoice.pdf' ) );

		$row = $this->rows()[0];
		$this->assertSame( 'true', $row['attachments'] );
		$this->assertSame( 'erated/invoice.pdf', $row['attachments_file'] );
	}

	/**
	 * Lossy: array headers are stored as an empty string.
	 *
	 * @group parity-change-d34
	 */
	public function test_array_headers_are_lost(): void {
		$this->setExpectedIncorrectUsage( 'wpdb::prepare' );

		wp_mail( 'one@example.test', 'S', 'M', array( 'Cc: two@example.test' ) );

		$rows = $this->rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( '', $rows[0]['headers'] );
	}

	/**
	 * Lossy: a subject over 250 characters is dropped without a report; mail still goes out.
	 *
	 * @group parity-change-d34
	 */
	public function test_overlong_subject_is_dropped(): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		$this->assertTrue( wp_mail( 'one@example.test', str_repeat( 'S', 251 ), 'M' ) );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( array(), $this->rows() );
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * Lossy: recipients over 100 characters are dropped without a report.
	 *
	 * @group parity-change-d34
	 */
	public function test_overlong_recipients_are_dropped(): void {
		global $wpdb;
		$to = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$to[] = "recipient{$i}@example.test";
		}
		$suppress = $wpdb->suppress_errors( true );
		$this->assertTrue( wp_mail( $to, 'S', 'M' ) );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( array(), $this->rows() );
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * The review-reminder counter: no-op while the prefixed class is absent (the
	 * development build has no vendor-prefixed directory); once it exists, one
	 * increment per stored row and none when the insert fails.
	 *
	 * Both cases live in one test because a class cannot be unloaded.
	 *
	 * @group parity-change-d34
	 */
	public function test_review_reminder_counter_is_conditional(): void {
		global $wpdb;
		$class = 'WPVibes\\WPMailLog\\Vendor\\WPVibes\\ReviewReminder\\ReviewReminder';
		if ( ! class_exists( $class, false ) ) {
			$this->assertTrue( wp_mail( 'one@example.test', 'Absent', 'M' ) );
			$this->assertCount( 1, $this->rows() );
			require_once __DIR__ . '/Fixtures/ReviewReminderDouble.php';
		}
		\WPVibes\WPMailLog\Vendor\WPVibes\ReviewReminder\ReviewReminder::$increments = array();

		$this->assertTrue( wp_mail( 'one@example.test', 'Stored', 'M' ) );
		$suppress = $wpdb->suppress_errors( true );
		$this->assertTrue( wp_mail( 'one@example.test', str_repeat( 'S', 251 ), 'M' ) );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( array( array( 'wp-mail-log', 'emails_logged' ) ), \WPVibes\WPMailLog\Vendor\WPVibes\ReviewReminder\ReviewReminder::$increments );
	}
}

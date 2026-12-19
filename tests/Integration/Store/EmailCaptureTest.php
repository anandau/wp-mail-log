<?php
/**
 * Capture into `{prefix}wml_emails` (D34, D31 B, D38).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom tables; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Integration\Store;

use WPVibes\WPMailLog\Application\Capture\EmailCaptureService;
use WPVibes\WPMailLog\Domain\Capture\Omission;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\OptionOmissionRecorder;

/**
 * Every email is stored in full and raw; an email that cannot be stored is
 * counted and still sent; the wp_mail arguments are never changed; the legacy
 * table is never written.
 *
 * @covers \WPVibes\WPMailLog\Application\Capture\EmailCaptureService
 * @covers \WPVibes\WPMailLog\Application\Capture\EmailRecordBuilder
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\OptionOmissionRecorder
 * @covers \WPVibes\WPMailLog\Bootstrap\StoreRuntime
 */
final class EmailCaptureTest extends StoreTestCase {

	/**
	 * Emails the old table could not hold are stored in full, raw, and sent unchanged.
	 */
	public function test_stores_every_email_in_full(): void {
		$this->seed_legacy();
		$this->provision();
		$before     = $this->legacy_snapshot();
		$recipients = array();
		for ( $i = 1; $i <= 50; $i++ ) {
			$recipients[] = "user{$i}@example.test";
		}
		$subject = str_repeat( 'Ünïcödé subject ', 40 ) . 'end';
		$message = '<p onclick="x()">Raw &amp; unsanitized</p><script>1</script>';
		$file    = $this->temp_file();

		$this->assertTrue(
			wp_mail(
				$recipients,
				$subject,
				$message,
				array( 'Content-Type: text/html', 'X-Synthetic: capture' ),
				array( 'Renamed invoice.pdf' => $file ),
				array( 'logo' => $file )
			)
		);

		$rows = self::rows( StoreSchema::EMAILS );
		$this->assertCount( 1, $rows );
		$row = $rows[0];
		$this->assertSame( $recipients, json_decode( (string) $row['recipients'], true ) );
		$this->assertSame( $subject, $row['subject'] );
		$this->assertSame( $message, $row['message'] );
		$this->assertSame( array( 'Content-Type: text/html', 'X-Synthetic: capture' ), json_decode( (string) $row['headers'], true ) );
		$this->assertSame(
			array(
				array(
					'path' => $file,
					'name' => 'Renamed invoice.pdf',
				),
			),
			json_decode( (string) $row['attachments'], true )
		);
		$this->assertSame(
			array(
				array(
					'cid'  => 'logo',
					'path' => $file,
				),
			),
			json_decode( (string) $row['embeds'], true )
		);
		$this->assertSame( 'captured', $row['origin'] );
		$this->assertNull( $row['legacy_id'] );
		$this->assertNull( $row['legacy_key'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', (string) $row['attempt_uuid'] );
		$this->assertSame( $this->store->request->request_id(), $row['request_id'] );
		$this->assertSame( '1', (string) $row['call_no'] );
		$this->assertContains( $row['source_type'], array( 'plugin', 'mu-plugin', 'theme', 'core', 'unknown' ) );
		$this->assertContains( $row['context'], array( 'cli', 'cron', 'rest', 'ajax', 'admin', 'frontend' ) );
		$this->assertEqualsWithDelta( time(), (int) strtotime( $row['created_gmt'] . ' UTC' ), 5 );

		$sent = $this->mailer()->get_sent();
		$this->assertNotFalse( $sent );
		$this->assertSame( $subject, $sent->subject, 'The email is sent unchanged.' );
		$this->assertSame( $before, $this->legacy_snapshot(), 'The legacy table is never written.' );
		$this->assertFalse( get_option( OptionOmissionRecorder::OPTION ) );
	}

	/**
	 * The filter returns exactly what it received and runs last.
	 */
	public function test_filter_returns_arguments_unchanged(): void {
		$this->provision();
		$atts = array(
			'to'          => 'a@example.test',
			'subject'     => 'S',
			'message'     => 'M',
			'headers'     => '',
			'attachments' => array(),
			'embeds'      => array(),
		);

		$this->assertSame( $atts, apply_filters( 'wp_mail', $atts ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$this->assertSame( 'not-an-array', $this->store->capture->on_wp_mail( 'not-an-array' ) );
		$this->assertSame( PHP_INT_MAX, has_filter( 'wp_mail', array( $this->store->capture, 'on_wp_mail' ) ) );
		$this->assertSame( PHP_INT_MAX, EmailCaptureService::PRIORITY );
		$this->assertSame( 1, $this->omission_count( Omission::CAPTURE_ERROR ) );
	}

	/**
	 * Calls in one request share the request ID and get increasing numbers,
	 * including calls whose logging fails.
	 */
	public function test_calls_are_numbered_within_the_request(): void {
		$this->provision();

		wp_mail( 'a@example.test', 'First', 'Body' );
		wp_mail( 'b@example.test', "Bad \xFF", 'Body' );
		wp_mail( 'c@example.test', 'Third', 'Body' );

		$rows = self::rows( StoreSchema::EMAILS );
		$this->assertSame( array( 'First', 'Third' ), array_column( $rows, 'subject' ) );
		$this->assertSame( array( '1', '3' ), array_map( 'strval', array_column( $rows, 'call_no' ) ) );
		$this->assertSame( array_fill( 0, 2, $this->store->request->request_id() ), array_column( $rows, 'request_id' ) );
		$this->assertSame( 1, $this->omission_count( Omission::ENCODING_UNSUPPORTED ) );
	}

	/**
	 * Before the store is ready the email is counted and sent; nothing is created on the mail path.
	 */
	public function test_unready_store_counts_and_still_sends(): void {
		$this->seed_legacy();
		$before = $this->legacy_snapshot();

		$this->assertTrue( wp_mail( 'a@example.test', 'Not ready', 'Body' ) );

		$this->assertNotFalse( $this->mailer()->get_sent() );
		$this->assertFalse( self::exists( self::table( StoreSchema::EMAILS ) ) );
		$this->assertSame( 1, $this->omission_count( Omission::STORAGE_NOT_READY ) );
		$this->assertSame( $before, $this->legacy_snapshot() );
	}

	/**
	 * A refused insert is counted as insert_failed and the email is still sent.
	 */
	public function test_refused_insert_is_counted(): void {
		$this->provision();
		$table  = self::table( StoreSchema::EMAILS );
		$breaks = static fn( string $query ): string => str_starts_with( $query, "INSERT INTO `{$table}`" ) ? 'INSERT INTO wml_missing_table_for_test VALUES (1)' : $query;
		add_filter( 'query', $breaks );

		$sent = wp_mail( 'a@example.test', 'Refused', 'Body' );
		remove_filter( 'query', $breaks );

		$this->assertTrue( $sent );
		$this->assertSame( array(), self::rows( StoreSchema::EMAILS ) );
		$this->assertSame( 1, $this->omission_count( Omission::INSERT_FAILED ) );
	}

	/**
	 * Omission counts are a non-autoloaded option holding counts and times only.
	 */
	public function test_omission_option_holds_counts_only(): void {
		global $wpdb;
		wp_mail( 'secret-recipient@example.test', 'Secret subject', 'Secret body' );
		wp_mail( 'secret-recipient@example.test', 'Secret subject', 'Secret body' );

		$stored = get_option( OptionOmissionRecorder::OPTION );
		$this->assertIsArray( $stored );
		$this->assertSame( array( Omission::STORAGE_NOT_READY ), array_keys( $stored ) );
		$this->assertSame( 2, $stored[ Omission::STORAGE_NOT_READY ]['count'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $stored[ Omission::STORAGE_NOT_READY ]['last_gmt'] );
		$this->assertStringNotContainsString( 'Secret', (string) wp_json_encode( $stored ) );
		$autoload = (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", OptionOmissionRecorder::OPTION ) );
		$this->assertContains( $autoload, array( 'no', 'off', 'auto-off' ) );
	}

	/**
	 * Documented limit (D34): a callback registered later at PHP_INT_MAX runs
	 * after capture, so its change is sent but not recorded.
	 */
	public function test_later_equal_priority_mutator_is_not_recorded(): void {
		$this->provision();
		$mutator = static function ( array $atts ): array {
			$atts['subject'] = 'Changed after capture';
			return $atts;
		};
		add_filter( 'wp_mail', $mutator, PHP_INT_MAX );

		wp_mail( 'a@example.test', 'Original', 'Body' );
		remove_filter( 'wp_mail', $mutator, PHP_INT_MAX );

		$this->assertSame( 'Original', self::rows( StoreSchema::EMAILS )[0]['subject'] );
		$sent = $this->mailer()->get_sent();
		$this->assertNotFalse( $sent );
		$this->assertSame( 'Changed after capture', $sent->subject );
	}

	/**
	 * A 10 MB body is stored byte for byte.
	 */
	public function test_10_mb_body_is_stored_exactly(): void {
		$this->provision();
		$body = str_repeat( "Ünïcödé line ✓ 0123456789\n", (int) ceil( 10 * 1024 * 1024 / 30 ) );

		$this->assertTrue( wp_mail( 'a@example.test', 'Large', $body ) );

		$stored = self::rows( StoreSchema::EMAILS )[0]['message'];
		$this->assertSame( strlen( $body ), strlen( (string) $stored ) );
		$this->assertSame( hash( 'sha256', $body ), hash( 'sha256', (string) $stored ) );
	}

	/**
	 * First request after an update: mail before init is counted, mail after
	 * the init trigger is logged; nothing is created on the mail path.
	 */
	public function test_mail_before_init_in_the_first_request_after_an_update(): void {
		$this->assertFalse( $this->store->provisioner->is_recorded() );

		wp_mail( 'a@example.test', 'During plugins_loaded', 'Body' );
		$this->assertFalse( self::exists( self::table( StoreSchema::EMAILS ) ) );

		$this->store->provisioner->forget();
		$this->store->maintenance->provision_if_needed();
		wp_mail( 'a@example.test', 'After init', 'Body' );

		$this->assertSame( 1, $this->omission_count( Omission::STORAGE_NOT_READY ) );
		$this->assertSame( array( 'After init' ), array_column( self::rows( StoreSchema::EMAILS ), 'subject' ) );
	}

	/**
	 * A restored database without the tables but with the version option: mail
	 * is counted until the hourly run recreates the tables.
	 */
	public function test_restored_database_without_tables(): void {
		global $wpdb;
		$this->provision();
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::table( StoreSchema::EMAILS ) ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', self::table( StoreSchema::FAILURES ) ) );
		$this->store->provisioner->forget();

		$this->store->maintenance->provision_if_needed();
		$this->assertTrue( wp_mail( 'a@example.test', 'Before hourly run', 'Body' ) );
		$this->assertSame( 1, $this->omission_count( Omission::STORAGE_NOT_READY ) );

		$this->store->maintenance->run();
		$this->store->provisioner->forget();
		wp_mail( 'a@example.test', 'After hourly run', 'Body' );

		$this->assertSame( array( 'After hourly run' ), array_column( self::rows( StoreSchema::EMAILS ), 'subject' ) );
	}

	/**
	 * Count recorded for a reason.
	 *
	 * @param string $reason Omission reason.
	 */
	private function omission_count( string $reason ): int {
		return $this->store->omissions->totals()[ $reason ]['count'] ?? 0;
	}

	/**
	 * A synthetic file outside uploads.
	 */
	private function temp_file(): string {
		$file = (string) wp_tempnam( 'wml-capture' );
		file_put_contents( $file, 'synthetic' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.

		return $file;
	}
}

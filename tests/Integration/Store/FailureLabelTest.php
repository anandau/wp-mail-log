<?php
/**
 * The D38 "Failed" label rule through the full runtime (docs/PHASE_1C_STORAGE.md, D38 tests).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom tables; the object cache does not apply.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core mail hooks, fired as core or another plugin would.

namespace WPVibes\WPMailLog\Tests\Integration\Store;

use RuntimeException;
use WP_Error;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;

/**
 * Label rule: an email is labelled "Failed" by a failure when both share the
 * request ID and the email's call_no equals the failure's open_call > 0.
 * Otherwise a failure is a request-level marker (or panel only). Fake
 * transport only; every case asserts the stored rows and the wp_mail() result.
 *
 * @covers \WPVibes\WPMailLog\Application\Capture\MailEventObserver
 * @covers \WPVibes\WPMailLog\Application\Capture\EmailCaptureService
 * @covers \WPVibes\WPMailLog\Application\Capture\RequestContext
 */
final class FailureLabelTest extends StoreTestCase {

	/**
	 * One email that fails is labelled.
	 */
	public function test_single_failing_email_is_labelled(): void {
		$this->provision();
		$this->mailer()->script = array( false );

		$this->assertFalse( wp_mail( 'a@example.test', 'Only', 'Body' ) );

		$this->assertSame( array( array( 'Only' ) ), $this->labels() );
	}

	/**
	 * A failure fired before any capture is panel-only.
	 */
	public function test_failure_before_any_capture_is_panel_only(): void {
		$this->provision();
		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'Early' ) );
		wp_mail( 'a@example.test', 'Later, sent fine', 'Body' );

		$failures = self::rows( StoreSchema::FAILURES );
		$this->assertSame( '0', (string) $failures[0]['open_call'] );
		$this->assertSame( array( array() ), $this->labels() );
	}

	/**
	 * A pre_wp_mail short-circuit, then a direct failure: no label.
	 */
	public function test_short_circuit_then_direct_failure(): void {
		$this->provision();
		$takeover = static fn(): bool => true;
		add_filter( 'pre_wp_mail', $takeover );
		$this->assertTrue( wp_mail( 'a@example.test', 'Taken over', 'Body' ) );
		remove_filter( 'pre_wp_mail', $takeover );

		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'Direct' ) );

		$this->assertSame( array( array() ), $this->labels() );
	}

	/**
	 * Documented residual case, pinned: a send aborted by another plugin's
	 * exception leaves its call open, so a later direct failure labels it.
	 */
	public function test_aborted_send_then_direct_failure_is_the_residual_case(): void {
		$this->provision();
		$abort = static function (): void {
			throw new RuntimeException( 'Another plugin aborts the send' );
		};
		add_action( 'phpmailer_init', $abort );
		try {
			wp_mail( 'a@example.test', 'Aborted', 'Body' );
			$this->fail( 'The exception should escape wp_mail().' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Another plugin aborts the send', $e->getMessage() );
		}
		remove_action( 'phpmailer_init', $abort );

		$this->assertSame( 1, $this->store->request->open_call() );
		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'Unrelated' ) );

		$this->assertSame( array( array( 'Aborted' ) ), $this->labels(), 'Known limit (D38 residual), documented in the readme.' );
	}

	/**
	 * F11: A's logging fails, A genuinely fails, B is logged and succeeds: B is not labelled.
	 */
	public function test_f11_unlogged_failure_does_not_label_the_next_email(): void {
		$this->provision();
		$this->break_insert_of( 'Unlogged A' );

		$this->mailer()->script = array( false, true );
		$this->assertFalse( wp_mail( 'a@example.test', 'Unlogged A', 'Body' ) );
		$this->assertTrue( wp_mail( 'b@example.test', 'Logged B', 'Body' ) );

		$this->assertSame( array( 'Logged B' ), array_column( self::rows( StoreSchema::EMAILS ), 'subject' ) );
		$this->assertSame( '1', (string) self::rows( StoreSchema::FAILURES )[0]['open_call'] );
		$this->assertSame( array( array() ), $this->labels(), 'B gets the request marker only.' );
		$this->assertSame( 1, $this->markers_for( 'Logged B' ) );
	}

	/**
	 * F11: A and B logged, A fails, B succeeds, A deleted: B is not labelled.
	 */
	public function test_f11_deleting_the_failed_email_labels_nothing(): void {
		global $wpdb;
		$this->provision();
		$this->mailer()->script = array( false, true );

		$this->assertFalse( wp_mail( 'a@example.test', 'Failed A', 'Body' ) );
		$this->assertTrue( wp_mail( 'b@example.test', 'Sent B', 'Body' ) );
		$this->assertSame( array( array( 'Failed A' ) ), $this->labels() );

		$wpdb->delete( self::table( StoreSchema::EMAILS ), array( 'subject' => 'Failed A' ) );

		$this->assertSame( array( array() ), $this->labels() );
	}

	/**
	 * The rule never looks at time: both F11 cases hold with identical timestamps.
	 */
	public function test_f11_cases_with_identical_timestamps(): void {
		global $wpdb;
		$this->provision();
		$this->mailer()->script = array( false, true );
		wp_mail( 'a@example.test', 'Failed A', 'Body' );
		wp_mail( 'b@example.test', 'Sent B', 'Body' );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET created_gmt = '2026-12-19 10:00:00'", self::table( StoreSchema::EMAILS ) ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET failed_gmt = '2026-12-19 10:00:00'", self::table( StoreSchema::FAILURES ) ) );

		$this->assertSame( array( array( 'Failed A' ) ), $this->labels() );
		$wpdb->delete( self::table( StoreSchema::EMAILS ), array( 'subject' => 'Failed A' ) );
		$this->assertSame( array( array() ), $this->labels() );
	}

	/**
	 * F11 unlogged-A sequence with identical timestamps: B is still not labelled.
	 */
	public function test_f11_unlogged_a_with_identical_timestamps(): void {
		global $wpdb;
		$this->provision();
		$this->break_insert_of( 'Unlogged A' );

		$this->mailer()->script = array( false, true );
		$this->assertFalse( wp_mail( 'a@example.test', 'Unlogged A', 'Body' ) );
		$this->assertTrue( wp_mail( 'b@example.test', 'Logged B', 'Body' ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET created_gmt = '2026-12-19 10:00:00'", self::table( StoreSchema::EMAILS ) ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET failed_gmt = '2026-12-19 10:00:00'", self::table( StoreSchema::FAILURES ) ) );

		$this->assertSame( array( 'Logged B' ), array_column( self::rows( StoreSchema::EMAILS ), 'subject' ) );
		$this->assertSame( '1', (string) self::rows( StoreSchema::FAILURES )[0]['open_call'] );
		$this->assertSame( array( array() ), $this->labels() );
		$this->assertSame( 1, $this->markers_for( 'Logged B' ) );
	}

	/**
	 * F12 with call 65,536's capture failing: nothing is labelled and its failure is panel-only.
	 */
	public function test_f12_boundary_with_failed_capture(): void {
		$this->provision();
		for ( $i = 1; $i <= 65533; $i++ ) {
			$this->store->request->begin_call();
		}
		$this->store->request->close();
		$this->break_insert_of( 'Call 65536' );

		$this->mailer()->script = array( true, true, false, true );
		$this->assertTrue( wp_mail( 'a@example.test', 'Call 65534', 'Body' ) );
		$this->assertTrue( wp_mail( 'a@example.test', 'Call 65535', 'Body' ) );
		$this->assertFalse( wp_mail( 'a@example.test', 'Call 65536', 'Body' ) );
		$this->assertTrue( wp_mail( 'a@example.test', 'Call 65537', 'Body' ) );

		$rows = self::rows( StoreSchema::EMAILS );
		$this->assertSame( array( 'Call 65534', 'Call 65535', 'Call 65537' ), array_column( $rows, 'subject' ) );
		$this->assertSame( array( '65534', '65535', '0' ), array_map( 'strval', array_column( $rows, 'call_no' ) ) );
		$this->assertSame( '0', (string) self::rows( StoreSchema::FAILURES )[0]['open_call'] );
		$this->assertSame( array( array() ), $this->labels() );
		$this->assertSame( 1, $this->store->omissions->totals()['insert_failed']['count'] ?? 0 );
	}

	/**
	 * F12: calls 65,534–65,537; 65,535 succeeds, 65,536 fails. 65,535 is never
	 * labelled; 65,536 (call_no 0) gets a marker only, logged or deleted.
	 */
	public function test_f12_call_number_boundary(): void {
		global $wpdb;
		$this->provision();
		for ( $i = 1; $i <= 65533; $i++ ) {
			$this->store->request->begin_call();
		}
		$this->store->request->close();
		$this->mailer()->script = array( true, true, false, true );

		$this->assertTrue( wp_mail( 'a@example.test', 'Call 65534', 'Body' ) );
		$this->assertTrue( wp_mail( 'a@example.test', 'Call 65535', 'Body' ) );
		$this->assertFalse( wp_mail( 'a@example.test', 'Call 65536', 'Body' ) );
		$this->assertTrue( wp_mail( 'a@example.test', 'Call 65537', 'Body' ) );

		$rows = self::rows( StoreSchema::EMAILS );
		$this->assertSame( array( '65534', '65535', '0', '0' ), array_map( 'strval', array_column( $rows, 'call_no' ) ) );
		$this->assertSame( '0', (string) self::rows( StoreSchema::FAILURES )[0]['open_call'] );
		$this->assertSame( array( array() ), $this->labels() );
		$this->assertSame( 1, $this->markers_for( 'Call 65536' ) );

		$wpdb->delete( self::table( StoreSchema::EMAILS ), array( 'subject' => 'Call 65536' ) );
		$this->assertSame( array( array() ), $this->labels() );
	}

	/**
	 * Nested send from inside A's send: B succeeds and clears the open call, so
	 * A's later failure is a marker, not a label.
	 */
	public function test_nested_send_inside_a_send(): void {
		$this->provision();
		$nested = function (): void {
			static $done = false;
			if ( ! $done ) {
				$done = true;
				$this->assertTrue( wp_mail( 'b@example.test', 'Nested B', 'Body' ) );
			}
		};
		add_action( 'phpmailer_init', $nested );
		// postSend order: B (nested) first, then A.
		$this->mailer()->script = array( true, false );

		$this->assertFalse( wp_mail( 'a@example.test', 'Outer A', 'Body' ) );
		remove_action( 'phpmailer_init', $nested );

		$this->assertSame( array( 'Outer A', 'Nested B' ), array_column( self::rows( StoreSchema::EMAILS ), 'subject' ) );
		$this->assertSame( array( array() ), $this->labels() );
		$this->assertSame( 1, $this->markers_for( 'Outer A' ) );
	}

	/**
	 * Nested send from a failure handler: A is labelled (its failure is stored
	 * first), B is logged as the next call and not labelled.
	 */
	public function test_nested_send_from_a_failure_handler(): void {
		$this->provision();
		$handler = function (): void {
			static $done = false;
			if ( ! $done ) {
				$done = true;
				$this->assertTrue( wp_mail( 'admin@example.test', 'Alert B', 'Body' ) );
			}
		};
		add_action( 'wp_mail_failed', $handler );
		$this->mailer()->script = array( false, true );

		$this->assertFalse( wp_mail( 'a@example.test', 'Failing A', 'Body' ) );
		remove_action( 'wp_mail_failed', $handler );

		$this->assertSame( array( array( 'Failing A' ) ), $this->labels() );
		$this->assertSame( array( '1', '2' ), array_map( 'strval', array_column( self::rows( StoreSchema::EMAILS ), 'call_no' ) ) );
	}

	/**
	 * More than 100 failures in one request: the newest 100 are kept and only
	 * those can mark emails (D32 retention).
	 */
	public function test_request_with_more_than_100_failures(): void {
		$this->provision();
		for ( $i = 0; $i < 101; $i++ ) {
			do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'Burst' ) );
		}

		$this->assertSame( 100, $this->count_failures() );
		$this->assertCount( 100, $this->store->failures->newest() );
	}

	/**
	 * Makes the email INSERT for one subject fail (the database refuses it).
	 *
	 * @param string $subject Subject whose capture fails.
	 */
	private function break_insert_of( string $subject ): void {
		$table = self::table( StoreSchema::EMAILS );
		add_filter(
			'query',
			static fn( string $query ): string => str_starts_with( $query, "INSERT INTO `{$table}`" ) && str_contains( $query, "'{$subject}'" ) ? 'INSERT INTO wml_missing_table_for_test VALUES (1)' : $query
		);
	}

	/**
	 * Labelled subjects per stored failure, in failure order.
	 *
	 * @return list<list<string>>
	 */
	private function labels(): array {
		return array_map( fn( array $failure ): array => $this->labelled_failed( $failure ), self::rows( StoreSchema::FAILURES ) );
	}

	/**
	 * Request markers an email gets: stored failures from its request.
	 *
	 * @param string $subject Email subject.
	 */
	private function markers_for( string $subject ): int {
		$emails = array_values( array_filter( self::rows( StoreSchema::EMAILS ), static fn( array $row ): bool => $row['subject'] === $subject ) );
		if ( array() === $emails ) {
			return 0;
		}

		return count( array_filter( self::rows( StoreSchema::FAILURES ), static fn( array $row ): bool => $row['request_id'] === $emails[0]['request_id'] ) );
	}
}

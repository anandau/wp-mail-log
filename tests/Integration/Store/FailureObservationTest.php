<?php
/**
 * Observed failures and the open call (D32, D38).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom tables; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Integration\Store;

use WP_Error;
use WPVibes\WPMailLog\Application\Capture\MailEventObserver;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\FailureStore;

/**
 * A failure stores an allowlisted code, a time, the request ID and the open
 * call; the "Failed" label rule (email call_no == failure open_call > 0 in the
 * same request) holds only for the email whose send was in progress.
 *
 * @covers \WPVibes\WPMailLog\Application\Capture\MailEventObserver
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\FailureStore
 */
final class FailureObservationTest extends StoreTestCase {

	/**
	 * A transport failure is linked to the email whose send failed, not to the others.
	 */
	public function test_failure_is_linked_to_the_open_call(): void {
		$this->provision();
		$this->mailer()->script = array( true, false, true );

		$this->assertTrue( wp_mail( 'a@example.test', 'One', 'Body' ) );
		$this->assertFalse( wp_mail( 'b@example.test', 'Two', 'Body' ) );
		$this->assertTrue( wp_mail( 'c@example.test', 'Three', 'Body' ) );

		$failures = self::rows( StoreSchema::FAILURES );
		$this->assertCount( 1, $failures );
		$this->assertSame( 'wp_mail_failed', $failures[0]['failure_code'] );
		$this->assertSame( $this->store->request->request_id(), $failures[0]['request_id'] );
		$this->assertSame( array( 'Two' ), $this->labelled_failed( $failures[0] ) );
		$this->assertSame( 0, $this->store->request->open_call() );
	}

	/**
	 * A failure reported after a successful send is a request-level marker only.
	 */
	public function test_unrelated_failure_after_success_labels_nothing(): void {
		$this->provision();

		$this->assertTrue( wp_mail( 'a@example.test', 'Sent fine', 'Body' ) );
		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'Unrelated error from another plugin' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired as another plugin would.

		$failures = self::rows( StoreSchema::FAILURES );
		$this->assertCount( 1, $failures );
		$this->assertSame( '0', (string) $failures[0]['open_call'] );
		$this->assertSame( array(), $this->labelled_failed( $failures[0] ) );
	}

	/**
	 * When another plugin sends the mail (pre_wp_mail), the call is closed.
	 */
	public function test_short_circuited_send_closes_the_call(): void {
		$this->provision();
		$takeover = static fn(): bool => true;
		add_filter( 'pre_wp_mail', $takeover );

		$this->assertTrue( wp_mail( 'a@example.test', 'Sent by another plugin', 'Body' ) );
		remove_filter( 'pre_wp_mail', $takeover );

		$this->assertSame( 0, $this->store->request->open_call() );
		$this->assertCount( 1, self::rows( StoreSchema::EMAILS ) );
	}

	/**
	 * No message, address or path from the error is ever stored.
	 */
	public function test_error_text_is_never_stored(): void {
		$this->provision();
		$this->mailer()->script = array( false );

		wp_mail( 'recipient@example.test', 'Fails', 'Body' );

		$stored = (string) wp_json_encode( self::rows( StoreSchema::FAILURES ) );
		$this->assertStringNotContainsString( 'example.test', $stored );
		$this->assertStringNotContainsString( '/var/secret', $stored );
		$this->assertStringNotContainsString( 'SMTP', $stored );
	}

	/**
	 * Without a ready store nothing is stored, and the call still closes.
	 */
	public function test_unready_store_stores_no_failure(): void {
		$this->mailer()->script = array( false );

		$this->assertFalse( wp_mail( 'a@example.test', 'Fails', 'Body' ) );

		$this->assertFalse( self::exists( self::table( StoreSchema::FAILURES ) ) );
		$this->assertSame( 0, $this->store->request->open_call() );
	}

	/**
	 * Only allowlisted codes are produced.
	 */
	public function test_failure_codes_are_allowlisted(): void {
		$with = static fn( mixed $code ): WP_Error => new WP_Error( 'wp_mail_failed', 'x', array( 'phpmailer_exception_code' => $code ) );

		$this->assertSame( 'phpmailer_0', MailEventObserver::code( $with( 0 ) ) );
		$this->assertSame( 'phpmailer_2', MailEventObserver::code( $with( 2 ) ) );
		$this->assertSame( 'wp_mail_failed', MailEventObserver::code( $with( 42 ) ) );
		$this->assertSame( 'wp_mail_failed', MailEventObserver::code( $with( '2' ) ) );
		$this->assertSame( 'wp_mail_failed', MailEventObserver::code( new WP_Error( 'wp_mail_failed', 'x' ) ) );
		$this->assertSame( 'other', MailEventObserver::code( new WP_Error( 'custom_code', 'x' ) ) );
		$this->assertSame( 'other', MailEventObserver::code( 'not an error' ) );
		$this->assertSame( FailureStore::CODES, array( 'phpmailer_0', 'phpmailer_1', 'phpmailer_2', 'wp_mail_failed', 'other' ) );
	}

	/**
	 * Each insert prunes to the newest 100; maintenance prunes up to 1,000 per run.
	 */
	public function test_pruning_keeps_the_newest_100(): void {
		$this->provision();
		$this->seed_failures( 150 );

		$this->assertTrue( $this->store->failures->record( 'other', gmdate( 'Y-m-d H:i:s' ), str_repeat( 'b', 32 ), 0 ) );
		$this->assertSame( 100, $this->count_failures() );
		$newest = $this->store->failures->newest();
		$this->assertCount( 100, $newest );
		$this->assertSame( str_repeat( 'b', 32 ), $newest[0]['request_id'] );

		$this->seed_failures( 1200 );
		$this->store->maintenance->run();
		$this->assertSame( 300, $this->count_failures() );
		$this->store->maintenance->run();
		$this->assertSame( 100, $this->count_failures() );
	}

	/**
	 * Subjects of the emails the "Failed" label rule selects for a failure.
	 *
	 * @param array<string, mixed> $failure Failure row.
	 * @return list<string>
	 */
	private function labelled_failed( array $failure ): array {
		$open = (int) $failure['open_call'];
		$out  = array();
		foreach ( self::rows( StoreSchema::EMAILS ) as $email ) {
			if ( $open > 0 && $email['request_id'] === $failure['request_id'] && (int) $email['call_no'] === $open ) {
				$out[] = (string) $email['subject'];
			}
		}

		return $out;
	}

	/**
	 * Inserts synthetic failure rows directly.
	 *
	 * @param int $count Rows.
	 */
	private function seed_failures( int $count ): void {
		global $wpdb;
		$values = implode( ',', array_fill( 0, $count, "('other', '2026-12-19 00:00:00', '" . str_repeat( 'a', 32 ) . "', 0)" ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Constant synthetic values.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (failure_code, failed_gmt, request_id, open_call) VALUES ', self::table( StoreSchema::FAILURES ) ) . $values );
	}

	/**
	 * Rows in the failure table.
	 */
	private function count_failures(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table( StoreSchema::FAILURES ) ) );
	}
}

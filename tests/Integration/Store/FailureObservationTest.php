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
	 * Each code is stored; translated and custom message text never is.
	 */
	public function test_each_code_is_stored_without_message_text(): void {
		$this->provision();
		$errors = array(
			new WP_Error( 'wp_mail_failed', 'Message non envoyé à secret@example.test', array( 'phpmailer_exception_code' => 0 ) ),
			new WP_Error( 'wp_mail_failed', 'SMTP connect() failed /etc/secret', array( 'phpmailer_exception_code' => 1 ) ),
			new WP_Error( 'wp_mail_failed', 'Critical', array( 'phpmailer_exception_code' => 2 ) ),
			new WP_Error( 'wp_mail_failed', 'Custom message from a filter' ),
			new WP_Error( 'smtp_plugin_error', 'API key sk-secret rejected' ),
		);
		foreach ( $errors as $error ) {
			do_action( 'wp_mail_failed', $error ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		}

		$rows = self::rows( StoreSchema::FAILURES );
		$this->assertSame( array( 'phpmailer_0', 'phpmailer_1', 'phpmailer_2', 'wp_mail_failed', 'other' ), array_column( $rows, 'failure_code' ) );
		$this->assertSame( array( 'failure_id', 'failure_code', 'failed_gmt', 'request_id', 'open_call' ), array_keys( $rows[0] ) );
		$stored = (string) wp_json_encode( $rows );
		foreach ( array( 'secret', 'envoy', 'SMTP', 'Custom', 'Critical', 'sk-' ) as $text ) {
			$this->assertStringNotContainsString( $text, $stored );
		}
	}

	/**
	 * The 101st insert removes exactly the oldest row.
	 */
	public function test_the_101st_insert(): void {
		global $wpdb;
		$this->provision();
		$this->seed_failures( 100 );
		$oldest = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(failure_id) FROM %i', self::table( StoreSchema::FAILURES ) ) );

		$this->assertTrue( $this->store->failures->record( 'other', gmdate( 'Y-m-d H:i:s' ), str_repeat( 'c', 32 ), 0 ) );

		$this->assertSame( 100, $this->count_failures() );
		$this->assertSame( $oldest + 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(failure_id) FROM %i', self::table( StoreSchema::FAILURES ) ) ) );
	}

	/**
	 * ID gaps: the cutoff comes from actual rows, never from id arithmetic.
	 */
	public function test_id_gaps_keep_the_newest_100_rows(): void {
		global $wpdb;
		$this->provision();
		$this->seed_failures( 300 );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE MOD(failure_id, 3) = 0', self::table( StoreSchema::FAILURES ) ) );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i AUTO_INCREMENT = 100000', self::table( StoreSchema::FAILURES ) ) );
		$expected = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT failure_id FROM %i ORDER BY failure_id DESC LIMIT 99', self::table( StoreSchema::FAILURES ) ) ) );

		$this->assertTrue( $this->store->failures->record( 'other', gmdate( 'Y-m-d H:i:s' ), str_repeat( 'c', 32 ), 0 ) );
		$this->store->maintenance->run();

		$kept = array_column( $this->store->failures->newest(), 'failure_id' );
		$this->assertSame( 100, $this->count_failures() );
		$this->assertSame( 100000, $kept[0] );
		$this->assertSame( $expected, array_slice( $kept, 1 ) );
	}

	/**
	 * Controlled interleaving inside record(): another connection's complete
	 * insert and prune run between this connection's INSERT and its prune.
	 * The newest rows are always kept and the table converges on 100.
	 */
	public function test_writer_interleaved_inside_record(): void {
		$this->provision();
		$first  = self::second_connection();
		$second = self::second_connection();
		$a      = new FailureStore( $first );
		$b      = new FailureStore( $second );
		$table  = self::table( StoreSchema::FAILURES );
		$state  = (object) array(
			'armed' => false,
			'n'     => 0,
		);
		add_filter(
			'query',
			static function ( string $query ) use ( $b, $table, $state ): string {
				if ( $state->armed && str_starts_with( $query, "DELETE FROM `{$table}`" ) ) {
					$state->armed = false; // B's own prune passes through.
					$b->record( 'other', gmdate( 'Y-m-d H:i:s' ), sprintf( 'b%031x', $state->n ), 0 );
				}

				return $query;
			}
		);

		for ( $state->n = 0; $state->n < 75; $state->n++ ) {
			$state->armed = true;
			$this->assertTrue( $a->record( 'other', gmdate( 'Y-m-d H:i:s' ), sprintf( 'a%031x', $state->n ), 0 ) );
			$this->assertFalse( $state->armed, 'B ran inside A\'s record().' );
		}

		$ids    = array_map( 'intval', (array) $first->get_col( $first->prepare( 'SELECT failure_id FROM %i ORDER BY failure_id DESC', $table ) ) );
		$newest = $b->newest();
		$this->assertCount( 100, $ids );
		$this->assertSame( $ids, array_column( $newest, 'failure_id' ) );
		$this->assertSame( sprintf( 'b%031x', 74 ), $newest[0]['request_id'] );
		$this->assertSame( sprintf( 'a%031x', 74 ), $newest[1]['request_id'] );
		$this->assertSame( sprintf( 'a%031x', 25 ), $newest[99]['request_id'] );
	}

	/**
	 * Overlapping statements, made deterministic. A third connection holds the
	 * oldest row, so a maintenance prune sent asynchronously on connection A is
	 * provably still running (process list) when connection B sends its
	 * failure INSERT, also asynchronously. The approved prune's subquery is a
	 * locking read under REPEATABLE READ, so B's INSERT waits for the prune
	 * instead of being lost; once the lock is released both complete, the new
	 * row is the newest, and bounded runs recover to 100.
	 */
	public function test_overlapping_prune_and_insert(): void {
		$this->provision();
		$table  = self::table( StoreSchema::FAILURES );
		$first  = self::second_connection();
		$second = self::second_connection();
		$holder = self::second_connection();
		$this->seed_failures( 10000, $first );
		$this->seed_failures( 10000, $first );
		$b      = new FailureStore( $second );
		$prune  = $this->statement_of( new FailureStore( $first ), 'DELETE', static fn( FailureStore $store ) => $store->prune( FailureStore::PRUNE_ON_MAINTENANCE ) );
		$insert = $this->statement_of( $b, 'INSERT', static fn( FailureStore $store ) => $store->record( 'other', '2026-12-19 12:00:00', str_repeat( 'c', 32 ), 0 ) );
		$a_dbh  = $first->dbh;
		$b_dbh  = $second->dbh;
		$this->assertInstanceOf( \mysqli::class, $a_dbh ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- Asynchronous query on a test connection's own handle.
		$this->assertInstanceOf( \mysqli::class, $b_dbh ); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli -- As above.

		$holder->query( 'START TRANSACTION' );
		$holder->get_var( $holder->prepare( 'SELECT failure_id FROM %i ORDER BY failure_id LIMIT 1 FOR UPDATE', $table ) );
		try {
			$this->assertTrue( $a_dbh->query( $prune, MYSQLI_ASYNC ) );
			$prune_running = $this->wait_until_running( $holder, (int) $a_dbh->thread_id, 'DELETE FROM' );
			$this->assertTrue( $b_dbh->query( $insert, MYSQLI_ASYNC ) );
			$insert_waiting = $this->wait_until_running( $holder, (int) $b_dbh->thread_id, 'INSERT INTO' );
			$prune_still    = $this->wait_until_running( $holder, (int) $a_dbh->thread_id, 'DELETE FROM' );
		} finally {
			$holder->query( 'COMMIT' ); // Always release, or the table could not be dropped afterwards.
			$pruned   = $a_dbh->reap_async_query();
			$inserted = $b_dbh->reap_async_query();
		}

		$this->assertTrue( $prune_running, 'The prune is in progress.' );
		$this->assertTrue( $insert_waiting, 'The INSERT overlaps the prune.' );
		$this->assertTrue( $prune_still, 'The prune was still running while the INSERT was sent.' );
		$this->assertTrue( (bool) $pruned );
		$this->assertTrue( (bool) $inserted, 'The INSERT waits and completes; the row is not lost.' );
		$this->assertSame( str_repeat( 'c', 32 ), $b->newest()[0]['request_id'] );

		$runs = 0;
		while ( $runs < 21 && 100 < $this->count_on( $first ) ) {
			$b->prune( FailureStore::PRUNE_ON_MAINTENANCE );
			++$runs;
		}
		$this->assertSame( 100, $this->count_on( $first ) );
		$this->assertSame( str_repeat( 'c', 32 ), $b->newest()[0]['request_id'] );
	}

	/**
	 * Whether a connection is executing a statement (polls up to 2 seconds).
	 *
	 * @param \wpdb  $observer  Connection used to look.
	 * @param int    $thread_id MySQL thread of the connection.
	 * @param string $prefix    Statement prefix.
	 */
	private function wait_until_running( \wpdb $observer, int $thread_id, string $prefix ): bool {
		for ( $i = 0; $i < 40; $i++ ) {
			$found = $observer->get_var( $observer->prepare( 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = %d AND INFO LIKE %s', $thread_id, $prefix . '%' ) );
			if ( '1' === (string) $found ) {
				return true;
			}
			usleep( 50000 );
		}

		return false;
	}

	/**
	 * The exact statement FailureStore sends for an operation, captured
	 * without running it.
	 *
	 * @param FailureStore                  $store  Store.
	 * @param string                        $verb   DELETE or INSERT.
	 * @param callable(FailureStore): mixed $action Operation.
	 */
	private function statement_of( FailureStore $store, string $verb, callable $action ): string {
		$captured = '';
		$table    = self::table( StoreSchema::FAILURES );
		$prefix   = 'DELETE' === $verb ? "DELETE FROM `{$table}`" : "INSERT INTO `{$table}`";
		$capture  = static function ( string $query ) use ( &$captured, $prefix ): string {
			if ( '' === $captured && str_starts_with( $query, $prefix ) ) {
				$captured = $query;
				return 'SELECT 1';
			}
			return $query;
		};
		add_filter( 'query', $capture );
		$action( $store );
		remove_filter( 'query', $capture );
		$this->assertStringStartsWith( $prefix, $captured );

		return $captured;
	}

	/**
	 * Rows in the failure table, read on a given connection.
	 *
	 * @param \wpdb $db Connection.
	 */
	private function count_on( \wpdb $db ): int {
		return (int) $db->get_var( $db->prepare( 'SELECT COUNT(*) FROM %i', self::table( StoreSchema::FAILURES ) ) );
	}

	/**
	 * A failed prune keeps the insert, leaves extra rows (soft cap), still shows
	 * only 100, and later prunes catch up.
	 */
	public function test_failed_prune_is_caught_up_later(): void {
		$this->provision();
		$this->seed_failures( 150 );
		$table  = self::table( StoreSchema::FAILURES );
		$breaks = static fn( string $query ): string => str_starts_with( $query, "DELETE FROM `{$table}`" ) ? 'DELETE FROM wml_missing_table_for_test' : $query;
		add_filter( 'query', $breaks );

		$this->assertTrue( $this->store->failures->record( 'other', gmdate( 'Y-m-d H:i:s' ), str_repeat( 'd', 32 ), 0 ) );
		remove_filter( 'query', $breaks );

		$this->assertSame( 151, $this->count_failures() );
		$this->assertCount( 100, $this->store->failures->newest() );
		$this->assertSame( str_repeat( 'd', 32 ), $this->store->failures->newest()[0]['request_id'] );

		$this->store->maintenance->run();
		$this->assertSame( 100, $this->count_failures() );
	}

	/**
	 * A 10,000-row backlog is worked off in bounded runs of 1,000.
	 */
	public function test_recovery_from_a_10000_row_backlog(): void {
		$this->provision();
		$this->seed_failures( 10000 );

		$counts = array();
		for ( $run = 0; $run < 11; $run++ ) {
			$this->store->maintenance->run();
			$counts[] = $this->count_failures();
		}

		$this->assertSame( array( 9000, 8000, 7000, 6000, 5000, 4000, 3000, 2000, 1000, 100, 100 ), $counts );
	}
}

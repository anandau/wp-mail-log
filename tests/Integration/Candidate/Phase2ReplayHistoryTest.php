<?php
/**
 * Resend and forward history (Phase 2, 2F, D56).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixtures and checks in the disposable test database.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\ReplayStore;
use WPVibes\WPMailLog\Rest\V1\V1Id;

/**
 * Each resend and forward links the original email to the new one by
 * `attempt_uuid`; the detail shows both directions; a missing end reads as
 * deleted, never as another email; deleting an email deletes its history;
 * the hourly maintenance prunes rows whose two ends are gone. The fake
 * transport records what would be sent; no mail leaves the test.
 *
 * @covers \WPVibes\WPMailLog\Application\Replay\ReplayHistory
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\ReplayStore
 * @group candidate
 */
final class Phase2ReplayHistoryTest extends V2TestCase {

	/**
	 * Boots capture so resends are logged, and empties the history.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->runtime->boot_capture();
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::replays() ) );
	}

	/**
	 * Dispatches a POST with a JSON body.
	 *
	 * @param string               $route Route.
	 * @param array<string, mixed> $body  Body.
	 */
	private function post( string $route, array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_do_request( $request );
	}

	/**
	 * The history table.
	 */
	private static function replays(): string {
		global $wpdb;

		return $wpdb->prefix . StoreSchema::REPLAYS;
	}

	/**
	 * Every history row, oldest first.
	 *
	 * @return list<array<string, string|null>>
	 */
	private static function history_rows(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT original_uuid, new_uuid, kind, user_id FROM %i ORDER BY replay_id', self::replays() ), ARRAY_A );

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * An email's UUID.
	 *
	 * @param int $id Email ID.
	 */
	private static function uuid( int $id ): string {
		global $wpdb;

		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT attempt_uuid FROM %i WHERE email_id = %d', $wpdb->prefix . StoreSchema::EMAILS, $id ) );
	}

	/**
	 * The newest email ID.
	 */
	private static function newest(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(email_id) FROM %i', $wpdb->prefix . StoreSchema::EMAILS ) );
	}

	/**
	 * The history part of an email's detail.
	 *
	 * @param int $id Email ID.
	 * @return array<string, mixed>
	 */
	private function history( int $id ): array {
		$history = $this->data( "/wml/v2/logs/{$id}" )['history'] ?? null;
		$this->assertIsArray( $history );

		return $history;
	}

	/**
	 * A resend links both emails; the detail shows the resend on the
	 * original and the origin on the copy, with who did it.
	 */
	public function test_resend_links_the_original_and_the_copy(): void {
		$original = $this->insert_email( array( 'recipients' => array( 'Alice Example <alice@example.test>', 'bob@example.test' ) ) );
		$response = $this->post( "/wml/v2/logs/{$original}/resend", array( 'recipients' => array( 'bob@example.test', 'Alice Example <alice@example.test>' ) ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$copy = self::newest();
		$this->assertNotSame( $original, $copy );

		$this->assertSame(
			array(
				array(
					'original_uuid' => self::uuid( $original ),
					'new_uuid'      => self::uuid( $copy ),
					'kind'          => 'resend',
					'user_id'       => (string) self::$admin_id,
				),
			),
			self::history_rows()
		);

		$history = $this->history( $original );
		$this->assertNull( $history['origin'] );
		$this->assertCount( 1, $history['replays'] );
		$this->assertSame( 'resend', $history['replays'][0]['kind'] );
		$this->assertSame( 'linked', $history['replays'][0]['state'] );
		$this->assertSame( $copy, $history['replays'][0]['id'] );
		$this->assertSame( get_userdata( self::$admin_id )->display_name, $history['replays'][0]['user'] );

		$origin = $this->history( $copy );
		$this->assertSame( array(), $origin['replays'] );
		$this->assertSame( 'linked', $origin['origin']['state'] );
		$this->assertSame( $original, $origin['origin']['id'] );
	}

	/**
	 * Forward through v2 and v1 is recorded as a forward.
	 */
	public function test_forwards_through_both_apis_are_recorded(): void {
		$original = $this->insert_email();
		$this->assertSame( 200, $this->post( "/wml/v2/logs/{$original}/forward", array( 'to' => 'desk@example.test' ) )->get_status() );
		$v2_copy = self::newest();
		$v1      = $this->post_form(
			'/wml/v1/wml_logs/send_mail',
			array(
				'id'       => (string) ( $original + V1Id::OFFSET ),
				'type'     => 'forward',
				'to_email' => 'other@example.test',
			)
		);
		$this->assertTrue( $v1->get_data() );
		$v1_copy = self::newest();

		$rows = self::history_rows();
		$this->assertCount( 2, $rows );
		$this->assertSame( array( 'forward', 'forward' ), array_column( $rows, 'kind' ) );
		$this->assertSame( array( self::uuid( $v2_copy ), self::uuid( $v1_copy ) ), array_column( $rows, 'new_uuid' ) );
	}

	/**
	 * When the copy is not logged, the history says so and links nothing.
	 */
	public function test_a_copy_that_was_not_logged_links_nothing(): void {
		$original = $this->insert_email();
		$table    = $this->runtime->table();
		$break    = static fn( string $query ): string => str_starts_with( $query, 'INSERT INTO `' . $table . '`' ) ? 'INSERT INTO `wml_missing_table` VALUES (1)' : $query;
		add_filter( 'query', $break );
		try {
			$this->assertSame( 200, $this->post( "/wml/v2/logs/{$original}/resend", array( 'recipients' => array( 'to@example.test' ) ) )->get_status() );
		} finally {
			remove_filter( 'query', $break );
		}

		$rows = self::history_rows();
		$this->assertCount( 1, $rows );
		$this->assertNull( $rows[0]['new_uuid'] );
		$this->assertSame( 'not_logged', $this->history( $original )['replays'][0]['state'] );
	}

	/**
	 * A filter that changes the recipients makes the copy someone else's
	 * email as far as linking goes: it is recorded as not logged, never
	 * linked to an email it cannot prove is the copy.
	 */
	public function test_a_redirected_copy_is_not_linked(): void {
		$original = $this->insert_email();
		$redirect = static function ( array $atts ): array {
			$atts['to'] = 'staging@example.test';

			return $atts;
		};
		add_filter( 'wp_mail', $redirect, 1 );
		try {
			$this->assertSame( 200, $this->post( "/wml/v2/logs/{$original}/resend", array( 'recipients' => array( 'to@example.test' ) ) )->get_status() );
		} finally {
			remove_filter( 'wp_mail', $redirect, 1 );
		}

		$this->assertSame( 2, count( $this->stored() ), 'The copy is still logged.' );
		$this->assertNull( self::history_rows()[0]['new_uuid'] );
	}

	/**
	 * An email sent from inside the resend (a notification hooked to
	 * wp_mail) is never taken for the copy.
	 */
	public function test_a_nested_email_is_not_taken_for_the_copy(): void {
		$original = $this->insert_email();
		$nested   = static function ( array $atts ): array {
			static $busy = false;
			if ( ! $busy ) {
				$busy = true;
				wp_mail( 'to@example.test', 'Nested notification', 'Body' );
				$busy = false;
			}

			return $atts;
		};
		add_filter( 'wp_mail', $nested, 1 );
		try {
			$this->assertSame( 200, $this->post( "/wml/v2/logs/{$original}/resend", array( 'recipients' => array( 'to@example.test' ) ) )->get_status() );
		} finally {
			remove_filter( 'wp_mail', $nested, 1 );
		}

		global $wpdb;
		$copy = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT email_id FROM %i WHERE subject = %s AND email_id <> %d', $wpdb->prefix . StoreSchema::EMAILS, 'New subject', $original ) );
		$this->assertGreaterThan( 0, $copy );
		$this->assertSame( self::uuid( $copy ), self::history_rows()[0]['new_uuid'] );
	}

	/**
	 * A refused or failed resend records nothing; a send the transport
	 * refuses is still a resend and is recorded.
	 */
	public function test_only_sends_that_reached_wp_mail_are_recorded(): void {
		$original = $this->insert_email();
		$this->assertSame( 400, $this->post( "/wml/v2/logs/{$original}/resend", array( 'recipients' => array( 'eve@example.test' ) ) )->get_status() );
		$this->assertSame( array(), self::history_rows() );

		$this->transport_result = false;
		$response               = $this->post( "/wml/v2/logs/{$original}/resend", array( 'recipients' => array( 'to@example.test' ) ) );
		$this->assertFalse( $response->get_data()['sent'] );
		$this->assertCount( 1, self::history_rows() );
	}

	/**
	 * A failing history table never changes the resend or its response.
	 */
	public function test_a_broken_history_table_does_not_affect_the_resend(): void {
		$original = $this->insert_email();
		$table    = self::replays();
		$break    = static fn( string $query ): string => str_contains( $query, $table ) ? str_replace( $table, 'wml_missing_table', $query ) : $query;
		add_filter( 'query', $break );
		try {
			$response = $this->post( "/wml/v2/logs/{$original}/resend", array( 'recipients' => array( 'to@example.test' ) ) );
			$this->assertSame( 200, $response->get_status() );
			$this->assertTrue( $response->get_data()['sent'] );
			$detail = $this->get( "/wml/v2/logs/{$original}" );
			$this->assertSame( 200, $detail->get_status() );
			$this->assertSame(
				array(
					'replays' => array(),
					'origin'  => null,
				),
				$detail->get_data()['history']
			);
		} finally {
			remove_filter( 'query', $break );
		}
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * Deleting either email deletes the rows that name it.
	 */
	public function test_deleting_an_email_deletes_its_history(): void {
		$original = $this->insert_email();
		$this->post( "/wml/v2/logs/{$original}/resend", array( 'recipients' => array( 'to@example.test' ) ) );
		$copy = self::newest();
		$this->post( "/wml/v2/logs/{$copy}/forward", array( 'to' => 'desk@example.test' ) );
		$this->assertCount( 2, self::history_rows() );

		$this->assertSame( 200, $this->delete( "/wml/v2/logs/{$copy}" )->get_status() );
		$this->assertSame( array(), self::history_rows(), 'Both rows named the copy.' );
		$this->assertSame( array(), $this->history( $original )['replays'] );
	}

	/**
	 * An email deleted behind the plugin's back (as 2.0.0-beta.3 does, not
	 * knowing this table) reads as deleted, and an email that later takes
	 * its numeric ID (after a restore or AUTO_INCREMENT reset) never picks
	 * up its history.
	 */
	public function test_a_reused_id_never_inherits_history(): void {
		global $wpdb;
		$original = $this->insert_email();
		$this->post( "/wml/v2/logs/{$original}/resend", array( 'recipients' => array( 'to@example.test' ) ) );
		$copy = self::newest();

		$emails = $wpdb->prefix . StoreSchema::EMAILS;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email_id = %d', $emails, $copy ) );
		$history = $this->history( $original );
		$this->assertSame( 'deleted', $history['replays'][0]['state'] );
		$this->assertNull( $history['replays'][0]['id'] );

		$reused = $this->insert_email(
			array(
				'email_id' => $copy,
				'subject'  => 'Unrelated email',
			)
		);
		$this->assertSame( $copy, $reused );
		$this->assertSame(
			array(
				'replays' => array(),
				'origin'  => null,
			),
			$this->history( $reused )
		);
		$this->assertSame( 'deleted', $this->history( $original )['replays'][0]['state'] );
	}

	/**
	 * The hourly maintenance removes rows whose two ends are both gone and
	 * keeps every row with one end still logged.
	 */
	public function test_maintenance_prunes_rows_with_both_ends_gone(): void {
		global $wpdb;
		delete_option( ReplayStore::PRUNE_CURSOR );
		$kept_original = $this->insert_email();
		$store         = new ReplayStore( $wpdb );
		$this->assertTrue( $store->record( self::uuid( $kept_original ), wp_generate_uuid4(), 'resend', 1, '2026-12-22 10:00:00' ) );
		$this->assertTrue( $store->record( wp_generate_uuid4(), self::uuid( $kept_original ), 'forward', 1, '2026-12-22 10:00:00' ) );
		$this->assertTrue( $store->record( wp_generate_uuid4(), wp_generate_uuid4(), 'resend', 1, '2026-12-22 10:00:00' ) );
		$this->assertTrue( $store->record( wp_generate_uuid4(), null, 'resend', 1, '2026-12-22 10:00:00' ) );

		$this->candidate()->plugin->store->maintenance->run();

		$this->assertCount( 2, self::history_rows() );
		foreach ( self::history_rows() as $row ) {
			$this->assertContains( self::uuid( $kept_original ), array( $row['original_uuid'], $row['new_uuid'] ) );
		}
	}

	/**
	 * Each run examines at most PRUNE_BATCH rows after its cursor, however
	 * many live rows come first, and later runs reach orphans past them,
	 * then wrap to the start (PR #54 review F2).
	 */
	public function test_pruning_examines_a_bounded_window_and_reaches_later_rows(): void {
		global $wpdb;
		delete_option( ReplayStore::PRUNE_CURSOR );
		$live   = self::uuid( $this->insert_email() );
		$values = array();
		for ( $i = 0; $i < ReplayStore::PRUNE_BATCH + 100; $i++ ) {
			$values[] = $wpdb->prepare( '(%s, %s, %s, %d, %s)', $live, wp_generate_uuid4(), 'resend', 1, '2026-12-22 10:00:00' );
		}
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (original_uuid, new_uuid, kind, user_id, replayed_gmt) VALUES ', self::replays() ) . implode( ', ', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Each tuple is prepared.
		$store = new ReplayStore( $wpdb );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertTrue( $store->record( wp_generate_uuid4(), wp_generate_uuid4(), 'forward', 1, '2026-12-22 10:00:00' ) );
		}
		$total = ReplayStore::PRUNE_BATCH + 103;
		$this->assertCount( $total, self::history_rows() );

		$this->assertSame(
			array(
				'examined' => ReplayStore::PRUNE_BATCH,
				'deleted'  => 0,
			),
			$store->prune(),
			'The first window holds only live rows.'
		);
		$this->assertSame(
			array(
				'examined' => 103,
				'deleted'  => 3,
			),
			$store->prune(),
			'The next window reaches the orphans.'
		);
		$this->assertSame( 0, (int) get_option( ReplayStore::PRUNE_CURSOR ), 'A short window wraps to the start.' );
		$this->assertSame( ReplayStore::PRUNE_BATCH, $store->prune()['examined'] ?? null );
		$this->assertCount( $total - 3, self::history_rows() );
	}

	/**
	 * When the UUIDs of the emails to delete cannot be read, nothing is
	 * deleted and the delete reports an error; a retry then removes the
	 * email and every row naming it, and keeps unrelated and one-ended
	 * history (PR #54 review F1).
	 */
	public function test_a_failed_uuid_read_deletes_nothing(): void {
		$this->assert_failed_history_step_deletes_nothing( 'SELECT email_id, attempt_uuid FROM' );
	}

	/**
	 * When the history rows cannot be deleted, the email is not deleted
	 * either (PR #54 review F1).
	 */
	public function test_a_failed_history_delete_deletes_nothing(): void {
		$this->assert_failed_history_step_deletes_nothing( 'DELETE FROM `' . self::replays() . '`' );
	}

	/**
	 * Deletes the copy of a resend while queries starting with $prefix fail,
	 * then again without the fault.
	 *
	 * @param string $prefix Start of the query to break.
	 */
	private function assert_failed_history_step_deletes_nothing( string $prefix ): void {
		global $wpdb;
		$original = $this->insert_email();
		$this->post( "/wml/v2/logs/{$original}/resend", array( 'recipients' => array( 'to@example.test' ) ) );
		$copy  = self::newest();
		$other = $this->insert_email();
		$store = new ReplayStore( $wpdb );
		$this->assertTrue( $store->record( self::uuid( $other ), wp_generate_uuid4(), 'forward', 1, '2026-12-22 10:00:00' ), 'One-ended, as after a beta.3 delete.' );
		$this->assertCount( 2, self::history_rows() );

		$break = static fn( string $query ): string => str_starts_with( ltrim( $query ), $prefix ) ? 'SELECT * FROM `wml_missing_table`' : $query;
		add_filter( 'query', $break );
		try {
			$this->assertSame( 500, $this->delete( "/wml/v2/logs/{$copy}" )->get_status() );
		} finally {
			remove_filter( 'query', $break );
		}
		$this->assertSame( self::uuid( $copy ), self::history_rows()[0]['new_uuid'], 'The history row is kept.' );
		$this->assertNotSame( '', self::uuid( $copy ), 'The email is kept.' );

		$this->assertSame( 200, $this->delete( "/wml/v2/logs/{$copy}" )->get_status() );
		$rows = self::history_rows();
		$this->assertCount( 1, $rows, 'Only the unrelated row is left.' );
		$this->assertSame( self::uuid( $other ), $rows[0]['original_uuid'] );
		$this->assertSame( array(), $this->history( $original )['replays'] );
	}

	/**
	 * Old-log entries have no history in their detail.
	 */
	public function test_old_log_entries_have_no_history(): void {
		$id   = $this->insert_legacy();
		$data = $this->data( "/wml/v2/old-log/{$id}" );
		$this->assertArrayNotHasKey( 'history', $data );
	}
}

<?php
/**
 * Fixtures for the wml/v2 tests (checkpoint 1D).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixtures in the disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WPMailLog\Domain\Storage\LegacyIdentity;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;

/**
 * Inserts emails, old rows, copies and failures directly, so each test states
 * the exact rows it lists. Rows are rolled back after each test.
 */
abstract class V2TestCase extends CandidateTestCase {

	/**
	 * Boots the routes and clears the cached totals.
	 */
	public function set_up(): void {
		parent::set_up();
		delete_transient( 'wml_old_log_total' );
		delete_transient( 'wml_email_totals' );
		$this->boot_rest();
	}

	/**
	 * Dispatches a GET request.
	 *
	 * @param string               $route  Route such as "/wml/v2/logs".
	 * @param array<string, mixed> $params Query parameters.
	 */
	protected function get( string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( $params );

		return rest_do_request( $request );
	}

	/**
	 * Dispatches a DELETE request.
	 *
	 * @param string $route Route.
	 */
	protected function delete( string $route ): WP_REST_Response {
		return rest_do_request( new WP_REST_Request( 'DELETE', $route ) );
	}

	/**
	 * The response data of a successful GET.
	 *
	 * @param string               $route  Route.
	 * @param array<string, mixed> $params Query parameters.
	 * @return array<string, mixed>
	 */
	protected function data( string $route, array $params = array() ): array {
		$response = $this->get( $route, $params );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertIsArray( $data );

		return $data;
	}

	/**
	 * Listed items as "type:id" strings, in order.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 * @return list<string>
	 */
	protected function listed( array $params = array() ): array {
		$items = $this->data( '/wml/v2/logs', $params )['items'];
		$this->assertIsArray( $items );

		return array_values( array_map( static fn( array $item ): string => $item['type'] . ':' . $item['id'], $items ) );
	}

	/**
	 * Inserts a new email and returns its email ID.
	 *
	 * @param array<string, mixed> $columns Column values; arrays are stored as JSON.
	 */
	protected function insert_email( array $columns = array() ): int {
		global $wpdb;
		$columns = array_merge(
			array(
				'attempt_uuid'      => wp_generate_uuid4(),
				'origin'            => 'captured',
				'created_gmt'       => '2026-12-19 12:00:00',
				'recipients'        => array( 'to@example.test' ),
				'subject'           => 'New subject',
				'message'           => '<p>New body</p>',
				'headers'           => array(),
				'attachments'       => array(),
				'embeds'            => array(),
				'source_type'       => 'plugin',
				'source_slug'       => 'synthetic-plugin',
				'source_confidence' => 'medium',
				'context'           => 'frontend',
				'request_id'        => str_repeat( 'a', 32 ),
				'call_no'           => 1,
			),
			$columns
		);
		foreach ( $columns as $column => $value ) {
			if ( is_array( $value ) ) {
				$columns[ $column ] = (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Same encoding as capture.
			}
		}
		$this->assertSame( 1, $wpdb->insert( $wpdb->prefix . StoreSchema::EMAILS, $columns ) );

		return (int) $wpdb->insert_id;
	}

	/**
	 * Inserts an old row as v1.1.6 would have, and returns its ID.
	 *
	 * @param array<string, string|null> $row Column values; defaults fill the rest.
	 */
	protected function insert_legacy( array $row = array() ): int {
		global $wpdb;
		$row = array_merge(
			array(
				'to_email'         => 'old@example.test',
				'subject'          => 'Old subject',
				'message'          => '<p>Old body</p>',
				'headers'          => '',
				'attachments'      => 'false',
				'sent_date'        => '2026-12-19 09:00:00',
				'captured_gmt'     => '2026-12-19 09:00:00',
				'attachments_file' => '',
			),
			$row
		);
		$this->assertSame( 1, $wpdb->insert( self::table(), $row ) );

		return (int) $wpdb->insert_id;
	}

	/**
	 * Copies an old row as the 1G migration will: a `migrated` email with its
	 * legacy ID and identity key. Returns the email ID.
	 *
	 * @param int    $id  Old ID.
	 * @param string $key Identity key to store; the row's real key when ''.
	 */
	protected function copy_legacy( int $id, string $key = '' ): int {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		$this->assertIsArray( $row );

		return $this->insert_email(
			array(
				'origin'            => 'migrated',
				'legacy_id'         => $id,
				'legacy_key'        => '' === $key ? LegacyIdentity::key( $row ) : $key,
				'created_gmt'       => $row['captured_gmt'],
				'recipients'        => explode( ', ', (string) $row['to_email'] ),
				'subject'           => $row['subject'],
				'message'           => $row['message'],
				'source_type'       => 'unknown',
				'source_slug'       => '',
				'source_confidence' => 'low',
				'context'           => 'unknown',
				'request_id'        => '',
				'call_no'           => 0,
			)
		);
	}

	/**
	 * Stores an observed failure.
	 *
	 * @param string $request   Request ID.
	 * @param int    $open_call Open call, or 0.
	 * @param string $code      Failure code.
	 * @param string $gmt       Time, UTC.
	 */
	protected function insert_failure( string $request, int $open_call, string $code = 'phpmailer_1', string $gmt = '2026-12-19 10:00:00' ): int {
		global $wpdb;
		$this->assertSame(
			1,
			$wpdb->insert(
				$wpdb->prefix . StoreSchema::FAILURES,
				array(
					'failure_code' => $code,
					'failed_gmt'   => $gmt,
					'request_id'   => $request,
					'open_call'    => $open_call,
				)
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Deletes every old row of the class-level legacy table (rolled back after the test).
	 */
	protected function empty_legacy(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) );
	}
}

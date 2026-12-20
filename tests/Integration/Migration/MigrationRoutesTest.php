<?php
/**
 * D36: the wml/v2 routes of the upgrade screen.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Migration;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPVibes\WPMailLog\Bootstrap\Plugin;

/**
 * Permissions, the screen's data, start, step, pause, resume, cancel and
 * the confirmed delete, through the REST server.
 *
 * @covers \WPVibes\WPMailLog\Rest\V2\MigrationRoutes
 * @group candidate
 * @group decision-d36
 */
final class MigrationRoutesTest extends MigrationTestCase {

	/**
	 * The plugin whose routes are registered.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Registers the routes on a fresh server and logs in an administrator.
	 */
	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		$this->plugin              = new Plugin( $wpdb, dirname( __DIR__, 3 ) );
		$GLOBALS['wp_rest_server'] = new WP_REST_Server(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Fresh REST server per test, as core tests do.
		add_action( 'rest_api_init', array( $this->plugin, 'register_rest_routes' ) );
		do_action( 'rest_api_init', $GLOBALS['wp_rest_server'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Removes the routes' server.
	 */
	public function tear_down(): void {
		remove_action( 'rest_api_init', array( $this->plugin, 'register_rest_routes' ) );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Resets the REST server.
		parent::tear_down();
	}

	/**
	 * Dispatches a request with a JSON body.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $body   Body.
	 */
	private function call( string $method, string $route, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		if ( array() !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}

		return rest_do_request( $request );
	}

	/**
	 * The data of a 200 response.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array<string, mixed>
	 */
	private function ok( WP_REST_Response $response ): array {
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertIsArray( $data );

		return $data;
	}

	/**
	 * The error code and status of a response.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array{0: mixed, 1: int}
	 */
	private static function error( WP_REST_Response $response ): array {
		$data = $response->get_data();

		return array( is_array( $data ) ? ( $data['code'] ?? null ) : null, $response->get_status() );
	}

	/**
	 * Only administrators reach any route; an editor gets 403, a visitor 401.
	 */
	public function test_permissions(): void {
		$this->old();
		$routes = array(
			array( 'GET', '/wml/v2/old-log/overview', array() ),
			array( 'POST', '/wml/v2/migration', array( 'scope' => 'all' ) ),
			array( 'POST', '/wml/v2/migration/step', array() ),
			array( 'POST', '/wml/v2/migration/pause', array() ),
			array( 'POST', '/wml/v2/migration/resume', array() ),
			array( 'POST', '/wml/v2/migration/cancel', array() ),
			array( 'DELETE', '/wml/v2/old-log', array( 'confirm' => true ) ),
		);
		foreach ( array(
			'editor'  => 403,
			'visitor' => 401,
		) as $who => $status ) {
			wp_set_current_user( 'editor' === $who ? self::factory()->user->create( array( 'role' => 'editor' ) ) : 0 );
			foreach ( $routes as list( $method, $route, $body ) ) {
				$this->assertSame( array( 'rest_forbidden', $status ), self::error( $this->call( $method, $route, $body ) ), "{$who} {$method} {$route}" );
			}
		}
		$this->assertNull( $this->migration->state() );
		$this->assertTrue( self::exists( self::legacy_table() ) );
	}

	/**
	 * The screen's flow: numbers, start, steps, pause, resume, then done.
	 */
	public function test_flow(): void {
		$this->olds( 3, array( 'sent_date' => (string) wp_date( 'Y-m-d H:i:s' ) ) ); // The route uses the real time.

		$data = $this->ok( $this->call( 'GET', '/wml/v2/old-log/overview' ) );
		$this->assertIsArray( $data['old_log'] );
		$this->assertSame( array( 3, 3 ), array( $data['old_log']['total'], $data['old_log']['not_copied'] ) );
		$this->assertIsString( $data['csv_url'] );
		$this->assertStringNotContainsString( '&amp;', $data['csv_url'], 'A plain URL: it goes into an href from JSON.' );
		wp_parse_str( (string) wp_parse_url( $data['csv_url'], PHP_URL_QUERY ), $query );
		$this->assertSame( 'wml_old_log_csv', $query['action'] ?? null );
		$this->assertSame( 1, wp_verify_nonce( (string) ( $query['_wpnonce'] ?? '' ), 'wml_old_log_csv' ), 'The nonce in the link is valid for the download.' );
		$this->assertNull( $data['migration'] );

		$this->assertSame( array( 'rest_invalid_param', 400 ), self::error( $this->call( 'POST', '/wml/v2/migration', array( 'scope' => '90' ) ) ) );
		$data = $this->ok( $this->call( 'POST', '/wml/v2/migration', array( 'scope' => '7' ) ) );
		$this->assertIsArray( $data['migration'] );
		$this->assertSame( array( 'running', '7', 0 ), array( $data['migration']['status'], $data['migration']['scope'], $data['migration']['handled'] ) );
		$this->assertSame( array( 'wml_migration_exists', 409 ), self::error( $this->call( 'POST', '/wml/v2/migration', array( 'scope' => 'all' ) ) ) );
		$this->assertSame( array( 'wml_migration_running', 409 ), self::error( $this->call( 'DELETE', '/wml/v2/old-log', array( 'confirm' => true ) ) ) );

		$this->assertSame( 'paused', $this->ok( $this->call( 'POST', '/wml/v2/migration/pause' ) )['migration']['status'] ?? null );
		$this->assertSame( 'running', $this->ok( $this->call( 'POST', '/wml/v2/migration/resume' ) )['migration']['status'] ?? null );
		$data = $this->ok( $this->call( 'POST', '/wml/v2/migration/step' ) );
		$this->assertIsArray( $data['migration'] );
		$this->assertSame(
			array(
				'status'         => 'done',
				'requested'      => null,
				'scope'          => '7',
				'cutoff'         => wp_date( 'Y-m-d H:i:s', strtotime( (string) $data['migration']['started_gmt'] . ' UTC' ) - 7 * DAY_IN_SECONDS ),
				'copied'         => 3,
				'already_copied' => 0,
				'skipped'        => array(
					'copy_failed'     => 0,
					'unreadable_date' => 0,
				),
				'handled'        => 3,
				'in_scope'       => 3,
				'complete'       => true,
			),
			array_diff_key( $data['migration'], array_flip( array( 'started_gmt', 'finished_gmt' ) ) )
		);
		$this->assertIsArray( $data['old_log'] );
		$this->assertSame( 0, $data['old_log']['not_copied'], 'Recounted when the migration ends.' );
		$this->assertSame( array( 'wml_no_migration', 409 ), self::error( $this->call( 'POST', '/wml/v2/migration/cancel' ) ) );
	}

	/**
	 * F3 (PR #28 review): an old log that cannot be read is not reported as
	 * absent, whether the table check or the counts fail.
	 *
	 * @dataProvider unreadable_old_log
	 *
	 * @param string $kind Which read fails: `table` or `counts`.
	 */
	public function test_unreadable_old_log_is_not_reported_absent( string $kind ): void {
		$this->olds( 2 );
		$this->overview->forget();
		$legacy = self::legacy_table();
		$filter = static function ( string $query ) use ( $kind, $legacy ): string {
			$hit = 'table' === $kind
				? str_starts_with( $query, 'SHOW TABLES LIKE' )
				: str_starts_with( $query, 'SELECT' ) && str_contains( $query, '`' . $legacy . '`' );

			return $hit ? 'SELECT * FROM `wml_missing_table_for_test`' : $query;
		};
		add_filter( 'query', $filter );
		$data = $this->ok( $this->call( 'GET', '/wml/v2/old-log/overview' ) );
		remove_filter( 'query', $filter );

		$this->assertNull( $data['old_log'] );
		$this->assertFalse( $data['old_log_absent'], 'Unreadable is not absent.' );
		$this->assertFalse( $data['cleanup_pending'] );
		$this->assertTrue( self::exists( self::legacy_table() ) );

		$data = $this->ok( $this->call( 'GET', '/wml/v2/old-log/overview' ) );
		$this->assertSame( 2, $data['old_log']['total'] ?? null, 'Readable again on retry.' );
		$this->assertFalse( $data['old_log_absent'] );
	}

	/**
	 * Reads that can fail.
	 *
	 * @return array<string, array{string}>
	 */
	public static function unreadable_old_log(): array {
		return array(
			'table check' => array( 'table' ),
			'counts'      => array( 'counts' ),
		);
	}

	/**
	 * Cancel keeps copied rows; the delete needs confirm: true, then drops the old log.
	 */
	public function test_cancel_and_delete(): void {
		$this->olds( 2 );
		$this->ok( $this->call( 'POST', '/wml/v2/migration', array( 'scope' => 'all' ) ) );
		$this->assertSame( 'cancelled', $this->ok( $this->call( 'POST', '/wml/v2/migration/cancel' ) )['migration']['status'] ?? null );

		$this->assertSame( array( 'rest_missing_callback_param', 400 ), self::error( $this->call( 'DELETE', '/wml/v2/old-log' ) ) );
		$this->assertSame( array( 'wml_confirm_required', 400 ), self::error( $this->call( 'DELETE', '/wml/v2/old-log', array( 'confirm' => false ) ) ) );
		$this->assertTrue( self::exists( self::legacy_table() ) );

		$data = $this->ok( $this->call( 'DELETE', '/wml/v2/old-log', array( 'confirm' => true ) ) );

		$this->assertSame(
			array(
				'old_log'         => null,
				'csv_url'         => null,
				'migration'       => null,
				'cleanup_pending' => false,
				'old_log_absent'  => true,
			),
			$data
		);
		$this->assertFalse( self::exists( self::legacy_table() ) );
		$this->assertSame( array( 'wml_old_log_missing', 404 ), self::error( $this->call( 'DELETE', '/wml/v2/old-log', array( 'confirm' => true ) ) ) );
		$this->assertSame( array( 'wml_old_log_missing', 404 ), self::error( $this->call( 'POST', '/wml/v2/migration', array( 'scope' => 'all' ) ) ) );
	}
}

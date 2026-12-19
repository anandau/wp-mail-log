<?php
/**
 * Parity: POST wml/v1/wml_logs/delete and POST wml/v1/settings.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

/**
 * Pins the delete and settings routes.
 *
 * @coversNothing
 * @group parity
 * @group parity-1b
 */
class DeleteAndSettingsRouteParityTest extends ParityTestCase {

	/**
	 * Boots the routes for every test.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->boot_rest();
	}

	/**
	 * Deleting IDs removes exactly those rows.
	 *
	 * @group parity-change-d37
	 */
	public function test_delete_ids(): void {
		$a    = $this->insert_row();
		$b    = $this->insert_row();
		$keep = $this->insert_row();

		$response = $this->post_json( '/wml/v1/wml_logs/delete', array( $a, (string) $b, 999999 ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'status'  => 'passed',
				'message' => '2 entries deleted',
			),
			$response->get_data()
		);
		$this->assertSame( array( (string) $keep ), array_column( $this->rows(), 'id' ) );
	}

	/**
	 * Singular message for one row.
	 */
	public function test_delete_one_message(): void {
		$id = $this->insert_row();

		$this->assertSame( '1 entry deleted', $this->post_json( '/wml/v1/wml_logs/delete', array( $id ) )->get_data()['message'] );
	}

	/**
	 * Empty and invalid ID lists are rejected.
	 */
	public function test_delete_rejects_invalid_ids(): void {
		$this->insert_row();

		$this->assert_error( $this->post_json( '/wml/v1/wml_logs/delete', array() ), 'invalid_ids', 400 );
		$this->assert_error( $this->post_json( '/wml/v1/wml_logs/delete', array( 'abc', 0, -0 ) ), 'invalid_ids', 400 );
		$this->assert_error( $this->post_json( '/wml/v1/wml_logs/delete', 'all' ), 'invalid_ids', 400 );
		$this->assertCount( 1, $this->rows() );
	}

	/**
	 * A failed DELETE query returns the failure envelope with HTTP 200 and keeps the rows.
	 */
	public function test_delete_database_failure(): void {
		global $wpdb;
		$id    = $this->insert_row();
		$table = $this->runtime->table();
		$break = static function ( string $query ) use ( $table ): string {
			return str_starts_with( $query, 'DELETE FROM `' . $table . '`' ) ? 'DELETE FROM `wml_parity_missing_table` WHERE 0' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );

		$response = $this->post_json( '/wml/v1/wml_logs/delete', array( $id ) );

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'status'  => 'failed',
				'message' => 'Database error',
			),
			$response->get_data()
		);
		$this->assertCount( 1, $this->rows() );
	}

	/**
	 * Only manage_options may delete.
	 */
	public function test_delete_requires_manage_options(): void {
		$id = $this->insert_row();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assert_error( $this->post_json( '/wml/v1/wml_logs/delete', array( $id ) ), 'rest_forbidden', 401 );
		$this->assertCount( 1, $this->rows() );
	}

	/**
	 * Saving settings stores exactly two normalized keys, not autoloaded, and schedules nothing.
	 */
	public function test_save_settings(): void {
		$response = $this->post_json(
			'/wml/v1/settings',
			array(
				'callback'   => 'wml_save_config',
				'deleteLogs' => '1',
				'deleteDays' => '14 days',
				'extra'      => 'dropped',
			)
		);

		$this->assertSame(
			array(
				'status'  => 'success',
				'message' => 'Settings Saved',
			),
			$response->get_data()
		);
		$this->assertSame(
			array(
				'deleteDays' => 14,
				'deleteLogs' => true,
			),
			get_option( 'wpv_wml_settings' )
		);
		$this->assertFalse( wp_next_scheduled( 'wpv/wml/delete_logs' ), 'Saved retention settings stay dormant (D08).' );

		global $wpdb;
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'wpv_wml_settings' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the stored autoload flag, which the Options API does not expose.
		$this->assertSame( 'off', $autoload );
	}

	/**
	 * Only the allowlisted callback is dispatched.
	 */
	public function test_settings_rejects_unknown_callback(): void {
		$this->assert_error( $this->post_json( '/wml/v1/settings', array( 'callback' => 'get' ) ), 'invalid_callback', 400 );
		$this->assert_error( $this->post_json( '/wml/v1/settings', array() ), 'invalid_callback', 400 );
		$this->assertFalse( get_option( 'wpv_wml_settings' ) );
	}

	/**
	 * Only manage_options may save settings.
	 */
	public function test_settings_require_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assert_error( $this->post_json( '/wml/v1/settings', array( 'callback' => 'wml_save_config' ) ), 'rest_forbidden', 401 );
	}
}

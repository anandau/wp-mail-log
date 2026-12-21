<?php
/**
 * Base class for the primary email store tests (checkpoint 1C).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Integration\Store;

use WP_UnitTestCase;
use WPVibes\WPMailLog\Bootstrap\StoreRuntime;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\OptionOmissionRecorder;
use WPVibes\WPMailLog\Infrastructure\WordPress\StoreMaintenance;
use WPVibes\WPMailLog\Infrastructure\WordPress\StoreProvisioner;
use WPVibes\WPMailLog\Tests\Integration\Proofs\ScriptedMailer;

/**
 * Real DDL against the disposable test database, like the 0B-2 proofs: the
 * temporary-table rewrite is switched off, the legacy table is created by the
 * unmodified v1.1.6 class, and every table and option is removed afterwards.
 */
abstract class StoreTestCase extends WP_UnitTestCase {

	/**
	 * Options the tests may create.
	 */
	private const OPTIONS = array(
		'wml_db_version',
		'wpv_wml_settings',
		StoreProvisioner::VERSION_OPTION,
		StoreProvisioner::RETRY_OPTION,
		OptionOmissionRecorder::OPTION,
	);

	/**
	 * Runtime under test, registered.
	 *
	 * @var StoreRuntime
	 */
	protected StoreRuntime $store;

	/**
	 * Loads the unmodified legacy table class once.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 3 ) . '/classes/db-table.php';
	}

	/**
	 * Real DDL, a fresh legacy table and a registered runtime.
	 */
	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->drop_tables();
		$this->delete_options();
		\WML\Classes\DbTable::create_db_table();

		$GLOBALS['phpmailer'] = new ScriptedMailer( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Swaps the test suite's mock mailer, as reset_phpmailer_instance() does.

		$this->store = $this->make_store();
		$this->store->register();
	}

	/**
	 * Unregisters hooks, drops tables and options, restores the mock mailer.
	 */
	public function tear_down(): void {
		$this->store->unregister();
		wp_clear_scheduled_hook( StoreMaintenance::CRON_HOOK );
		$this->drop_tables();
		$this->delete_options();
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/**
	 * A runtime for the current site.
	 */
	protected function make_store(): StoreRuntime {
		global $wpdb;

		return new StoreRuntime( $wpdb, dirname( __DIR__, 3 ) );
	}

	/**
	 * Provisions the store and asserts it is ready.
	 */
	protected function provision(): void {
		$this->assertTrue( $this->store->provisioner->provision( time() )->is_ready() );
		$this->store->provisioner->forget();
	}

	/**
	 * The scripted test mailer.
	 */
	protected function mailer(): ScriptedMailer {
		$mailer = $GLOBALS['phpmailer'];
		$this->assertInstanceOf( ScriptedMailer::class, $mailer );

		return $mailer;
	}

	/**
	 * Full name of a store table for the current site.
	 *
	 * @param string $suffix StoreSchema::EMAILS or StoreSchema::FAILURES.
	 */
	protected static function table( string $suffix ): string {
		global $wpdb;

		return $wpdb->prefix . $suffix;
	}

	/**
	 * Legacy table name for the current site.
	 */
	protected static function legacy_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'wml_entries';
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full name.
	 */
	protected static function exists( string $table ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Every row of a store table, in id order.
	 *
	 * @param string $suffix StoreSchema::EMAILS or StoreSchema::FAILURES.
	 * @return list<array<string, mixed>>
	 */
	protected static function rows( string $suffix ): array {
		global $wpdb;
		$key = StoreSchema::EMAILS === $suffix ? 'email_id' : 'failure_id';

		return array_values( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY %i ASC', self::table( $suffix ), $key ), ARRAY_A ) );
	}

	/**
	 * Exact legacy state: rows, DDL (without AUTO_INCREMENT counter) and options.
	 *
	 * @return array{rows: array<mixed>, schema: string, db_version: mixed, settings: mixed}
	 */
	protected function legacy_snapshot(): array {
		global $wpdb;
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', self::legacy_table() ), ARRAY_A );
		$schema = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', self::legacy_table() ), ARRAY_N );

		return array(
			'rows'       => (array) $rows,
			'schema'     => (string) preg_replace( '/ AUTO_INCREMENT=\d+/', '', is_array( $schema ) ? (string) $schema[1] : '' ),
			'db_version' => get_option( 'wml_db_version' ),
			'settings'   => get_option( 'wpv_wml_settings' ),
		);
	}

	/**
	 * Seeds synthetic legacy rows with ids up to 10002.
	 */
	protected function seed_legacy(): void {
		global $wpdb;
		foreach ( array( 10001, 10002 ) as $id ) {
			$this->assertSame(
				1,
				$wpdb->insert(
					self::legacy_table(),
					array(
						'id'           => $id,
						'to_email'     => "legacy{$id}@example.test",
						'subject'      => "Historical {$id}",
						'message'      => 'Body',
						'headers'      => '',
						'attachments'  => 'false',
						'sent_date'    => '2024-01-02 13:30:00',
						'captured_gmt' => '2024-01-02 08:00:00',
					)
				)
			);
		}
		update_option( 'wpv_wml_settings', array( 'deleteLogs' => false ) );
	}

	/**
	 * Opens a second, independent connection to the test database.
	 *
	 * @param string|null $user     Database user (defaults to the test user).
	 * @param string|null $password Password.
	 */
	protected static function second_connection( ?string $user = null, ?string $password = null ): \wpdb {
		global $wpdb;
		$db = new \wpdb( $user ?? (string) DB_USER, $password ?? (string) DB_PASSWORD, (string) DB_NAME, (string) DB_HOST );
		$db->set_prefix( $wpdb->base_prefix );
		if ( is_multisite() ) {
			$db->set_blog_id( get_current_blog_id() );
		}
		$db->suppress_errors( true );

		return $db;
	}

	/**
	 * Subjects of the emails the "Failed" label rule selects for a failure.
	 *
	 * @param array<string, mixed> $failure Failure row.
	 * @return list<string>
	 */
	protected function labelled_failed( array $failure ): array {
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
	 * @param int        $count Rows.
	 * @param \wpdb|null $db    Connection (defaults to the test connection).
	 */
	protected function seed_failures( int $count, ?\wpdb $db = null ): void {
		global $wpdb;
		$db   ??= $wpdb;
		$values = implode( ',', array_fill( 0, $count, "('other', '2026-12-19 00:00:00', '" . str_repeat( 'a', 32 ) . "', 0)" ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Constant synthetic values.
		$db->query( $db->prepare( 'INSERT INTO %i (failure_code, failed_gmt, request_id, open_call) VALUES ', self::table( StoreSchema::FAILURES ) ) . $values );
	}

	/**
	 * Rows in the failure table.
	 */
	protected function count_failures(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table( StoreSchema::FAILURES ) ) );
	}

	/**
	 * Drops the store and legacy tables for the current site.
	 */
	protected function drop_tables(): void {
		global $wpdb;
		foreach ( array( self::table( StoreSchema::EMAILS ), self::table( StoreSchema::FAILURES ), self::table( StoreSchema::REPLAYS ), self::legacy_table() ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}

	/**
	 * Deletes the options the tests may create.
	 */
	private function delete_options(): void {
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
	}
}

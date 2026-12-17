<?php
/**
 * Base class for Phase 0B-2 storage and correlation proofs.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Data-layer proof against custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Integration\Proofs;

use WP_UnitTestCase;
use WPVibes\WPMailLog\Tests\Proofs\Storage\CompanionSchema;
use WPVibes\WPMailLog\Tests\Proofs\Storage\Provisioner;

/**
 * Real-DDL test case against the disposable test database.
 *
 * The WordPress test suite normally rewrites CREATE/DROP TABLE into temporary
 * tables, which would hide what information_schema, locks and permissions
 * really do. Proofs switch that rewrite off, create the legacy table with the
 * unmodified v1.1.6 DbTable class and drop every table they create in
 * tear_down(). Only the disposable database configured for integration tests
 * is ever touched (see tests/Integration/bootstrap.php).
 */
abstract class ProofTestCase extends WP_UnitTestCase {

	/**
	 * Options the proofs may create.
	 */
	private const OPTIONS = array( 'wml_db_version', 'wpv_wml_settings', Provisioner::VERSION_OPTION, Provisioner::RETRY_OPTION );

	/**
	 * Loads the unmodified legacy classes once.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		$root = dirname( __DIR__, 3 );
		require_once $root . '/classes/db-table.php';
		require_once $root . '/classes/capture-mail.php';
		require_once $root . '/classes/settings.php';
		require_once $root . '/classes/api.php';
	}

	/**
	 * Uses real DDL and a fresh legacy table created by v1.1.6 code.
	 */
	public function set_up(): void {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->drop_tables();
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		\WML\Classes\DbTable::create_db_table();

		$GLOBALS['phpmailer'] = new ScriptedMailer( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Swaps the test suite's mock mailer, as reset_phpmailer_instance() does.
	}

	/**
	 * Drops proof tables and options, then restores the mock mailer.
	 */
	public function tear_down(): void {
		$this->drop_tables();
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		reset_phpmailer_instance();
		parent::tear_down();
	}

	/**
	 * Legacy table name for the current site.
	 */
	protected static function legacy_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'wml_entries';
	}

	/**
	 * Companion table name for the current site.
	 */
	protected static function details_table(): string {
		global $wpdb;

		return $wpdb->prefix . CompanionSchema::TABLE_SUFFIX;
	}

	/**
	 * Exact legacy state: rows, DDL (without AUTO_INCREMENT counter) and options.
	 *
	 * Mirrors tests/compatibility/baseline.php so both suites define
	 * "unchanged" the same way.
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
	 * Seeds the synthetic historical rows used by the baseline CI smoke, plus
	 * multibyte and quoting edge cases, and the dormant retention setting.
	 */
	protected function seed_legacy(): void {
		global $wpdb;
		$rows = array(
			array(
				'id'               => 10001,
				'to_email'         => 'first@example.test',
				'subject'          => 'Historical order #42',
				'message'          => '<p>Original café &amp; content</p>',
				'headers'          => "Content-Type: text/html\r\nX-Synthetic: legacy",
				'attachments'      => 'true',
				'sent_date'        => '2024-01-02 13:30:00',
				'captured_gmt'     => '2024-01-02 08:00:00',
				'attachments_file' => '/uploads/2024/01/sample.pdf',
			),
			array(
				'id'               => 10002,
				'to_email'         => 'second@example.test, third@example.test',
				'subject'          => 'Historical plain text',
				'message'          => "Original\nLine 2",
				'headers'          => '',
				'attachments'      => 'false',
				'sent_date'        => '2024-02-03 10:15:00',
				'captured_gmt'     => '2024-02-03 04:45:00',
				'attachments_file' => '',
			),
			array(
				'id'               => 10003,
				'to_email'         => 'unicode@example.test',
				'subject'          => "Ünïcödé \"quoted\" 'subject' — ✓",
				'message'          => "Tab\tand\x1fseparator-like text",
				'headers'          => 'X-Synthetic: edge',
				'attachments'      => 'false',
				'sent_date'        => '2024-03-04 00:00:00',
				'captured_gmt'     => '2024-03-03 18:30:00',
				'attachments_file' => '',
			),
		);
		foreach ( $rows as $row ) {
			$this->assertSame( 1, $wpdb->insert( self::legacy_table(), $row ) );
		}
		update_option(
			'wpv_wml_settings',
			array(
				'deleteLogs' => true,
				'deleteDays' => 7,
			)
		);
	}

	/**
	 * Opens a second, independent connection to the test database.
	 *
	 * @param string|null $user     Database user (defaults to the test user).
	 * @param string|null $password Password.
	 */
	protected static function second_connection( ?string $user = null, ?string $password = null ): \wpdb {
		global $wpdb;
		$db = new \wpdb(
			$user ?? (string) DB_USER,
			$password ?? (string) DB_PASSWORD,
			(string) DB_NAME,
			(string) DB_HOST
		);
		// On multisite a new wpdb has no blog ID, so set_prefix() alone leaves
		// $db->prefix empty; select the current site explicitly.
		$db->set_prefix( $wpdb->base_prefix );
		if ( is_multisite() ) {
			$db->set_blog_id( get_current_blog_id() );
		}
		$db->suppress_errors( true );

		return $db;
	}

	/**
	 * Drops the legacy and companion tables for the current site.
	 */
	private function drop_tables(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::details_table() ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::legacy_table() ) );
	}
}

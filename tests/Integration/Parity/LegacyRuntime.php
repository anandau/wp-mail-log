<?php
/**
 * The unchanged v1.1.6 runtime (Phase 1A parity harness).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

/**
 * Loads the legacy classes from this repository (identical to main 2605662)
 * and registers their hooks for one test.
 */
final class LegacyRuntime implements Runtime {

	/**
	 * Repository root.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Loads the legacy classes.
	 */
	public function __construct() {
		$this->root = dirname( __DIR__, 3 );

		require_once $this->root . '/classes/db-table.php';
		require_once $this->root . '/classes/capture-mail.php';
		require_once $this->root . '/classes/settings.php';
		require_once $this->root . '/classes/api.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'legacy-1.1.6';
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot_capture(): void {
		add_filter( 'wp_mail', array( \WML\Classes\Capture_Mail::class, 'log_email' ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_REST_Server $server REST server for this test.
	 */
	public function boot_rest( \WP_REST_Server $server ): void {
		unset( $server );
		( new \WML\Classes\API() )->register_routes();
	}

	/**
	 * {@inheritDoc}
	 *
	 * The first call loads includes/bootstrap.php, whose last line creates the
	 * singleton and registers its hooks. Later calls construct a fresh instance,
	 * because the hooks of the first one were restored away after its test.
	 */
	public function boot_admin(): void {
		$constants = array(
			'WML_URL'     => 'http://example.org/wp-content/plugins/wp-mail-log/',
			'WML_PATH'    => $this->root . '/',
			'WML_BASE'    => 'wp-mail-log/wp-mail-log.php',
			'WML_FILE'    => $this->root . '/wp-mail-log.php',
			'WML_VERSION' => '1.1.6',
		);
		foreach ( $constants as $name => $value ) {
			if ( ! defined( $name ) ) {
				define( $name, $value ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- Legacy plugin constants, as wp-mail-log.php defines them.
			}
		}

		if ( class_exists( \WML\WP_MAIL_LOG::class, false ) ) {
			new \WML\WP_MAIL_LOG();
			return;
		}
		require_once $this->root . '/includes/bootstrap.php';
	}

	/**
	 * {@inheritDoc}
	 */
	public function prepare_storage(): void {}

	/**
	 * {@inheritDoc}
	 */
	public function drop_storage(): void {}

	/**
	 * {@inheritDoc}
	 */
	public function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'wml_entries';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, string> $row Every legacy column except id.
	 */
	public function insert_row( array $row ): int {
		global $wpdb;

		return 1 === $wpdb->insert( $this->table(), $row ) ? (int) $wpdb->insert_id : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fixture row in the disposable database.
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return list<array<string, string|null>>
	 */
	public function rows(): array {
		global $wpdb;

		return array_values( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', $this->table() ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the disposable database.
	}
}

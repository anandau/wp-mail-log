<?php
/**
 * Evidence recorder for the Phase 0B-2 report.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Data-layer proof against custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Integration\Proofs;

/**
 * Collects structured proof results and writes them as JSON when
 * WML_PROOF_EVIDENCE names a file. Values are synthetic only: no message
 * bodies, credentials or paths are recorded.
 */
final class Evidence {

	/**
	 * Collected entries by section.
	 *
	 * @var array<string, mixed>
	 */
	private static array $sections = array();

	/**
	 * Whether the shutdown writer is registered.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Records a section of evidence.
	 *
	 * @param string $section Section name.
	 * @param mixed  $data    JSON-serializable data.
	 */
	public static function record( string $section, mixed $data ): void {
		self::$sections[ $section ] = $data;

		if ( ! self::$registered ) {
			self::$registered = true;
			register_shutdown_function( array( self::class, 'write' ) );
		}
	}

	/**
	 * Writes collected evidence to WML_PROOF_EVIDENCE, merging with existing content.
	 */
	public static function write(): void {
		$path = getenv( 'WML_PROOF_EVIDENCE' );
		if ( false === $path || '' === $path || array() === self::$sections ) {
			return;
		}

		$existing              = is_file( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local evidence file.
		$merged                = array_merge( is_array( $existing ) ? $existing : array(), self::$sections );
		$merged['environment'] = array(
			'wordpress' => get_bloginfo( 'version' ),
			'php'       => PHP_VERSION,
			'mysql'     => $GLOBALS['wpdb']->db_server_info(),
			'multisite' => is_multisite(),
		);

		file_put_contents( $path, (string) wp_json_encode( $merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local evidence file.
	}
}

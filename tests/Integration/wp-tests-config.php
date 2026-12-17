<?php
/**
 * WordPress test suite configuration for a disposable database.
 *
 * All values come from the environment; there are no defaults for the
 * WordPress location or database so a misconfigured run fails instead of
 * touching a real site.
 *
 * @package WPVibes\WPMailLog
 */

// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constants and globals required by the WordPress test suite.

/**
 * Reads a required environment variable.
 *
 * @param string $name Variable name.
 */
function wml_tests_require_env( string $name ): string {
	$value = getenv( $name );
	if ( false === $value || '' === $value ) {
		fwrite( STDERR, "Missing required environment variable {$name} for integration tests.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Security.EscapeOutput.OutputNotEscaped
		exit( 1 );
	}
	return $value;
}

define( 'ABSPATH', rtrim( wml_tests_require_env( 'WP_CORE_DIR' ), '/' ) . '/' );
define( 'WP_DEFAULT_THEME', 'default' );
define( 'WP_DEBUG', true );

define( 'DB_NAME', wml_tests_require_env( 'WP_TESTS_DB_NAME' ) );
define( 'DB_USER', wml_tests_require_env( 'WP_TESTS_DB_USER' ) );
define( 'DB_PASSWORD', (string) getenv( 'WP_TESTS_DB_PASSWORD' ) );
define( 'DB_HOST', wml_tests_require_env( 'WP_TESTS_DB_HOST' ) );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$table_prefix = 'wmltests_';

define( 'WP_TESTS_DOMAIN', 'example.test' );
define( 'WP_TESTS_EMAIL', 'admin@example.test' );
define( 'WP_TESTS_TITLE', 'WP Mail Log Tests' );
define( 'WP_PHP_BINARY', 'php' );

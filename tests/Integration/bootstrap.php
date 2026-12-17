<?php
/**
 * Bootstrap for WordPress integration tests.
 *
 * The WordPress test suite drops and recreates tables in the configured
 * database. Before loading any WordPress file this bootstrap therefore:
 * - requires WML_DISPOSABLE_TEST=1;
 * - pins the vendored test library and this project's config, refusing
 *   environment overrides that point anywhere else;
 * - requires every database and core setting to be present.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

$wml_tests_root        = dirname( __DIR__, 2 );
$wml_tests_config_path = __DIR__ . '/wp-tests-config.php';
$wml_tests_library     = $wml_tests_root . '/vendor/wp-phpunit/wp-phpunit';

/**
 * Stops the run before anything touches a database.
 *
 * @param string $reason Why the run was refused.
 */
function wml_tests_refuse( string $reason ): never {
	fwrite( STDERR, 'Refusing to run integration tests: ' . $reason . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output.
	exit( 1 );
}

/**
 * Whether an environment override points somewhere other than the expected path.
 *
 * @param string $name     Environment variable name.
 * @param string $expected Path the run must use.
 */
function wml_tests_override_conflicts( string $name, string $expected ): bool {
	$value = getenv( $name );
	if ( false === $value || '' === $value ) {
		return false;
	}

	return realpath( $value ) !== realpath( $expected );
}

if ( '1' !== getenv( 'WML_DISPOSABLE_TEST' ) ) {
	wml_tests_refuse( 'set WML_DISPOSABLE_TEST=1 and use a disposable database.' );
}

if ( wml_tests_override_conflicts( 'WP_PHPUNIT__TESTS_CONFIG', $wml_tests_config_path ) ) {
	wml_tests_refuse( 'WP_PHPUNIT__TESTS_CONFIG points to a different config; unset it.' );
}

if ( wml_tests_override_conflicts( 'WP_TESTS_DIR', $wml_tests_library ) ) {
	wml_tests_refuse( 'WP_TESTS_DIR points to a different test library; unset it.' );
}

if ( false !== getenv( 'WP_PHPUNIT__TABLE_PREFIX' ) ) {
	wml_tests_refuse( 'WP_PHPUNIT__TABLE_PREFIX is not supported; the project config sets the prefix.' );
}

foreach ( array( 'WP_CORE_DIR', 'WP_TESTS_DB_NAME', 'WP_TESTS_DB_USER', 'WP_TESTS_DB_HOST' ) as $wml_tests_required ) {
	$wml_tests_value = getenv( $wml_tests_required );
	if ( false === $wml_tests_value || '' === $wml_tests_value ) {
		wml_tests_refuse( "missing required environment variable {$wml_tests_required}." );
	}
}

if ( ! is_file( rtrim( (string) getenv( 'WP_CORE_DIR' ), '/' ) . '/wp-settings.php' ) ) {
	wml_tests_refuse( 'WP_CORE_DIR is not a WordPress core directory.' );
}

if ( ! is_file( $wml_tests_library . '/includes/bootstrap.php' ) ) {
	wml_tests_refuse( 'the vendored WordPress test library is missing; run composer install.' );
}

require_once $wml_tests_root . '/vendor/autoload.php';

// The core test bootstrap loads this file directly instead of consulting WP_PHPUNIT__TESTS_CONFIG.
define( 'WP_TESTS_CONFIG_FILE_PATH', $wml_tests_config_path ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by the WordPress test suite.
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $wml_tests_root . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by the WordPress test suite.

require $wml_tests_library . '/includes/bootstrap.php';

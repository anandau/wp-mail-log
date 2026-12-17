<?php
/**
 * Bootstrap for WordPress integration tests.
 *
 * The WordPress test suite drops and recreates tables in the configured
 * database, so it refuses to run unless explicitly pointed at a disposable one.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI test bootstrap output.

if ( '1' !== getenv( 'WML_DISPOSABLE_TEST' ) ) {
	fwrite( STDERR, "Refusing to run integration tests: set WML_DISPOSABLE_TEST=1 and use a disposable database.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	exit( 1 );
}

$wml_tests_root = dirname( __DIR__, 2 );

require_once $wml_tests_root . '/vendor/autoload.php';

if ( false === getenv( 'WP_PHPUNIT__TESTS_CONFIG' ) ) {
	// wp-phpunit reads its config location from this environment variable.
	putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
}

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $wml_tests_root . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by the WordPress test suite.

$wml_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( false === $wml_tests_dir || '' === $wml_tests_dir ) {
	$wml_tests_dir = $wml_tests_root . '/vendor/wp-phpunit/wp-phpunit';
}

require $wml_tests_dir . '/includes/bootstrap.php';

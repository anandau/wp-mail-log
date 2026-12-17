<?php
/**
 * Minimal copies of WordPress path helpers for unit tests that run without WordPress.
 *
 * Behaviour copied from wp-includes/functions.php and formatting.php (WordPress 6.9).
 *
 * @package WPVibes\WPMailLog
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Stand-ins for core functions in unit tests only.

/**
 * Normalizes a filesystem path (subset of core behaviour: slashes only).
 *
 * @param string $path Path.
 */
function wp_normalize_path( string $path ): string {
	$path = str_replace( '\\', '/', $path );
	$path = (string) preg_replace( '|(?<=.)/+|', '/', $path );
	if ( ':' === substr( $path, 1, 1 ) ) {
		$path = ucfirst( $path );
	}
	return $path;
}

/**
 * Appends a trailing slash.
 *
 * @param string $value Value.
 */
function trailingslashit( string $value ): string {
	return rtrim( $value, '/\\' ) . '/';
}

/**
 * Sanitizes a key (lowercase alphanumerics, dashes and underscores).
 *
 * @param string $key Key.
 */
function sanitize_key( string $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
}

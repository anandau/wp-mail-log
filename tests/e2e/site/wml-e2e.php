<?php
/**
 * Must-use plugin for the disposable end-to-end site only (checkpoint 1E-3).
 *
 * Never shipped: tests/ is not part of the plugin package.
 *
 * No email leaves the site: every wp_mail() call is answered here, after the
 * plugin has captured it. A subject containing "[fail]" is reported as a
 * PHPMailer critical failure, the way core reports one.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

/*
 * Screen report only (tests/e2e/specs/0-screens.spec.ts): with this cookie,
 * report an older WordPress so the plugin shows its unsupported-platform
 * notice instead of loading. Must-use plugins load before plugins.
 */
if ( isset( $_COOKIE['wml_e2e_old_wp'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
	$GLOBALS['wp_version'] = '6.8.3'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
}

add_filter(
	'pre_wp_mail',
	static function ( $result, array $atts ) {
		if ( null !== $result ) {
			return $result;
		}
		if ( str_contains( (string) ( $atts['subject'] ?? '' ), '[fail]' ) ) {
			do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', 'Synthetic failure', array( 'phpmailer_exception_code' => 2 ) ) );

			return false;
		}

		return true;
	},
	10,
	2
);

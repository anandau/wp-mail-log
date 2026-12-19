<?php
/**
 * Must-use plugin for the disposable end-to-end site only (checkpoint 1E-3).
 *
 * Never shipped: tests/ is not part of the plugin package.
 *
 * - No email leaves the site: every wp_mail() call is answered here, after
 *   the plugin has captured it. A subject containing "[fail]" is reported as
 *   a PHPMailer critical failure, the way core reports one.
 * - With the option `wml_e2e_candidate` set, the rebuilt runtime (src/) is
 *   loaded in place of v1.1.6, which wp-mail-log.php still loads until 1F.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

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

if ( get_option( 'wml_e2e_candidate' ) && is_file( WP_PLUGIN_DIR . '/wp-mail-log/vendor/autoload.php' ) ) {
	require_once WP_PLUGIN_DIR . '/wp-mail-log/vendor/autoload.php';
	$GLOBALS['wml_e2e_plugin'] = new \WPVibes\WPMailLog\Bootstrap\Plugin( $GLOBALS['wpdb'], WP_PLUGIN_DIR . '/wp-mail-log' );
	$GLOBALS['wml_e2e_plugin']->register_lifecycle();
	add_action( 'rest_api_init', array( $GLOBALS['wml_e2e_plugin'], 'register_rest_routes' ) );
}

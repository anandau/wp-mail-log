<?php
/**
 * Plugin Name: WP Mail Log
 * Description: WP Mail Log helps you to Log and view all emails from WordPress.
 * Plugin URI: https://wpvibes.com/
 * Author: WPVibes
 * Version: 2.0.0-beta.7
 * Requires at least: 6.9
 * Requires PHP: 8.1
 * Author URI: https://wpvibes.com/
 * License:      GNU General Public License v2 or later
 * License URI:  http://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wpv-wml
 *
 * Entry point (checkpoint 1F cutover). This file must stay parseable by old
 * PHP versions: the platform check below runs before any code under src/
 * (PHP 8.1 syntax) is loaded, so an unsupported site gets an admin notice
 * instead of a fatal error, and keeps sending mail.
 *
 * @package WPVibes\WPMailLog
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Kept from v1.1.6 for code that may read them.
define( 'WML_URL', plugins_url( '/', __FILE__ ) );
define( 'WML_PATH', plugin_dir_path( __FILE__ ) );
define( 'WML_BASE', plugin_basename( __FILE__ ) );
define( 'WML_FILE', __FILE__ );
define( 'WML_VERSION', '2.0.0-beta.7' );

/**
 * Whether this site meets the minimum PHP and WordPress versions.
 *
 * @return bool
 */
function wml_platform_supported() {
	return version_compare( PHP_VERSION, '8.1', '>=' )
		&& version_compare( (string) $GLOBALS['wp_version'], '6.9', '>=' );
}

if ( ! wml_platform_supported() ) {
	// Nothing is logged or changed; the stored logs stay as they are.
	add_action(
		'admin_notices',
		function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: current PHP version, 2: current WordPress version. */
						__( 'WP Mail Log needs PHP 8.1 or later and WordPress 6.9 or later, so it is not logging emails. This site runs PHP %1$s and WordPress %2$s. Your existing email logs are kept.', 'wpv-wml' ),
						PHP_VERSION,
						(string) $GLOBALS['wp_version']
					)
				)
			);
		}
	);
	return;
}

spl_autoload_register(
	function ( $class_name ) {
		$prefix = 'WPVibes\\WPMailLog\\';
		if ( 0 !== strpos( $class_name, $prefix ) || 0 === strpos( $class_name, $prefix . 'Vendor\\' ) ) {
			return;
		}
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $file ) ) {
			require $file;
		}
	}
);

// The review reminder (D13): added to the release ZIP only; the plugin works without it.
if ( is_file( __DIR__ . '/vendor-prefixed/autoload.php' ) ) {
	require __DIR__ . '/vendor-prefixed/autoload.php';
}

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( \WPVibes\WPMailLog\Vendor\WPVibes\ReviewReminder\ReviewReminder::class ) ) {
			return;
		}
		\WPVibes\WPMailLog\Vendor\WPVibes\ReviewReminder\ReviewReminder::register(
			array(
				'plugin_slug'     => 'wp-mail-log',
				'plugin_name'     => 'WP Mail Log',
				'plugin_file'     => WML_FILE,
				'text_domain'     => 'wpv-wml',
				'triggers'        => array(
					'time'  => 5 * DAY_IN_SECONDS,
					'usage' => array(
						'option_key' => 'emails_logged',
						'threshold'  => 10,
					),
				),
				'trigger_logic'   => 'OR',
				'screens'         => array( 'toplevel_page_wp-mail-log' ),
				'capability'      => 'manage_options',
				'icon_url'        => WML_URL . 'assets/images/wp-mail-log-logo.svg',
				'message_heading' => 'Enjoying WP Mail Log?',
				'message_body'    => "Glad it's helping you keep an eye on your emails! If it's been useful, a quick review on WordPress.org would mean a lot to our team and helps other folks discover the plugin.",
			)
		);
	}
);

$GLOBALS['wml_plugin'] = new \WPVibes\WPMailLog\Bootstrap\Plugin( $GLOBALS['wpdb'], __DIR__ );
$GLOBALS['wml_plugin']->register_lifecycle();
add_action( 'rest_api_init', array( $GLOBALS['wml_plugin'], 'register_rest_routes' ) );
register_activation_hook( __FILE__, array( $GLOBALS['wml_plugin'], 'activate' ) );
register_deactivation_hook( __FILE__, array( $GLOBALS['wml_plugin'], 'deactivate' ) );

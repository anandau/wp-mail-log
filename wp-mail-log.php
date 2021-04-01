<?php

/**
 * Plugin Name: WP Mail Log
 * Description: WP Mail Log helps you to Log and view all emails from WordPress.
 * Plugin URI: https://wpvibes.com/
 * Author: WPVibes
 * Version: 0.3
 * Author URI: https://wpvibes.com/
 * License:      GNU General Public License v2 or later
 * License URI:  http://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wml-wts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}


define( 'WML_URL', plugins_url( '/', __FILE__ ) );
define( 'WML_PATH', plugin_dir_path( __FILE__ ) );
define( 'WML_BASE', plugin_basename( __FILE__ ) );
define( 'WML_FILE', __FILE__ );
define( 'WML_VERSION', '0.3' );

function wml_activate() {
	wp_schedule_event( time(), 'hourly', 'wpv/wml/delete_logs' );
}

function wml_deactivate() {
	wp_clear_scheduled_hook( 'wpv/wml/delete_logs' );
}
// register_activation_hook(__FILE__, 'wml_activate');
// register_deactivation_hook(__FILE__, 'wml_deactivate');

require WML_PATH . 'includes/bootstrap.php';

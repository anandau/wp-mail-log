<?php

namespace WML;

use WML\Classes\Shortcode;

class WP_MAIL_LOG {


	public static $instance;

	public $helper;

	public static function get_instance() {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function __construct() {
		$this->_includes();
		$this->register_autoloader();

		// for frontend scripts & styles
		add_action( 'wp_enqueue_scripts', [ $this, '_enqueue_scripts' ] );

		// for admin scripts & styles
		add_action( 'admin_enqueue_scripts', [ $this, '_admin_enqueue_scripts' ] );
		//Add Adimn Menu Setting Page
        add_action('admin_menu', [$this, 'admin_menu'], 9);
        //Create Table
        add_action('plugins_loaded', ['WML\Classes\DbTable', 'wml_plugin_activated']);
        // Caputure Mail Register Filter
        add_filter('wp_mail', ['WML\Classes\Capture_Mail', 'log_email']);
		$shortcode = new Shortcode();
	}

	public function admin_menu(){
        add_menu_page(
            __('WP Mail Log' , 'wpv-wml'),
            __('WP Log' , 'wpv-wml'),
            'manage_options',
            'wp-mail-log',
            array( $this, 'create_wp_mail_page' ),
            'dashicons-chart-line',
            '5'
        );
    }

    public function create_wp_mail_page(){
        echo '<div class="wrap">';
        echo '<h1>WP Mail LOG <span style="font-size:50%;">'.WML_VERSION.'</span></h1>';
        echo '</div>';
    }

	function _admin_enqueue_scripts() {

	}


	public function _includes() {

	}

	public function _enqueue_scripts() {

	}

	private function register_autoloader() {
		spl_autoload_register( [ __CLASS__, 'autoload' ] );
	}

	public function autoload( $class ) {

		if ( 0 !== strpos( $class, __NAMESPACE__ ) ) {
			return;
		}

		if ( ! class_exists( $class ) ) {

			$filename = strtolower(
				preg_replace(
					[ '/^' . __NAMESPACE__ . '\\\/', '/([a-z])([A-Z])/', '/_/', '/\\\/' ],
					[ '', '$1-$2', '-', DIRECTORY_SEPARATOR ],
					$class
				)
			);

			$filename = WML_PATH . $filename . '.php';

			if ( is_readable( $filename ) ) {
				include $filename;
			}
		}
	}
}

WP_MAIL_LOG::get_instance();

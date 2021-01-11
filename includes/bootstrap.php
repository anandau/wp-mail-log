<?php

namespace WML;

use WML\Classes\Shortcode;

class WP_MAIL_LOG
{


	public static $instance;

	public $helper;

	public static function get_instance()
	{
		if (!isset(self::$instance)) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function __construct()
	{
		$this->_includes();
		$this->register_autoloader();

		// for frontend scripts & styles
		add_action('wp_enqueue_scripts', [$this, '_enqueue_scripts']);
		add_action('rest_api_init', [$this, 'init_rest_api']);
		//Add Adimn Menu Setting Page
		add_action('admin_menu', [$this, 'admin_menu'], 9);
		//Create Table
		add_action('plugins_loaded', ['WML\Classes\DbTable', 'wml_plugin_activated']);
		// Caputure Mail Register Filter
		add_filter('wp_mail', ['WML\Classes\Capture_Mail', 'log_email']);
		$shortcode = new Shortcode();
		// for admin scripts & styles
		add_action('admin_enqueue_scripts', [$this, '_admin_enqueue_scripts']);
	}

	public function admin_menu()
	{
		add_menu_page(
			__('WP Mail Log', 'wpv-wml'),
			__('WP Log', 'wpv-wml'),
			'manage_options',
			'wp-mail-log',
			array($this, 'create_wp_mail_page'),
			'dashicons-chart-line',
			'5'
		);
	}

	public function create_wp_mail_page()
	{ ?>
		<div class="wrap">
			<h1>WP Mail LOG <span style="font-size:50%;"><?php echo WML_VERSION; ?></span></h1>
			<div id="wp-log"></div>
		</div>
<?php
	}

	function _admin_enqueue_scripts()
	{
		wp_enqueue_style('log-style', WML_URL . 'assets/js/app.css', [], WML_VERSION);
		wp_enqueue_script('log-js', WML_URL . 'assets/js/app.js', [], WML_VERSION,   true);
		wp_localize_script('log-js', 'WmlGlobalVar', [
			'site_url'        => site_url(),
			'ajax_url'        => admin_url('admin-ajax.php'),
			'admin_url'       => admin_url(),
			'rest_url'        => get_rest_url(),
			'fv_version'      => WML_VERSION,
			'nonce'           => wp_create_nonce('wp_rest'),
			'ajax_nonce'      => wp_create_nonce('fv_ajax_nonce'),
		]);
	}

	function init_rest_api()
	{
		$controllers = [
			new \WML\Classes\Api,
		];
		// echo "<pre>";
		// print_r($controllers);
		// echo "</pre>";
		foreach ($controllers as $controller) {
			$controller->register_routes();
		}
	}


	public function _includes()
	{
	}

	public function _enqueue_scripts()
	{
	}

	private function register_autoloader()
	{
		spl_autoload_register([__CLASS__, 'autoload']);
	}

	public function autoload($class)
	{

		if (0 !== strpos($class, __NAMESPACE__)) {
			return;
		}

		if (!class_exists($class)) {

			$filename = strtolower(
				preg_replace(
					['/^' . __NAMESPACE__ . '\\\/', '/([a-z])([A-Z])/', '/_/', '/\\\/'],
					['', '$1-$2', '-', DIRECTORY_SEPARATOR],
					$class
				)
			);

			$filename = WML_PATH . $filename . '.php';

			if (is_readable($filename)) {
				include $filename;
			}
		}
	}
}

WP_MAIL_LOG::get_instance();

<?php

namespace WML;

use WML\Classes\Shortcode;

class WP_MAIL_LOG
{


	private $wml_title = "WP Mail Log";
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

		//Register Rest API
		add_action('rest_api_init', [$this, 'init_rest_api']);

		//Add Adimn Menu Setting Page
		add_action('admin_menu', [$this, 'admin_menu'], 9);

		//Add Setting Page Header
		add_action('in_admin_header',  array($this, 'in_admin_header'));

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
			__('WP Mail Log', 'wpv-wml'),
			'manage_options',
			'wp-mail-log',
			array($this, 'create_wp_mail_page'),
			'dashicons-chart-line',
			'5'
		);
		add_submenu_page('wp-mail-log', __('WP Mail Logs', 'wpv-wml'), __('Emails Logs', 'wpv-wml'), 'publish_posts', 'wp-mail-log', array($this, 'create_wp_mail_page'), 1);
		add_submenu_page('wp-mail-log', __('WP Mail Analytics', 'wpv-wml'), 'Emails Analytics', 'publish_posts', 'wp-mail-analytics', array($this, 'show_mail_analytics'), 2);
	}


	public function in_admin_header()
	{
		$nav_links = $this->get_nav_links();
		$current_screen = get_current_screen();
		if (!isset($nav_links[$current_screen->id])) {
			return;
		} ?>
		<div class="wml-topbar">
			<div class="wml-branding">
				<h1><?php echo $this->wml_title; ?></h1>
				<span class="wml-version"><?php echo WML_VERSION; ?></span>
			</div>
			<nav class="wml-nav">
				<ul>
					<?php
					if (isset($nav_links) && count($nav_links)) {
						foreach ($nav_links as $id => $link) {

							if ($link['top_nav'] === false) {
								continue;
							}

							$active = ($current_screen->id === $id) ? 'wml-nav-active' : '';
							$target = $link['label'] === 'Get Support' ? 'target="_blank"' : '';
					?>
							<li class="<?php echo $active; ?>">
								<a <?php echo $target; ?> href="<?php echo $link['link']; ?>"><?php echo $link['label']; ?></a>
							</li>
					<?php
						}
					}
					?>
				</ul>
			</nav>
		</div>

	<?php
	}

	function get_nav_links()
	{

		$nav = [
			'toplevel_page_wp-mail-log' => [
				'label' => __('Email Logs', 'wpv-wml'),
				'link'  => admin_url('admin.php?page=wp-mail-log'),
				'top_nav' => true
			],

			'wp-mail-log_page_wp-mail-analytics' => [
				'label' => __('Email Analytics', 'wpv-wml'),
				'link'  => admin_url('admin.php?page=wp-mail-analytics'),
				'top_nav' => true
			],
		];

		$nav = apply_filters('wml/nav_links', $nav);

		return $nav;
	}

	public function create_wp_mail_page()
	{ ?>
		<div class="wml-content-section">
			<div id="wml-content"></div>
		</div>
	<?php
	}

	public function show_mail_analytics()
	{
	?>
		<div class="wml-content-section">
			<div id="wp-log wml-extra"></div>
		</div>
<?php	}

	function _admin_enqueue_scripts()
	{
		wp_enqueue_style('wml-admin-style', WML_URL . 'assets/css/admin.css', [], WML_VERSION);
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

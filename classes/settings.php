<?php

namespace WML\Classes;

class Settings {


	private static $instance = null;

	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function __construct() {
		add_action( 'wp_ajax_fv_save_config', array( $this, 'fv_save_config' ) );
	}

	public function get() {
		// set default array
		$defaults = array(
			'deleteLogs'               => false,
			'deleteDays'               => 7,
		);

		// fetch from db
		$settings = get_option( 'wpv_wml_settings' );

		// merge

		$settings = wp_parse_args( $settings, $defaults );

		// return
		return $settings;
	}

	public function wml_save_config($data) {

		$wpv_wml_settings = array();
		$wpv_wml_settings['deleteDays'] = $data['deleteDays'];
		$wpv_wml_settings['deleteLogs'] = $data['deleteLogs'];
		
		$message = array();
		if ( current_user_can( 'manage_options' ) ) {
			// phpcs:ignore
			$wpv_wml_settings     = update_option( 'wpv_wml_settings', $wpv_wml_settings, false );
			$message['status']  = 'success';
			$message['message'] = 'Settings Saved';
			return $message;
		}
	}
}

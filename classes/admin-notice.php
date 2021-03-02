<?php

namespace WML\Classes;

class Admin_Notice {

	public static $instance;

	public $module_manager;

	public static function get_instance() {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function __construct() {
		add_filter( 'wpv-mail/admin_notices', array( $this, 'review_notice' ) );
	}

	function review_notice( $notice ) {
		
		$download_later = get_transient( 'wml_remind_later' );

		$wml_review = get_option( 'wml_review' );
		
		if ( $wml_review === 'done' || $download_later ) {
			return $notice;
		}
		
		global $wpdb;
		$rowcount       = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wml_entries" );
		
		if ( $rowcount > 10 ) {
			$notice[] = 'wpv_mail_review';
			return $notice;
		}
	}
}

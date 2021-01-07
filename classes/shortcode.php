<?php
namespace WML\Classes;


class Shortcode {

	public function __construct() {
		add_shortcode( 'ps_test_shortcode', [$this, 'ps_test_shortcode'] );
	}

	function ps_test_shortcode( $atts ) {
		return 'Hello Test';
	}

}
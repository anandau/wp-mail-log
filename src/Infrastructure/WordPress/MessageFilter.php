<?php
/**
 * The v1.1.6 HTML filter for stored and listed messages.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

/**
 * Applies wp_kses() with the post tag set plus <style>, as v1.1.6 does on capture and in the list.
 */
final class MessageFilter {

	/**
	 * Filters HTML.
	 *
	 * @param string $html Input HTML.
	 */
	public static function kses( string $html ): string {
		$allowed = array();
		foreach ( wp_kses_allowed_html( 'post' ) as $tag => $attributes ) {
			$allowed[ (string) $tag ] = is_array( $attributes ) ? $attributes : array();
		}
		$allowed['style'] = array();

		return wp_kses( $html, $allowed );
	}
}

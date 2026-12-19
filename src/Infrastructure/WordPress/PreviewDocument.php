<?php
/**
 * The isolated preview of a stored email body (checkpoint 1D-2).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use WP_HTML_Tag_Processor;

/**
 * Builds a standalone HTML document from a stored body, and the response
 * headers that isolate it. The admin shows it only in a sandboxed iframe.
 *
 * Isolation does not depend on cleaning the HTML: the Content-Security-Policy
 * runs the document in a sandbox without scripts, forms, popups or same-origin
 * access, and allows no remote request (images, styles and fonts only as
 * `data:`). The few HTML features that act outside the CSP are made inert
 * by removing attributes, without changing the stored body:
 * - `<meta http-equiv>` (a refresh would navigate the frame to a remote page);
 * - `<base href>` and `<base target>`;
 * - `href` on `<link>` (prefetch and DNS hints);
 * - `ping` on links.
 */
final class PreviewDocument {

	/**
	 * Content-Security-Policy of every preview.
	 */
	public const CSP = "sandbox; default-src 'none'; img-src data:; style-src 'unsafe-inline'; font-src data:; media-src data:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'";

	/**
	 * Response headers of every preview.
	 *
	 * @return array<string, string>
	 */
	public static function headers(): array {
		return array(
			'Content-Type'                 => 'text/html; charset=UTF-8',
			'Content-Security-Policy'      => self::CSP,
			'X-Content-Type-Options'       => 'nosniff',
			'X-Frame-Options'              => 'SAMEORIGIN',
			'Referrer-Policy'              => 'no-referrer',
			'Cache-Control'                => 'no-store, private',
			'X-DNS-Prefetch-Control'       => 'off',
			'Cross-Origin-Resource-Policy' => 'same-origin',
		);
	}

	/**
	 * The preview document for a body.
	 *
	 * A body is shown as HTML when its headers say `text/html`, or when they
	 * name no content type and the body contains HTML markup; otherwise it is
	 * shown as escaped plain text, as `wp_mail()` sends it by default.
	 *
	 * @param string   $message Body as stored.
	 * @param string[] $headers Header lines as stored.
	 *
	 * @phpstan-param list<string> $headers
	 */
	public static function build( string $message, array $headers ): string {
		$type = self::content_type( $headers );
		$html = 'text/html' === $type || ( null === $type && 1 === preg_match( '/<\s*\/?\s*(html|head|body|div|p|br|table|tr|td|a|span|img|h[1-6]|ul|ol|li|strong|em|b|i|u|font|center|style)\b/i', $message ) );

		if ( ! $html ) {
			return '<!DOCTYPE html><html><head><meta charset="utf-8"><style>body{margin:16px;font:14px/1.5 ui-monospace,monospace;white-space:pre-wrap;overflow-wrap:anywhere}</style></head><body>' . esc_html( $message ) . '</body></html>';
		}

		$inert = self::inert( $message );
		if ( 1 === preg_match( '/<\s*html\b/i', $inert ) ) {
			return $inert;
		}

		return '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $inert . '</body></html>';
	}

	/**
	 * The body with the attributes that act outside the CSP removed.
	 *
	 * @param string $html Body.
	 */
	private static function inert( string $html ): string {
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			switch ( $tags->get_tag() ) {
				case 'META':
					$tags->remove_attribute( 'http-equiv' );
					break;
				case 'BASE':
					$tags->remove_attribute( 'href' );
					$tags->remove_attribute( 'target' );
					break;
				case 'LINK':
					$tags->remove_attribute( 'href' );
					break;
			}
			$tags->remove_attribute( 'ping' );
		}

		return $tags->get_updated_html();
	}

	/**
	 * The MIME type of the last Content-Type header, lowercased, or null.
	 *
	 * @param string[] $headers Header lines.
	 *
	 * @phpstan-param list<string> $headers
	 */
	private static function content_type( array $headers ): ?string {
		$type = null;
		foreach ( $headers as $line ) {
			if ( 1 === preg_match( '/^\s*content-type\s*:\s*([^;\s]+)/i', $line, $match ) ) {
				$type = strtolower( $match[1] );
			}
		}

		return $type;
	}
}

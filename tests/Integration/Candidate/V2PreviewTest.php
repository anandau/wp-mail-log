<?php
/**
 * The isolated preview (checkpoint 1D-2).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Synthetic email bodies, not page output.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WPMailLog\Infrastructure\WordPress\PreviewDocument;

/**
 * Isolation headers, inert HTML, plain-text bodies, permissions and serving
 * the document as HTML instead of JSON.
 *
 * @covers \WPVibes\WPMailLog\Rest\V2\LogRoutes
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\PreviewDocument
 * @group candidate
 */
final class V2PreviewTest extends V2TestCase {

	/**
	 * The document of a successful preview.
	 *
	 * @param string $route Route.
	 */
	private function document( string $route ): string {
		$response = $this->get( $route );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( PreviewDocument::headers(), $response->get_headers() );
		$data = $response->get_data();
		$this->assertIsString( $data );

		return $data;
	}

	/**
	 * Every preview is sandboxed, allows no remote request and is never cached.
	 */
	public function test_isolation_headers(): void {
		$headers = PreviewDocument::headers();
		$csp     = array_map( 'trim', explode( ';', $headers['Content-Security-Policy'] ) );
		$this->assertSame( 'sandbox', $csp[0], 'A bare sandbox: no scripts, forms, popups, top navigation or same origin.' );
		foreach ( array( "default-src 'none'", 'img-src data:', "style-src 'unsafe-inline'", 'font-src data:', 'media-src data:', "base-uri 'none'", "form-action 'none'", "frame-ancestors 'self'" ) as $directive ) {
			$this->assertContains( $directive, $csp );
		}
		$this->assertStringNotContainsString( 'http', $headers['Content-Security-Policy'], 'No remote source is allowed.' );
		$this->assertStringNotContainsString( 'script', $headers['Content-Security-Policy'] );
		$this->assertSame( 'text/html; charset=UTF-8', $headers['Content-Type'] );
		$this->assertSame( 'nosniff', $headers['X-Content-Type-Options'] );
		$this->assertSame( 'no-referrer', $headers['Referrer-Policy'] );
		$this->assertSame( 'no-store, private', $headers['Cache-Control'] );
		$this->assertSame( 'SAMEORIGIN', $headers['X-Frame-Options'] );
		$this->assertSame( 'off', $headers['X-DNS-Prefetch-Control'] );
	}

	/**
	 * HTML that acts outside the CSP is made inert; everything else is kept,
	 * and the stored body is unchanged.
	 */
	public function test_html_is_made_inert(): void {
		global $wpdb;
		$body  = '<html><head><meta http-equiv="refresh" content="0;url=https://tracker.example.test/"><base href="https://evil.example.test/" target="_top">'
			. '<link rel="dns-prefetch" href="https://dns.example.test"><link rel="stylesheet" href="https://css.example.test/a.css"></head>'
			. '<body><p style="color:red">Hello</p><a href="https://example.test/x" ping="https://ping.example.test">Link</a>'
			. '<img src="https://pixel.example.test/p.gif"><script>alert(1)</script></body></html>';
		$email = $this->insert_email(
			array(
				'message' => $body,
				'headers' => array( 'Content-Type: text/html; charset=UTF-8' ),
			)
		);

		$html = $this->document( "/wml/v2/logs/{$email}/preview" );
		foreach ( array( 'http-equiv', 'evil.example.test', 'dns.example.test', 'css.example.test', 'ping.example.test', '_top' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $html, $gone );
		}
		$this->assertStringContainsString( '<p style="color:red">Hello</p>', $html );
		$this->assertStringContainsString( 'href="https://example.test/x"', $html, 'Links stay; the sandbox blocks top navigation and popups.' );
		$this->assertStringContainsString( 'https://pixel.example.test/p.gif', $html, 'Remote images stay in the markup; the CSP blocks loading them.' );
		$this->assertSame( $body, $wpdb->get_var( $wpdb->prepare( 'SELECT message FROM %i WHERE email_id = %d', $wpdb->prefix . 'wml_emails', $email ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the fixture.
	}

	/**
	 * A fragment is wrapped in a document with a charset.
	 */
	public function test_fragment_is_wrapped(): void {
		$email = $this->insert_email( array( 'message' => '<p>Fragment ✓</p>' ) );
		$this->assertSame( '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><p>Fragment ✓</p></body></html>', $this->document( "/wml/v2/logs/{$email}/preview" ) );
	}

	/**
	 * Plain text, by header or by content, is escaped and kept as written.
	 */
	public function test_plain_text_is_escaped(): void {
		$declared = $this->insert_email(
			array(
				'message' => "<b>not bold</b>\nLine 2 & more",
				'headers' => array( 'Content-Type: text/plain; charset=UTF-8' ),
			)
		);
		$html     = $this->document( "/wml/v2/logs/{$declared}/preview" );
		$this->assertStringContainsString( "&lt;b&gt;not bold&lt;/b&gt;\nLine 2 &amp; more", $html );
		$this->assertStringNotContainsString( '<b>', $html );

		$undeclared = $this->insert_email( array( 'message' => "Reset link: https://example.test/?key=a&b=<c>\nThanks" ) );
		$this->assertStringContainsString( 'key=a&amp;b=&lt;c&gt;', $this->document( "/wml/v2/logs/{$undeclared}/preview" ) );
	}

	/**
	 * Old rows have a preview too; copied rows and unknown IDs get 404.
	 */
	public function test_old_row_preview(): void {
		$old    = $this->insert_legacy( array( 'message' => '<p>Old <em>body</em></p>' ) );
		$copied = $this->insert_legacy();
		$this->copy_legacy( $copied );

		$this->assertStringContainsString( '<p>Old <em>body</em></p>', $this->document( "/wml/v2/old-log/{$old}/preview" ) );
		$this->assert_error( $this->get( "/wml/v2/old-log/{$copied}/preview" ), 'wml_not_found', 404 );
		$this->assert_error( $this->get( '/wml/v2/logs/999999/preview' ), 'wml_not_found', 404 );
	}

	/**
	 * Only manage_options users get a preview.
	 */
	public function test_preview_needs_manage_options(): void {
		$email = $this->insert_email();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assert_error( $this->get( "/wml/v2/logs/{$email}/preview" ), 'rest_forbidden', 403 );
		wp_set_current_user( 0 );
		$this->assert_error( $this->get( "/wml/v2/logs/{$email}/preview" ), 'rest_forbidden', 401 );
	}

	/**
	 * The server sends a preview's document as HTML; errors and other routes stay JSON.
	 */
	public function test_preview_is_served_as_html(): void {
		$email = $this->insert_email( array( 'message' => '<p>Served</p>' ) );
		$serve = function ( string $route, string $method = 'GET' ): array {
			$request  = new WP_REST_Request( $method, $route );
			$response = rest_ensure_response( rest_do_request( $request ) );
			ob_start();
			$served = apply_filters( 'rest_pre_serve_request', false, $response, $request, rest_get_server() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, called as WP_REST_Server::serve_request() does.

			return array( $served, (string) ob_get_clean() );
		};

		list( $served, $output ) = $serve( "/wml/v2/logs/{$email}/preview" );
		$this->assertTrue( $served );
		$this->assertSame( '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><p>Served</p></body></html>', $output );

		$this->assertSame( array( true, '' ), $serve( "/wml/v2/logs/{$email}/preview", 'HEAD' ) );
		$this->assertSame( array( false, '' ), $serve( '/wml/v2/logs/999999/preview' ), 'A 404 stays JSON.' );
		$this->assertSame( array( false, '' ), $serve( "/wml/v2/logs/{$email}" ), 'The detail route stays JSON.' );
	}

	/**
	 * A preview response is not mistaken for another route's string response.
	 */
	public function test_only_preview_routes_are_served_as_html(): void {
		$routes   = rest_get_server()->get_routes( 'wml/v2' );
		$previews = array_values( array_filter( array_keys( $routes ), static fn( string $route ): bool => str_ends_with( $route, '/preview' ) ) );
		$this->assertSame( array( '/wml/v2/logs/(?P<id>\\d+)/preview', '/wml/v2/old-log/(?P<id>\\d+)/preview' ), $previews );

		$fake = new WP_REST_Response( '<p>not a preview</p>' );
		ob_start();
		$this->assertFalse( apply_filters( 'rest_pre_serve_request', false, $fake, new WP_REST_Request( 'GET', '/wml/v2/failures' ), rest_get_server() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$this->assertSame( '', ob_get_clean() );
	}
}

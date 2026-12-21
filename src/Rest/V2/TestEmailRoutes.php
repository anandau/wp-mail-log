<?php
/**
 * The wml/v2 test email route (Phase 2, 2B).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Rest\V2;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPVibes\WPMailLog\Application\Diagnostics\TestEmailService;

/**
 * `POST wml/v2/test-email` (Phase 2, 2B, D57 A): administrators only.
 */
final class TestEmailRoutes {

	/**
	 * Creates the routes.
	 *
	 * @param TestEmailService $tests Sends the test.
	 * @param LogRoutes        $logs  Shared permission check.
	 */
	public function __construct(
		private readonly TestEmailService $tests,
		private readonly LogRoutes $logs,
	) {}

	/**
	 * Registers the route.
	 */
	public function register(): void {
		register_rest_route(
			LogRoutes::NAMESPACE,
			'/test-email',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send' ),
					'permission_callback' => array( $this->logs, 'can_manage' ),
					'args'                => array(
						'to'      => array(
							'type'     => 'string',
							'required' => true,
						),
						'subject' => array(
							'type'    => 'string',
							'default' => '',
						),
						'message' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				),
			)
		);
	}

	/**
	 * Validates the form and sends the test.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function send( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$to = trim( self::text( $request->get_param( 'to' ) ) );
		if ( ! is_email( $to ) || sanitize_email( $to ) !== $to ) {
			return new WP_Error( 'invalid_email', __( 'Enter a valid email address.', 'wpv-wml' ), array( 'status' => 400 ) );
		}
		$subject = sanitize_text_field( self::text( $request->get_param( 'subject' ) ) );
		$message = sanitize_textarea_field( self::text( $request->get_param( 'message' ) ) );
		if ( mb_strlen( $subject ) > TestEmailService::MAX_SUBJECT || mb_strlen( $message ) > TestEmailService::MAX_MESSAGE ) {
			return new WP_Error(
				'too_long',
				/* translators: 1: maximum subject length, 2: maximum message length. */
				sprintf( __( 'The subject can have at most %1$d characters and the message at most %2$d.', 'wpv-wml' ), TestEmailService::MAX_SUBJECT, TestEmailService::MAX_MESSAGE ),
				array( 'status' => 400 )
			);
		}
		if ( '' === $subject ) {
			$subject = __( 'Test email from WP Mail Log', 'wpv-wml' );
		}
		if ( '' === $message ) {
			/* translators: %s: site name. */
			$message = sprintf( __( 'This is a test email sent by WP Mail Log from %s. If you can read it, the site can send email.', 'wpv-wml' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		}

		$result = $this->tests->send( get_current_user_id(), $to, $subject, $message );
		if ( $result instanceof WP_Error ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * A scalar parameter as a string; anything else as ''.
	 *
	 * @param mixed $value Raw parameter.
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}

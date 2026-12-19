<?php
/**
 * The wml/v1 REST routes over the primary email table (D37).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Rest\V1;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPVibes\WPMailLog\Application\Logs\DeleteService;
use WPVibes\WPMailLog\Application\Logs\LogQuery;
use WPVibes\WPMailLog\Application\Logs\StoredEmail;
use WPVibes\WPMailLog\Application\Replay\ReplayService;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\MessageFilter;
use WPVibes\WPMailLog\Infrastructure\WordPress\SiteUploads;

/**
 * Same routes, methods, parameters and response fields as v1.1.6 (D07, D27),
 * serving `wml_emails` with v1 IDs above the legacy range (D37 A):
 * - list, delete and replay see only emails with a v1 ID ({@see V1Id});
 * - a delete list with any ID that names no email (malformed, out of range,
 *   or a stale legacy ID) deletes nothing and gets v1.1.6's response for IDs
 *   it cannot find; a send_mail request with such an ID gets `not_found`;
 * - the old table is never read or written here (D35);
 * - on 32-bit PHP every route returns `wml_v1_unsupported_platform` (501).
 */
final class LegacyRoutes {

	public const NAMESPACE = 'wml/v1';

	/**
	 * Columns of the v1 list, in order.
	 */
	private const COLUMNS = array( 'id', 'to_email', 'subject', 'message', 'headers', 'sent_date', 'files' );

	/**
	 * Creates the routes.
	 *
	 * @param EmailRepository $emails   Email table.
	 * @param DeleteService   $deleter  Shared delete path.
	 * @param ReplayService   $replay   Resend and forward.
	 * @param SiteUploads     $uploads  Current site's uploads, resolved per call.
	 * @param int             $int_size PHP_INT_SIZE, injectable for tests.
	 */
	public function __construct(
		private readonly EmailRepository $emails,
		private readonly DeleteService $deleter,
		private readonly ReplayService $replay,
		private readonly SiteUploads $uploads,
		private readonly int $int_size = PHP_INT_SIZE,
	) {}

	/**
	 * Registers the four routes; call on rest_api_init.
	 */
	public function register(): void {
		$routes = array(
			'/wml_logs'           => 'list_logs',
			'/wml_logs/delete'    => 'delete_logs',
			'/settings'           => 'save_settings',
			'/wml_logs/send_mail' => 'send_mail',
		);
		foreach ( $routes as $route => $callback ) {
			register_rest_route(
				self::NAMESPACE,
				$route,
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, $callback ),
						'permission_callback' => array( $this, 'can_manage' ),
					),
				)
			);
		}
	}

	/**
	 * Administrators only (manage_options), with the v1 error code and status.
	 *
	 * @return true|WP_Error
	 */
	public function can_manage(): bool|WP_Error {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new WP_Error( 'rest_forbidden', esc_html__( 'Sorry, you are not allowed to manage email logs.', 'wpv-wml' ), array( 'status' => 401 ) );
	}

	/**
	 * POST /wml_logs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function list_logs( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! V1Id::supported( $this->int_size ) ) {
			return self::unsupported();
		}
		$params = $request->get_json_params();
		$page   = $this->emails->page( LogQuery::from_v1( is_array( $params ) ? $params : array(), time() ), V1Id::MAX_EMAIL_ID );

		$data = array();
		foreach ( $page['rows'] as $row ) {
			$email      = StoredEmail::from_row( $row );
			$item       = array(
				'id'          => V1Id::of( $email->email_id ),
				'to_email'    => $email->to_email(),
				'subject'     => sanitize_text_field( $email->subject ),
				'message'     => MessageFilter::kses( $email->message ),
				'headers'     => $email->header_text(),
				'attachments' => array() === $email->attachments ? 'false' : 'true',
				'sent_date'   => get_date_from_gmt( $email->created_gmt, 'Y/m/d H:i:s' ),
				'files'       => '',
			);
			$references = $this->references( $email );
			if ( array() !== $references ) {
				$item['files']    = implode( ' ', $references );
				$item['dataFile'] = array_map( array( $this, 'file_metadata' ), $references );
			}
			$data[] = $item;
		}

		return new WP_REST_Response(
			array(
				'columns'   => self::COLUMNS,
				'data'      => $data,
				'totalRows' => $page['total'],
				'rowCount'  => $page['row_count'],
			)
		);
	}

	/**
	 * POST /wml_logs/delete.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_logs( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! V1Id::supported( $this->int_size ) ) {
			return self::unsupported();
		}
		$ids = $request->get_json_params();
		if ( ! is_array( $ids ) || array() === $ids ) {
			return new WP_Error( 'invalid_ids', __( 'No IDs provided.', 'wpv-wml' ), array( 'status' => 400 ) );
		}
		if ( array() === array_filter( array_map( static fn( mixed $id ): int => absint( is_scalar( $id ) ? $id : 0 ), $ids ) ) ) {
			return new WP_Error( 'invalid_ids', __( 'Invalid IDs.', 'wpv-wml' ), array( 'status' => 400 ) );
		}

		$email_ids = array();
		foreach ( $ids as $id ) {
			$email_id = V1Id::email_id( $id );
			if ( null === $email_id ) {
				return self::deleted( 0 );
			}
			$email_ids[] = $email_id;
		}

		$deleted = $this->deleter->delete( $email_ids, V1Id::MAX_EMAIL_ID );
		if ( null === $deleted ) {
			return new WP_REST_Response(
				array(
					'status'  => 'failed',
					'message' => __( 'Database error', 'wpv-wml' ),
				)
			);
		}

		return self::deleted( $deleted );
	}

	/**
	 * The v1 delete success envelope.
	 *
	 * @param int $deleted Number of entries deleted.
	 */
	private static function deleted( int $deleted ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'status'  => 'passed',
				/* translators: %d: number of deleted log entries. */
				'message' => sprintf( _n( '%d entry deleted', '%d entries deleted', $deleted, 'wpv-wml' ), $deleted ),
			)
		);
	}

	/**
	 * POST /settings: saves the dormant v1.1.6 retention settings (D08: never acted on).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function save_settings( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! V1Id::supported( $this->int_size ) ) {
			return self::unsupported();
		}
		$params = $request->get_json_params();
		$params = is_array( $params ) ? $params : array();
		if ( 'wml_save_config' !== ( $params['callback'] ?? '' ) ) {
			return new WP_Error( 'invalid_callback', __( 'Invalid callback.', 'wpv-wml' ), array( 'status' => 400 ) );
		}

		$days = $params['deleteDays'] ?? 0;
		update_option(
			'wpv_wml_settings',
			array(
				'deleteDays' => absint( is_scalar( $days ) ? $days : 0 ),
				'deleteLogs' => (bool) ( $params['deleteLogs'] ?? false ),
			),
			false
		);

		return new WP_REST_Response(
			array(
				'status'  => 'success',
				'message' => __( 'Settings Saved', 'wpv-wml' ),
			)
		);
	}

	/**
	 * POST /wml_logs/send_mail.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function send_mail( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! V1Id::supported( $this->int_size ) ) {
			return self::unsupported();
		}
		$params = $request->get_body_params();
		$id     = $params['id'] ?? 0;
		if ( 0 === absint( is_scalar( $id ) ? $id : 0 ) ) {
			return new WP_REST_Response( 'Invalid ID' );
		}
		$email_id = V1Id::email_id( $id );
		$row      = null === $email_id ? null : $this->emails->find( $email_id, V1Id::MAX_EMAIL_ID );
		if ( null === $row ) {
			return new WP_Error( 'not_found', __( 'Log entry not found.', 'wpv-wml' ), array( 'status' => 404 ) );
		}

		$result = $this->replay->send( StoredEmail::from_row( $row ), $params, $request->get_file_params() );

		return $result instanceof WP_Error ? $result : new WP_REST_Response( $result );
	}

	/**
	 * The v1.1.6 references of an email's attachments that are in the current
	 * site's uploads, in order; others cannot be named in v1 and are left out.
	 *
	 * @param StoredEmail $email Email.
	 * @return list<string>
	 */
	private function references( StoredEmail $email ): array {
		$out = array();
		foreach ( $email->attachments as $attachment ) {
			$reference = null === $attachment['path'] ? $attachment['ref'] : $this->uploads->reference_for( $attachment['path'] );
			if ( null !== $reference ) {
				$out[] = $reference;
			}
		}

		return $out;
	}

	/**
	 * The 32-bit refusal (D37): v1 IDs do not fit in a PHP integer there.
	 */
	private static function unsupported(): WP_Error {
		return new WP_Error( 'wml_v1_unsupported_platform', __( 'The wml/v1 API needs 64-bit PHP. Use the email log screen instead.', 'wpv-wml' ), array( 'status' => 501 ) );
	}

	/**
	 * Attachment metadata (v1) for one stored reference (v1.1.6 drops the first
	 * character of a name without a slash; kept for parity). `exist` is true
	 * only for a readable file the reference resolves to inside the current
	 * site's uploads, so unsafe references never disclose anything (D27).
	 *
	 * @param string $reference Stored reference such as "/2026/01/a.pdf".
	 * @return array{name: string, path: string, exist: bool}
	 */
	private function file_metadata( string $reference ): array {
		$slash = strrpos( $reference, '/' );

		return array(
			'name'  => substr( $reference, false === $slash ? 1 : $slash + 1 ),
			'path'  => $reference,
			'exist' => null !== $this->uploads->resolve( $reference ),
		);
	}
}

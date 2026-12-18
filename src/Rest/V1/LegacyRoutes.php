<?php
/**
 * The wml/v1 REST routes on the rebuilt services.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Rest\V1;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPVibes\WPMailLog\Application\Logs\LogQuery;
use WPVibes\WPMailLog\Application\Replay\ReplayService;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\MessageFilter;
use WPVibes\WPMailLog\Infrastructure\WordPress\SiteUploads;

/**
 * Same routes, methods, parameters and response fields as v1.1.6 (D07, D27).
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
	 * @param LegacyEntryRepository $repository Legacy table.
	 * @param ReplayService         $replay     Resend and forward.
	 * @param SiteUploads           $uploads    Current site's uploads, resolved per call.
	 */
	public function __construct(
		private readonly LegacyEntryRepository $repository,
		private readonly ReplayService $replay,
		private readonly SiteUploads $uploads,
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
	public function list_logs( WP_REST_Request $request ): WP_REST_Response {
		$params = $request->get_json_params();
		$page   = $this->repository->page( LogQuery::from_v1( is_array( $params ) ? $params : array(), time() ) );

		$data = array();
		foreach ( $page['rows'] as $row ) {
			$item  = array(
				'id'          => $row['id'] ?? null,
				'to_email'    => $row['to_email'] ?? null,
				'subject'     => sanitize_text_field( (string) ( $row['subject'] ?? '' ) ),
				'message'     => MessageFilter::kses( (string) ( $row['message'] ?? '' ) ),
				'headers'     => $row['headers'] ?? null,
				'attachments' => $row['attachments'] ?? null,
				'sent_date'   => $row['sent_date'] ?? null,
				'files'       => $row['files'] ?? null,
			);
			$files = $row['files'] ?? null;
			if ( null !== $files && '' !== $files ) {
				$references       = explode( ',', $files );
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
		$ids = $request->get_json_params();
		if ( ! is_array( $ids ) || array() === $ids ) {
			return new WP_Error( 'invalid_ids', __( 'No IDs provided.', 'wpv-wml' ), array( 'status' => 400 ) );
		}
		$ids = array_values( array_filter( array_map( static fn( mixed $id ): int => absint( is_scalar( $id ) ? $id : 0 ), $ids ) ) );
		if ( array() === $ids ) {
			return new WP_Error( 'invalid_ids', __( 'Invalid IDs.', 'wpv-wml' ), array( 'status' => 400 ) );
		}

		$deleted = $this->repository->delete( $ids );
		if ( null === $deleted ) {
			return new WP_REST_Response(
				array(
					'status'  => 'failed',
					'message' => __( 'Database error', 'wpv-wml' ),
				)
			);
		}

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
		$result = $this->replay->send( $request->get_body_params(), $request->get_file_params() );

		return $result instanceof WP_Error ? $result : new WP_REST_Response( $result );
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

<?php
/**
 * The wml/v2 read routes for the new admin (checkpoint 1D).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Rest\V2;

use DateTimeImmutable;
use DateTimeZone;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPVibes\WPMailLog\Application\Capture\OmissionRecorder;
use WPVibes\WPMailLog\Application\Logs\DeleteService;
use WPVibes\WPMailLog\Application\Logs\LogList;
use WPVibes\WPMailLog\Application\Logs\LogQuery;
use WPVibes\WPMailLog\Application\Logs\StoredEmail;
use WPVibes\WPMailLog\Application\Replay\ReplayHistory;
use WPVibes\WPMailLog\Application\Replay\ReplayService;
use WPVibes\WPMailLog\Infrastructure\WordPress\PreviewDocument;
use WPVibes\WPMailLog\Infrastructure\WordPress\SiteUploads;
use WPVibes\WPMailLog\Infrastructure\WordPress\SourceResolver;

/**
 * Routes, all for `manage_options` users:
 * - `GET  /logs`: one page of new emails, then old rows not copied (D35 B),
 *   without bodies, with Failed labels and request markers (D38);
 * - `GET  /logs/{id}` and `DELETE /logs/{id}`: one new email;
 * - `GET  /old-log/{id}`: one old row not copied, read-only;
 * - `GET  /logs/{id}/preview` and `/old-log/{id}/preview`: the body as an
 *   isolated HTML document ({@see PreviewDocument}), served as `text/html`;
 * - `GET  /failures`: the newest observed failures (D26, D32) and the counts
 *   of emails that could not be logged (D31).
 *
 * Values are returned as stored, unescaped JSON strings; the admin escapes
 * every value it shows and previews bodies only in the sandboxed preview. No
 * absolute file path is returned: attachments outside the uploads folder are
 * flagged instead.
 */
final class LogRoutes {

	public const NAMESPACE = 'wml/v2';

	/**
	 * Routes served as HTML instead of JSON.
	 */
	private const PREVIEW_ROUTE = '#^/wml/v2/(logs|old-log)/\d+/preview$#D';

	/**
	 * Routes that send an attachment's bytes (D64).
	 */
	private const ATTACHMENT_ROUTE = '#^/wml/v2/(logs|old-log)/\d+/attachments/\d+$#D';

	/**
	 * Types shown in the browser; any other file is downloaded. SVG and HTML
	 * are never shown: they can run script.
	 */
	private const SHOWN_TYPES = array(
		'png'  => 'image/png',
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'gif'  => 'image/gif',
		'webp' => 'image/webp',
		'pdf'  => 'application/pdf',
		'txt'  => 'text/plain; charset=utf-8',
	);

	/**
	 * Creates the routes.
	 *
	 * @param LogList            $logs      The list.
	 * @param DeleteService      $deleter   Shared delete path.
	 * @param OmissionRecorder   $omissions Counts of emails not logged.
	 * @param SiteUploads        $uploads   Current site's uploads.
	 * @param ReplayService      $replay    Resend and forward (1E-2).
	 * @param ReplayHistory|null $history   Resend and forward history (2F).
	 */
	public function __construct(
		private readonly LogList $logs,
		private readonly DeleteService $deleter,
		private readonly OmissionRecorder $omissions,
		private readonly SiteUploads $uploads,
		private readonly ReplayService $replay,
		private readonly ?ReplayHistory $history = null,
	) {}

	/**
	 * Registers the routes; call on rest_api_init.
	 */
	public function register(): void {
		$permission = array( $this, 'can_manage' );
		$id         = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);

		register_rest_route(
			self::NAMESPACE,
			'/logs',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_logs' ),
					'permission_callback' => $permission,
					'args'                => self::list_args(),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/logs/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_log' ),
					'permission_callback' => $permission,
					'args'                => $id,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_log' ),
					'permission_callback' => $permission,
					'args'                => $id,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/old-log/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_old_entry' ),
					'permission_callback' => $permission,
					'args'                => $id,
				),
			)
		);
		foreach ( array(
			'/logs/(?P<id>\d+)/preview'    => 'preview_log',
			'/old-log/(?P<id>\d+)/preview' => 'preview_old_entry',
		) as $route => $callback ) {
			register_rest_route(
				self::NAMESPACE,
				$route,
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( $this, $callback ),
						'permission_callback' => $permission,
						'args'                => $id,
					),
				)
			);
		}
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_preview' ), 10, 3 );
		$index = $id + array(
			'index' => array(
				'type'     => 'integer',
				'minimum'  => 0,
				'required' => true,
			),
		);
		foreach ( array(
			'/logs/(?P<id>\d+)/attachments/(?P<index>\d+)' => 'log_attachment',
			'/old-log/(?P<id>\d+)/attachments/(?P<index>\d+)' => 'old_entry_attachment',
		) as $route => $callback ) {
			register_rest_route(
				self::NAMESPACE,
				$route,
				array(
					array(
						'methods'             => WP_REST_Server::READABLE,
						'callback'            => array( $this, $callback ),
						'permission_callback' => $permission,
						'args'                => $index,
					),
				)
			);
		}
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_attachment' ), 10, 3 );
		$strings = array(
			'type'     => 'array',
			'maxItems' => 100,
			'items'    => array(
				'type'      => 'string',
				'maxLength' => 1000,
			),
		);
		register_rest_route(
			self::NAMESPACE,
			'/logs/(?P<id>\d+)/resend',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'resend_log' ),
					'permission_callback' => $permission,
					'args'                => $id + array(
						'recipients' => array( 'required' => true ) + $strings,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/logs/(?P<id>\d+)/forward',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'forward_log' ),
					'permission_callback' => $permission,
					'args'                => $id + array(
						'to'          => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 254,
						),
						'attachments' => array( 'default' => array() ) + $strings,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/logs/sources',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_sources' ),
					'permission_callback' => $permission,
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/failures',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_failures' ),
					'permission_callback' => $permission,
				),
			)
		);
	}

	/**
	 * Administrators only (manage_options).
	 *
	 * @return true|WP_Error
	 */
	public function can_manage(): bool|WP_Error {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new WP_Error( 'rest_forbidden', esc_html__( 'Sorry, you are not allowed to view email logs.', 'wpv-wml' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * GET /logs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function list_logs( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$query = LogQuery::from_v2( $request->get_params() );
		$page  = $this->logs->page( $query );
		if ( null === $page ) {
			return self::read_failed();
		}

		$items = array();
		foreach ( $page['emails'] as $row ) {
			$email_id = is_numeric( $row['email_id'] ?? null ) ? (int) $row['email_id'] : 0;
			$items[]  = $this->email_summary(
				$row,
				$page['marks'][ $email_id ] ?? array(
					'failed'  => null,
					'request' => null,
				)
			);
		}
		foreach ( $page['old'] as $row ) {
			$items[] = $this->old_summary( $row );
		}

		$total    = $page['total_new'] + $page['total_old'];
		$response = new WP_REST_Response(
			array(
				'items'         => $items,
				'total'         => $total,
				'total_new'     => $page['total_new'],
				'total_old'     => $page['total_old'],
				'page'          => $query->page_index + 1,
				'per_page'      => $query->page_size,
				'new_available' => $page['new_available'],
				'old_available' => $page['old_available'],
			)
		);
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / $query->page_size ) );

		return $response;
	}

	/**
	 * GET /logs/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_log( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$found = $this->logs->email( self::id( $request ) );
		if ( null === $found ) {
			return self::not_found();
		}
		$row   = $found['email'];
		$email = StoredEmail::from_row( $row );
		$data  = $this->email_summary( $row, $found['marks'] );

		$data['message']     = $email->message;
		$data['headers']     = $email->headers;
		$data['attachments'] = array_map( array( $this, 'attachment' ), $email->attachments );
		$data['embeds']      = self::embeds( $row['embeds'] ?? null );
		$data['history']     = null === $this->history ? array(
			'replays' => array(),
			'origin'  => null,
		) : $this->history->for_email( $email->email_id );

		return new WP_REST_Response( $data );
	}

	/**
	 * DELETE /logs/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_log( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id      = self::id( $request );
		$deleted = $this->deleter->delete( array( $id ), PHP_INT_MAX );
		if ( null === $deleted ) {
			return self::read_failed();
		}
		if ( 0 === $deleted ) {
			return self::not_found();
		}

		return new WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * POST /logs/{id}/resend: to confirmed recipients of the email's own (D27).
	 * Old-log entries have no resend route: they are read-only (D35 B).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function resend_log( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->replay_log( $request, 'resend', self::string_list( $request->get_param( 'recipients' ) ), array() );
	}

	/**
	 * POST /logs/{id}/forward: to one typed address, with chosen attachments (D27).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function forward_log( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$to = $request->get_param( 'to' );

		return $this->replay_log( $request, 'forward', array( is_string( $to ) ? $to : '' ), self::string_list( $request->get_param( 'attachments' ) ), self::uploaded( $request->get_file_params() ) );
	}

	/**
	 * The files of a multipart request, one $_FILES-style entry each, whether
	 * sent as `files[]` or under their own names (D64).
	 *
	 * @param array<mixed> $params File parameters.
	 * @return list<array<mixed>>
	 */
	private static function uploaded( array $params ): array {
		$out = array();
		foreach ( $params as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			if ( ! is_array( $field['name'] ?? null ) ) {
				$out[] = $field;
				continue;
			}
			foreach ( array_keys( $field['name'] ) as $at ) {
				$entry = array();
				foreach ( array( 'name', 'type', 'tmp_name', 'error', 'size' ) as $key ) {
					$entry[ $key ] = is_array( $field[ $key ] ?? null ) ? ( $field[ $key ][ $at ] ?? null ) : null;
				}
				$out[] = $entry;
			}
		}

		return $out;
	}

	/**
	 * Sends a stored email again; `sent` is the wp_mail() result.
	 *
	 * @param WP_REST_Request $request     Request.
	 * @param string          $type        `resend` or `forward`.
	 * @param string[]        $to          Recipients.
	 * @param string[]        $attachments Attachment references.
	 * @param array<mixed>    $uploads     Uploaded files (forward only, D64).
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @phpstan-param list<string> $to
	 * @phpstan-param list<string> $attachments
	 * @phpstan-param list<array<mixed>> $uploads
	 */
	private function replay_log( WP_REST_Request $request, string $type, array $to, array $attachments, array $uploads = array() ): WP_REST_Response|WP_Error {
		$found = $this->logs->email( self::id( $request ) );
		if ( null === $found ) {
			return self::not_found();
		}
		$sent = $this->replay->replay( StoredEmail::from_row( $found['email'] ), $type, $to, $attachments, $uploads );
		if ( $sent instanceof WP_Error ) {
			return $sent;
		}

		return new WP_REST_Response(
			array(
				'type' => $type,
				'sent' => $sent,
			)
		);
	}

	/**
	 * A validated string-array parameter as a list.
	 *
	 * @param mixed $value Parameter.
	 * @return list<string>
	 */
	private static function string_list( mixed $value ): array {
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}

	/**
	 * GET /old-log/{id}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_old_entry( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$row = $this->logs->old_entry( self::id( $request ) );
		if ( null === $row ) {
			return self::not_found();
		}
		$data            = $this->old_summary( $row );
		$data['message'] = $row['message'] ?? '';
		$data['headers'] = self::lines( $row['headers'] ?? '' );

		$attachments = array();
		foreach ( self::references( $row['attachments_file'] ?? null ) as $reference ) {
			$attachments[] = $this->attachment(
				array(
					'path' => null,
					'ref'  => $reference,
					'name' => null,
				)
			);
		}
		$data['attachments'] = $attachments;
		$data['embeds']      = array();

		return new WP_REST_Response( $data );
	}

	/**
	 * GET /logs/{id}/preview.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function preview_log( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$found = $this->logs->email( self::id( $request ) );
		if ( null === $found ) {
			return self::not_found();
		}
		$email = StoredEmail::from_row( $found['email'] );

		return self::preview( $email->message, $email->headers );
	}

	/**
	 * GET /old-log/{id}/preview.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function preview_old_entry( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$row = $this->logs->old_entry( self::id( $request ) );
		if ( null === $row ) {
			return self::not_found();
		}

		return self::preview( (string) ( $row['message'] ?? '' ), self::lines( $row['headers'] ?? '' ) );
	}

	/**
	 * Sends a successful preview as its HTML document instead of JSON.
	 *
	 * Runs on rest_pre_serve_request, after the server has sent the response's
	 * own headers (Content-Type and the isolation headers). Errors, other
	 * routes and HEAD requests keep the normal JSON handling.
	 *
	 * @param bool                  $served  Whether the request was already served.
	 * @param mixed                 $result  Response.
	 * @param WP_REST_Request|mixed $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>>|mixed $request
	 */
	public function serve_preview( bool $served, mixed $result, mixed $request ): bool {
		if ( $served || ! $result instanceof WP_REST_Response || ! $request instanceof WP_REST_Request
			|| 200 !== $result->get_status() || ! is_string( $result->get_data() ) || 1 !== preg_match( self::PREVIEW_ROUTE, $request->get_route() ) ) {
			return $served;
		}
		if ( 'HEAD' !== $request->get_method() ) {
			echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- An isolated document: sandboxed by its CSP header and only shown in a sandboxed iframe.
		}

		return true;
	}

	/**
	 * A preview response.
	 *
	 * @param string   $message Body as stored.
	 * @param string[] $headers Header lines as stored.
	 *
	 * @phpstan-param list<string> $headers
	 */
	private static function preview( string $message, array $headers ): WP_REST_Response {
		$response = new WP_REST_Response( PreviewDocument::build( $message, $headers ) );
		foreach ( PreviewDocument::headers() as $name => $value ) {
			$response->header( $name, $value );
		}

		return $response;
	}

	/**
	 * GET /logs/{id}/attachments/{index}: the attachment's file (D64).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function log_attachment( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$found = $this->logs->email( self::id( $request ) );
		if ( null === $found ) {
			return self::not_found();
		}
		$attachments = StoredEmail::from_row( $found['email'] )->attachments;

		return $this->file_response( $attachments[ self::index( $request ) ] ?? null );
	}

	/**
	 * GET /old-log/{id}/attachments/{index}: the attachment's file (D64).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function old_entry_attachment( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$row = $this->logs->old_entry( self::id( $request ) );
		if ( null === $row ) {
			return self::not_found();
		}
		$reference = self::references( $row['attachments_file'] ?? null )[ self::index( $request ) ] ?? null;

		return $this->file_response(
			null === $reference ? null : array(
				'path' => null,
				'ref'  => $reference,
				'name' => null,
			)
		);
	}

	/**
	 * A file response for one attachment, or 404 when it is not a readable
	 * file in the current site's uploads folder: no other file is ever sent.
	 *
	 * @param array{path: string|null, ref: string|null, name: string|null}|null $attachment Attachment.
	 */
	private function file_response( ?array $attachment ): WP_REST_Response|WP_Error {
		if ( null === $attachment ) {
			return self::not_found();
		}
		if ( null === $attachment['path'] ) {
			$stored    = (string) $attachment['ref'];
			$reference = $this->uploads->well_formed( $stored ) ? $stored : null;
		} else {
			$reference = $this->uploads->reference_for( $attachment['path'] );
		}
		$path = null === $reference ? null : $this->uploads->resolve( $reference );
		if ( null === $path || ! is_file( $path ) ) {
			return new WP_Error( 'wml_attachment_missing', __( 'The file is not on the site.', 'wpv-wml' ), array( 'status' => 404 ) );
		}
		$name      = self::display_name( $attachment['name'] ?? $attachment['path'] ?? $attachment['ref'] ?? '' );
		$extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		$type      = self::SHOWN_TYPES[ $extension ] ?? null;
		$ascii     = (string) preg_replace( '/[^\x20-\x7E]|["\\\\]/', '_', $name );
		$response  = new WP_REST_Response( array( 'wml_file' => $path ) );
		$response->header( 'Content-Type', $type ?? 'application/octet-stream' );
		$response->header( 'Content-Disposition', ( null === $type ? 'attachment' : 'inline' ) . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
		$response->header( 'Content-Length', (string) filesize( $path ) );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'Cache-Control', 'private, no-store' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		if ( 'application/pdf' !== $type ) {
			// Images and text never run script; a sandbox keeps it that way.
			$response->header( 'Content-Security-Policy', "sandbox; default-src 'none'; img-src 'self'; style-src 'unsafe-inline'" );
		}

		return $response;
	}

	/**
	 * Sends an attachment's bytes instead of JSON (D64).
	 *
	 * @param bool                  $served  Whether the request was already served.
	 * @param mixed                 $result  Response.
	 * @param WP_REST_Request|mixed $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>>|mixed $request
	 */
	public function serve_attachment( bool $served, mixed $result, mixed $request ): bool {
		if ( $served || ! $result instanceof WP_REST_Response || ! $request instanceof WP_REST_Request
			|| 200 !== $result->get_status() || 1 !== preg_match( self::ATTACHMENT_ROUTE, $request->get_route() ) ) {
			return $served;
		}
		$data = $result->get_data();
		$path = is_array( $data ) && is_string( $data['wml_file'] ?? null ) ? $data['wml_file'] : null;
		if ( null === $path ) {
			return $served;
		}
		if ( 'HEAD' !== $request->get_method() ) {
			readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- A verified file in the uploads folder, sent as-is.
		}

		return true;
	}

	/**
	 * The `index` route parameter.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function index( WP_REST_Request $request ): int {
		$index = $request->get_param( 'index' );

		return is_numeric( $index ) ? (int) $index : -1;
	}

	/**
	 * GET /logs/sources: the Source filter's choices (D65), `type` and `slug`
	 * as stored.
	 */
	public function get_sources(): WP_REST_Response {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installed = array();
		foreach ( array_keys( get_plugins() ) as $file ) {
			$installed[] = array(
				'type' => 'plugin',
				'slug' => SourceResolver::slug( (string) $file ),
			);
		}
		foreach ( array_keys( get_mu_plugins() ) as $file ) {
			$installed[] = array(
				'type' => 'mu-plugin',
				'slug' => SourceResolver::slug( (string) $file ),
			);
		}
		foreach ( array_keys( wp_get_themes() ) as $stylesheet ) {
			$installed[] = array(
				'type' => 'theme',
				'slug' => SourceResolver::slug( (string) $stylesheet ),
			);
		}

		return new WP_REST_Response( array( 'sources' => $this->logs->sources( $installed ) ) );
	}

	/**
	 * GET /failures. `while_sending` is true only when a numbered call was
	 * open (`open_call` > 0). False is not proof that no email was being sent:
	 * calls after the 65,535th are unnumbered, and a nested call closing
	 * clears the marker while its outer call runs (D38).
	 */
	public function get_failures(): WP_REST_Response {
		$failures = array();
		foreach ( $this->logs->failures() as $failure ) {
			$failures[] = array(
				'id'            => $failure['failure_id'],
				'code'          => $failure['failure_code'],
				'date_gmt'      => $failure['failed_gmt'],
				'date'          => get_date_from_gmt( $failure['failed_gmt'], 'Y-m-d H:i:s' ),
				'request_id'    => $failure['request_id'],
				'emails'        => $failure['emails'],
				'labelled_id'   => $failure['labelled'],
				'while_sending' => $failure['open_call'] > 0,
			);
		}

		$omissions = array();
		foreach ( $this->omissions->totals() as $reason => $total ) {
			$omissions[ $reason ] = array(
				'count'         => $total['count'],
				'last_date_gmt' => 0 === $total['last_seen'] ? null : gmdate( 'Y-m-d H:i:s', $total['last_seen'] ),
			);
		}

		return new WP_REST_Response(
			array(
				'failures'  => $failures,
				'omissions' => (object) $omissions,
			)
		);
	}

	/**
	 * List fields of a new email.
	 *
	 * @param array<string, mixed>                                                                                                             $row   Row.
	 * @param array{failed: array{code: string, failed_gmt: string}|null, request: array{request_id: string, failures: int, emails: int}|null} $marks Failure marks.
	 * @return array<string, mixed>
	 */
	private function email_summary( array $row, array $marks ): array {
		$email     = StoredEmail::from_row( $row );
		$legacy_id = $row['legacy_id'] ?? null;

		return array(
			'type'                    => 'email',
			'id'                      => $email->email_id,
			'date_gmt'                => $email->created_gmt,
			'date'                    => get_date_from_gmt( $email->created_gmt, 'Y-m-d H:i:s' ),
			'origin'                  => self::text( $row['origin'] ?? null ),
			'legacy_id'               => is_numeric( $legacy_id ) ? (int) $legacy_id : null,
			'recipients'              => $email->recipients,
			'subject'                 => $email->subject,
			'attachment_count'        => count( $email->attachments ),
			'attachments_unavailable' => $this->unavailable( $email->attachments ),
			'embed_count'             => $email->embeds,
			'source'                  => array(
				'type'       => self::text( $row['source_type'] ?? null ),
				'slug'       => self::text( $row['source_slug'] ?? null ),
				'confidence' => self::text( $row['source_confidence'] ?? null ),
			),
			'context'                 => self::text( $row['context'] ?? null ),
			'request_id'              => self::text( $row['request_id'] ?? null ),
			'intact'                  => $email->intact,
			'content_not_logged'      => $email->not_logged,
			'read_only'               => false,
			'failed'                  => null === $marks['failed'] ? null : array(
				'code'     => $marks['failed']['code'],
				'date_gmt' => $marks['failed']['failed_gmt'],
			),
			'request_failures'        => null === $marks['request'] ? null : array(
				'failures' => $marks['request']['failures'],
				'emails'   => $marks['request']['emails'],
			),
		);
	}

	/**
	 * List fields of an old row: no source, context or request (D35, D38).
	 *
	 * @param array<string, string|null> $row Old row.
	 * @return array<string, mixed>
	 */
	private function old_summary( array $row ): array {
		$to   = $row['to_email'] ?? '';
		$sent = $row['sent_date'] ?? '';

		return array(
			'type'                    => 'old',
			'id'                      => (int) ( $row['id'] ?? 0 ),
			'date_gmt'                => self::old_gmt( $row['captured_gmt'] ?? null, $sent ),
			'date'                    => $sent,
			'origin'                  => 'old_log',
			'legacy_id'               => (int) ( $row['id'] ?? 0 ),
			'recipients'              => '' === (string) $to ? array() : explode( ', ', (string) $to ),
			'subject'                 => (string) ( $row['subject'] ?? '' ),
			'attachment_count'        => count( self::references( $row['attachments_file'] ?? null ) ),
			'attachments_unavailable' => $this->unavailable(
				array_map(
					static fn( string $reference ): array => array(
						'path' => null,
						'ref'  => $reference,
						'name' => null,
					),
					self::references( $row['attachments_file'] ?? null )
				)
			),
			'embed_count'             => 0,
			'source'                  => null,
			'context'                 => null,
			'request_id'              => null,
			'intact'                  => true,
			'content_not_logged'      => null,
			'read_only'               => true,
			'failed'                  => null,
			'request_failures'        => null,
		);
	}

	/**
	 * An attachment without any file system path: the display name is reduced
	 * to its last segment, and a stored reference is returned only when it is
	 * a well-formed uploads reference. Stored bytes are not changed.
	 *
	 * @param array{path: string|null, ref: string|null, name: string|null} $attachment Attachment.
	 * @return array{name: string, reference: string|null, exists: bool, outside_uploads: bool}
	 */
	private function attachment( array $attachment ): array {
		if ( null === $attachment['path'] ) {
			$stored    = (string) $attachment['ref'];
			$reference = $this->uploads->well_formed( $stored ) ? $stored : null;
		} else {
			$reference = $this->uploads->reference_for( $attachment['path'] );
		}

		return array(
			'name'            => self::display_name( $attachment['name'] ?? $attachment['path'] ?? $attachment['ref'] ?? '' ),
			'reference'       => $reference,
			'exists'          => null !== $reference && null !== $this->uploads->resolve( $reference ),
			'outside_uploads' => null === $reference,
		);
	}

	/**
	 * How many of these attachments cannot be attached again (2G, D55):
	 * missing or unreadable on the site, or outside the uploads folder. Files are not
	 * copied into the log, so these make the email impossible to resend.
	 *
	 * @param list<array{path: string|null, ref: string|null, name: string|null}> $attachments Attachments.
	 */
	private function unavailable( array $attachments ): int {
		$count = 0;
		foreach ( $attachments as $attachment ) {
			$count += $this->attachment( $attachment )['exists'] ? 0 : 1;
		}

		return $count;
	}

	/**
	 * The last segment of a file name or path, with `/` and `\\` both treated
	 * as separators and control characters removed, so no directory is shown.
	 *
	 * @param string $name Stored name, path or reference.
	 */
	private static function display_name( string $name ): string {
		$name = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $name );
		$name = rtrim( str_replace( '\\', '/', $name ), '/' );
		$last = strrpos( $name, '/' );

		return false === $last ? $name : substr( $name, $last + 1 );
	}

	/**
	 * Embed CIDs and file names; the files are never loaded (D34).
	 *
	 * @param mixed $json Stored embeds column.
	 * @return list<array{cid: string, name: string}>
	 */
	private static function embeds( mixed $json ): array {
		$items = is_string( $json ) ? json_decode( $json, true ) : null;
		$out   = array();
		foreach ( is_array( $items ) && array_is_list( $items ) ? $items : array() as $item ) {
			if ( is_array( $item ) && is_scalar( $item['cid'] ?? null ) && is_string( $item['path'] ?? null ) ) {
				$out[] = array(
					'cid'  => (string) $item['cid'],
					'name' => self::display_name( $item['path'] ),
				);
			}
		}

		return $out;
	}

	/**
	 * The UTC time of an old row: its `captured_gmt` when valid, otherwise its
	 * site-local `sent_date` converted (as the D36 copy maps it), or null.
	 *
	 * @param string|null $captured Stored captured_gmt.
	 * @param string|null $sent     Stored sent_date.
	 */
	private static function old_gmt( ?string $captured, ?string $sent ): ?string {
		if ( self::is_datetime( $captured ) ) {
			return $captured;
		}

		return self::is_datetime( $sent ) ? get_gmt_from_date( (string) $sent, 'Y-m-d H:i:s' ) : null;
	}

	/**
	 * Whether a value is exactly a valid `Y-m-d H:i:s`.
	 *
	 * @param string|null $value Value.
	 */
	private static function is_datetime( ?string $value ): bool {
		if ( null === $value ) {
			return false;
		}
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new DateTimeZone( 'UTC' ) );

		return false !== $parsed && $parsed->format( 'Y-m-d H:i:s' ) === $value;
	}

	/**
	 * The v1.1.6 attachment references of an old row (comma-separated).
	 *
	 * @param string|null $files Stored attachments_file.
	 * @return list<string>
	 */
	private static function references( ?string $files ): array {
		return array_values( array_filter( explode( ',', (string) $files ), static fn( string $reference ): bool => '' !== $reference ) );
	}

	/**
	 * Header lines of a stored header string, split as core splits it.
	 *
	 * @param string|null $headers Stored headers.
	 * @return list<string>
	 */
	private static function lines( ?string $headers ): array {
		$headers = (string) $headers;

		return '' === $headers ? array() : explode( "\n", str_replace( "\r\n", "\n", $headers ) );
	}

	/**
	 * Arguments of GET /logs.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function list_args(): array {
		$date = array(
			'type'              => 'string',
			'validate_callback' => array( self::class, 'valid_date' ),
		);

		return array(
			'page'         => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => LogQuery::MAX_PAGE_SIZE,
				'default' => 20,
			),
			'start_date'   => $date,
			'end_date'     => $date,
			'filter'       => array(
				'type'     => 'array',
				'maxItems' => 20,
				'items'    => array(
					'type'                 => 'object',
					'properties'           => array(
						'key'      => array(
							'type'     => 'string',
							'enum'     => LogQuery::V2_KEYS,
							'required' => true,
						),
						'operator' => array(
							'type'     => 'string',
							'enum'     => LogQuery::OPERATORS,
							'required' => true,
						),
						'value'    => array(
							'type'     => 'string',
							'required' => true,
						),
					),
					'additionalProperties' => false,
				),
			),
			'relation'     => array(
				'type'    => 'string',
				'enum'    => array( 'AND', 'OR' ),
				'default' => 'AND',
			),
			'request'      => array(
				'type'    => 'string',
				'pattern' => '^[0-9a-f]{32}$',
			),
			'with_failure' => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'search'       => array(
				'type'      => 'string',
				'maxLength' => LogQuery::SEARCH_MAX,
			),
			'status'       => array(
				'type'    => 'string',
				'enum'    => LogQuery::STATUSES,
				'default' => 'all',
			),
		);
	}

	/**
	 * Validates a `Y-m-d` date parameter.
	 *
	 * @param mixed $value Value.
	 * @return true|WP_Error
	 */
	public static function valid_date( mixed $value ): bool|WP_Error {
		if ( is_string( $value ) && 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts ) && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
			return true;
		}

		return new WP_Error( 'rest_invalid_param', __( 'Dates must be valid and in the form YYYY-MM-DD.', 'wpv-wml' ), array( 'status' => 400 ) );
	}

	/**
	 * The route's validated ID.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function id( WP_REST_Request $request ): int {
		$id = $request->get_param( 'id' );

		return is_numeric( $id ) ? (int) $id : 0;
	}

	/**
	 * String form of a column.
	 *
	 * @param mixed $value Value.
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * 404 for an ID that names nothing.
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'wml_not_found', __( 'Log entry not found.', 'wpv-wml' ), array( 'status' => 404 ) );
	}

	/**
	 * 500 when the email table cannot be read or written.
	 */
	private static function read_failed(): WP_Error {
		return new WP_Error( 'wml_database_error', __( 'The email log could not be read.', 'wpv-wml' ), array( 'status' => 500 ) );
	}
}

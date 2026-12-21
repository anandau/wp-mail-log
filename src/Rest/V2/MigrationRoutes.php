<?php
/**
 * The wml/v2 routes of the upgrade screen (checkpoint 1G, D36).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Rest\V2;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPVibes\WPMailLog\Application\Migration\MigrationRefused;
use WPVibes\WPMailLog\Application\Migration\MigrationService;
use WPVibes\WPMailLog\Application\Migration\OldLogOverview;
use WPVibes\WPMailLog\Domain\Migration\MigrationState;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyTableRemover;
use WPVibes\WPMailLog\Infrastructure\WordPress\OldLogCsv;

/**
 * Routes, all for `manage_options` users (cookie authentication needs the
 * REST nonce):
 * - `GET    /old-log/overview`: the old-log numbers and the migration;
 * - `POST   /migration`: start a migration (`scope`: `all`, `30` or `7`);
 * - `POST   /migration/step`: run one short step while the screen is open;
 * - `POST   /migration/pause`, `/resume`, `/cancel`;
 * - `DELETE /old-log`: drop the old table; requires `confirm: true`.
 */
final class MigrationRoutes {

	/**
	 * Reasons and their HTTP status.
	 */
	private const STATUS = array(
		MigrationRefused::INVALID_SCOPE     => 400,
		MigrationRefused::OLD_LOG_MISSING   => 404,
		MigrationRefused::MIGRATION_EXISTS  => 409,
		MigrationRefused::MIGRATION_RUNNING => 409,
		MigrationRefused::NO_MIGRATION      => 409,
		MigrationRefused::INVALID_PREFIX    => 500,
		MigrationRefused::DROP_FAILED       => 500,
		MigrationRefused::CLEANUP_FAILED    => 500,
		MigrationRefused::DATABASE_ERROR    => 500,
	);

	/**
	 * Creates the routes.
	 *
	 * @param MigrationService   $migration Migration.
	 * @param OldLogOverview     $overview  Screen numbers.
	 * @param LegacyTableRemover $remover   Old-log delete.
	 * @param LogRoutes          $logs      For the shared permission check.
	 */
	public function __construct(
		private readonly MigrationService $migration,
		private readonly OldLogOverview $overview,
		private readonly LegacyTableRemover $remover,
		private readonly LogRoutes $logs,
	) {}

	/**
	 * Registers the routes; call on rest_api_init.
	 */
	public function register(): void {
		$permission = array( $this->logs, 'can_manage' );
		register_rest_route(
			LogRoutes::NAMESPACE,
			'/old-log/overview',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_overview' ),
					'permission_callback' => $permission,
					'args'                => array(
						'fresh' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);
		register_rest_route(
			LogRoutes::NAMESPACE,
			'/old-log',
			array(
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_old_log' ),
					'permission_callback' => $permission,
					'args'                => array(
						'confirm' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			LogRoutes::NAMESPACE,
			'/migration',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start' ),
					'permission_callback' => $permission,
					'args'                => array(
						'scope' => array(
							'type'     => 'string',
							'enum'     => array( MigrationState::SCOPE_ALL, MigrationState::SCOPE_30_DAYS, MigrationState::SCOPE_7_DAYS ),
							'required' => true,
						),
					),
				),
			)
		);
		foreach ( array( 'step', 'pause', 'resume', 'cancel' ) as $action ) {
			register_rest_route(
				LogRoutes::NAMESPACE,
				'/migration/' . $action,
				array(
					array(
						'methods'             => WP_REST_Server::CREATABLE,
						'callback'            => array( $this, $action ),
						'permission_callback' => $permission,
					),
				)
			);
		}
	}

	/**
	 * GET /old-log/overview.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_overview( WP_REST_Request $request ): WP_REST_Response {
		return $this->response( true === $request->get_param( 'fresh' ) );
	}

	/**
	 * DELETE /old-log.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_old_log( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( true !== $request->get_param( 'confirm' ) ) {
			return new WP_Error( 'wml_confirm_required', esc_html__( 'Confirm that the old table will be permanently deleted.', 'wpv-wml' ), array( 'status' => 400 ) );
		}
		try {
			$this->remover->remove();
		} catch ( MigrationRefused $refused ) {
			return self::error( $refused );
		}

		return $this->response( true );
	}

	/**
	 * POST /migration.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function start( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$scope = $request->get_param( 'scope' );
			$this->migration->start( is_string( $scope ) ? $scope : '', time() );
		} catch ( MigrationRefused $refused ) {
			return self::error( $refused );
		}

		return $this->response( false );
	}

	/**
	 * POST /migration/step.
	 */
	public function step(): WP_REST_Response {
		$this->migration->run( MigrationService::STEP_SECONDS );

		return $this->response( false );
	}

	/**
	 * POST /migration/pause.
	 */
	public function pause(): WP_REST_Response|WP_Error {
		return $this->request( MigrationState::PAUSED );
	}

	/**
	 * POST /migration/resume.
	 */
	public function resume(): WP_REST_Response|WP_Error {
		return $this->request( MigrationState::RUNNING );
	}

	/**
	 * POST /migration/cancel.
	 */
	public function cancel(): WP_REST_Response|WP_Error {
		return $this->request( MigrationState::CANCELLED );
	}

	/**
	 * Stores a control request.
	 *
	 * @param string $status Requested status.
	 */
	private function request( string $status ): WP_REST_Response|WP_Error {
		try {
			$this->migration->request( $status );
		} catch ( MigrationRefused $refused ) {
			return self::error( $refused );
		}

		return $this->response( false );
	}

	/**
	 * The screen's data: the old-log numbers and the migration.
	 *
	 * @param bool $fresh Whether to recount the old-log numbers.
	 */
	private function response( bool $fresh ): WP_REST_Response {
		$overview = $this->overview->get( time(), $fresh );
		$state    = $this->migration->state();

		return new WP_REST_Response(
			array(
				'old_log'         => $overview,
				'csv_url'         => null === $overview ? null : OldLogCsv::url(),
				'migration'       => null === $state ? null : self::migration( $state, $this->migration->requested() ),
				'cleanup_pending' => null === $overview && $this->remover->cleanup_pending(),
				'old_log_absent'  => null === $overview && $this->overview->absent(),
			)
		);
	}

	/**
	 * A migration as the screen shows it.
	 *
	 * @param MigrationState $state     State.
	 * @param string|null    $requested Pending request.
	 * @return array<string, mixed>
	 */
	private static function migration( MigrationState $state, ?string $requested ): array {
		return array(
			'status'         => $state->status,
			'requested'      => $requested,
			'scope'          => $state->scope,
			'cutoff'         => $state->cutoff,
			'copied'         => $state->copied,
			'already_copied' => $state->already_copied,
			'skipped'        => array(
				'copy_failed'     => $state->copy_failed,
				'unreadable_date' => $state->unreadable_date,
			),
			'handled'        => $state->handled(),
			'in_scope'       => $state->in_scope,
			'complete'       => MigrationState::DONE === $state->status && $state->in_scope === $state->handled(),
			'started_gmt'    => $state->started_gmt,
			'finished_gmt'   => $state->finished_gmt,
		);
	}

	/**
	 * A refusal as a REST error.
	 *
	 * @param MigrationRefused $refused Refusal.
	 */
	private static function error( MigrationRefused $refused ): WP_Error {
		$messages = array(
			MigrationRefused::INVALID_SCOPE     => __( 'Choose all, the last 30 days or the last 7 days.', 'wpv-wml' ),
			MigrationRefused::OLD_LOG_MISSING   => __( 'The old table does not exist.', 'wpv-wml' ),
			MigrationRefused::MIGRATION_EXISTS  => __( 'A migration of the old table is already running or paused. Cancel it first.', 'wpv-wml' ),
			MigrationRefused::MIGRATION_RUNNING => __( 'A migration of the old table is running. Pause or cancel it first.', 'wpv-wml' ),
			MigrationRefused::NO_MIGRATION      => __( 'No migration of the old table is running or paused.', 'wpv-wml' ),
			MigrationRefused::INVALID_PREFIX    => __( 'The database table prefix is empty, so the old table is not deleted.', 'wpv-wml' ),
			MigrationRefused::DROP_FAILED       => __( 'The old table could not be deleted. The database user may not be allowed to drop tables. Nothing was changed.', 'wpv-wml' ),
			MigrationRefused::CLEANUP_FAILED    => __( 'The old table was deleted, but the plugin could not finish cleaning up after it. Delete it again to finish; until then, going back to version 1.1.6 would not log emails.', 'wpv-wml' ),
			MigrationRefused::DATABASE_ERROR    => __( 'The database could not be read or written. Try again.', 'wpv-wml' ),
		);

		return new WP_Error( 'wml_' . $refused->reason, esc_html( $messages[ $refused->reason ] ?? $refused->reason ), array( 'status' => self::STATUS[ $refused->reason ] ?? 500 ) );
	}
}

<?php
/**
 * The wml/v2 settings routes (Phase 2, 2A and 2D).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Rest\V2;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPVibes\WPMailLog\Application\Retention\RetentionService;
use WPVibes\WPMailLog\Domain\Privacy\PrivacyRules;
use WPVibes\WPMailLog\Infrastructure\WordPress\PrivacySkipCounter;
use WPVibes\WPMailLog\Infrastructure\WordPress\SettingsStore;

/**
 * `GET`/`POST wml/v2/settings`, `GET wml/v2/settings/retention-preview` and
 * `POST wml/v2/settings/privacy`, administrators only. The server validates
 * every value.
 */
final class SettingsRoutes {

	/**
	 * Creates the routes.
	 *
	 * @param SettingsStore      $settings  Stored settings.
	 * @param RetentionService   $retention Automatic clean-up.
	 * @param LogRoutes          $logs      Shared permission check.
	 * @param PrivacySkipCounter $skipped   Emails each privacy rule kept out of the log.
	 */
	public function __construct(
		private readonly SettingsStore $settings,
		private readonly RetentionService $retention,
		private readonly LogRoutes $logs,
		private readonly PrivacySkipCounter $skipped = new PrivacySkipCounter(),
	) {}

	/**
	 * Registers the routes.
	 */
	public function register(): void {
		register_rest_route(
			LogRoutes::NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'read' ),
					'permission_callback' => array( $this->logs, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this->logs, 'can_manage' ),
					'args'                => array(
						'retention_days' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 0,
							'maximum'  => SettingsStore::MAX_RETENTION_DAYS,
						),
					),
				),
			)
		);
		register_rest_route(
			LogRoutes::NAMESPACE,
			'/settings/privacy',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'save_privacy' ),
					'permission_callback' => array( $this->logs, 'can_manage' ),
					'args'                => array(
						'log_content' => array(
							'type'     => 'boolean',
							'required' => true,
						),
						'rules'       => array(
							'type'     => 'array',
							'required' => true,
						),
					),
				),
			)
		);
		register_rest_route(
			LogRoutes::NAMESPACE,
			'/settings/retention-preview',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( $this->logs, 'can_manage' ),
					'args'                => array(
						'days' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
							'maximum'  => SettingsStore::MAX_RETENTION_DAYS,
						),
					),
				),
			)
		);
	}

	/**
	 * The settings and the clean-up's status.
	 */
	public function read(): WP_REST_Response {
		return new WP_REST_Response( $this->state(), 200 );
	}

	/**
	 * Saves the retention and schedules or removes the daily clean-up.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function save( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$days = $request->get_param( 'retention_days' );
		if ( ! is_int( $days ) || ! SettingsStore::valid_retention( $days ) ) {
			return new WP_Error( 'invalid_retention', __( 'Choose a number of days from 1 to 3650, or Off.', 'wpv-wml' ), array( 'status' => 400 ) );
		}
		if ( ! $this->settings->save_retention( $days ) ) {
			return new WP_Error( 'not_saved', __( 'The setting could not be saved. Try again.', 'wpv-wml' ), array( 'status' => 500 ) );
		}
		$this->retention->schedule();

		return new WP_REST_Response( $this->state(), 200 );
	}

	/**
	 * Saves the privacy switch and rules; they apply to emails sent from now on.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function save_privacy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$rules = PrivacyRules::from_input(
			true === $request->get_param( 'log_content' ),
			$request->get_param( 'rules' ),
			static fn(): string => substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 )
		);
		if ( is_string( $rules ) ) {
			return new WP_Error(
				'invalid_rules',
				sprintf(
					/* translators: 1: most rules, 2: longest value in characters. */
					__( 'Each rule needs a condition, a value of at most %2$d characters and an action; a site can have at most %1$d rules.', 'wpv-wml' ),
					PrivacyRules::MAX_RULES,
					PrivacyRules::MAX_VALUE
				),
				array( 'status' => 400 )
			);
		}
		if ( ! $this->settings->save_privacy( $rules ) ) {
			return new WP_Error( 'not_saved', __( 'The setting could not be saved. Try again.', 'wpv-wml' ), array( 'status' => 500 ) );
		}
		$this->skipped->keep( array_column( $rules->rules, 'id' ) );

		return new WP_REST_Response( $this->state(), 200 );
	}

	/**
	 * How many emails a retention would delete now.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$days  = $request->get_param( 'days' );
		$count = is_int( $days ) ? $this->retention->preview( $days ) : null;
		if ( null === $count ) {
			return new WP_Error( 'wml_unavailable', __( 'The email log could not be read. Try again.', 'wpv-wml' ), array( 'status' => 500 ) );
		}

		return new WP_REST_Response( array( 'count' => $count ), 200 );
	}

	/**
	 * The settings, the choices offered and the clean-up's last and next run.
	 *
	 * @return array<string, mixed>
	 */
	private function state(): array {
		$last    = $this->retention->last_run();
		$next    = $this->retention->next_run();
		$privacy = $this->settings->privacy();
		$counts  = $this->skipped->counts();

		return array(
			'retention_days'    => $this->settings->retention_days(),
			'retention_choices' => SettingsStore::RETENTION_CHOICES,
			'retention_max'     => SettingsStore::MAX_RETENTION_DAYS,
			'last_run'          => null === $last ? null : array(
				'at'       => self::when( $last['ran'] ),
				'deleted'  => $last['deleted'],
				'complete' => $last['complete'],
				'error'    => $last['error'],
			),
			'next_run'          => null === $next ? null : self::when( $next ),
			'log_content'       => $privacy->log_content,
			'privacy_rules'     => array_map(
				static fn( array $rule ): array => $rule + array(
					'skipped'      => $counts[ $rule['id'] ]['count'] ?? 0,
					'last_skipped' => isset( $counts[ $rule['id'] ] ) ? get_date_from_gmt( $counts[ $rule['id'] ]['last_gmt'], 'Y-m-d H:i' ) : null,
				),
				$privacy->rules
			),
			'privacy_limits'    => array(
				'rules' => PrivacyRules::MAX_RULES,
				'value' => PrivacyRules::MAX_VALUE,
			),
		);
	}

	/**
	 * A time in the site's date and time format and time zone.
	 *
	 * @param int $time Unix time.
	 */
	private static function when( int $time ): string {
		$date = get_option( 'date_format' );
		$hour = get_option( 'time_format' );
		$date = is_string( $date ) && '' !== $date ? $date : 'Y-m-d';
		$hour = is_string( $hour ) && '' !== $hour ? $hour : 'H:i';

		return (string) wp_date( $date . ' ' . $hour, $time );
	}
}

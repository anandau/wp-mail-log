<?php
/**
 * Base class for Phase 1A parity tests.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Characterization of the legacy table; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_UnitTestCase;

/**
 * Characterization harness: a legacy table, a fake transport, an
 * administrator, and a REST server.
 *
 * Transaction safety (review F7): the legacy table and the administrator are
 * created once per class, outside the per-test transaction, so no test runs
 * DDL inside its transaction unless it restores state itself (see
 * AdminLifecycleParityTest). Rows, options and users a test writes are rolled
 * back by WP_UnitTestCase.
 *
 * The fake transport short-circuits pre_wp_mail and records the final
 * arguments, so no mail is sent. Fixtures use example.test addresses only.
 *
 * Each parity class runs against v1.1.6; its Candidate* subclass runs the same
 * tests against the rebuilt runtime (src/), skipping only tests that pin
 * behavior a decision changes or a later checkpoint delivers.
 *
 * Group conventions (docs/PHASE_1_PLAN.md, "Test layout and gates"):
 * - `parity` on every test;
 * - `parity-1b` or `parity-1e`: the checkpoint that delivered the candidate replacement;
 * - `parity-change-d<n>`: v1.1.6 behavior that a recorded decision changes
 *   (D04 the React admin; D27 replay safety; D34 capture into `wml_emails`;
 *   D35 the read-only old table; D37 v1 IDs). The candidate gets separate
 *   tests named for the decision.
 *
 * Rows go through the runtime: insert_row() and rows() use the legacy table
 * for v1.1.6 and `wml_emails` for the candidate (see CandidateRuntime), so the
 * same v1 requests and assertions run against both.
 */
abstract class ParityTestCase extends WP_UnitTestCase {

	private const OPTIONS = array( 'wml_db_version', 'wpv_wml_settings' );

	/**
	 * Administrator shared by the class.
	 *
	 * @var int
	 */
	protected static int $admin_id = 0;

	/**
	 * Result the fake transport reports.
	 *
	 * @var bool
	 */
	protected bool $transport_result = true;

	/**
	 * Runtime under test.
	 *
	 * @var Runtime
	 */
	protected Runtime $runtime;

	/**
	 * Arguments recorded by the fake transport, in call order.
	 *
	 * @var list<array<string, mixed>>
	 */
	protected array $sent = array();

	/**
	 * Files created under uploads by the current test.
	 *
	 * @var list<string>
	 */
	private array $created_files = array();

	/**
	 * Creates the legacy table and the administrator once, outside any test transaction.
	 *
	 * @param \WP_UnitTest_Factory $factory Test factory.
	 */
	public static function wpSetUpBeforeClass( \WP_UnitTest_Factory $factory ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- WordPress test suite hook name.
		new LegacyRuntime();
		self::drop_legacy_table();
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		\WML\Classes\DbTable::create_db_table();
		static::make_runtime()->prepare_storage();

		self::$admin_id = (int) $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Drops the legacy table and options after the class (users are removed by the suite).
	 */
	public static function tear_down_after_class(): void {
		static::make_runtime()->drop_storage();
		self::drop_legacy_table();
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		parent::tear_down_after_class();
	}

	/**
	 * Creates the runtime and transport and logs in the administrator.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->runtime = static::make_runtime();
		if ( 'candidate' === $this->runtime->name() ) {
			foreach ( $this->getGroups() as $group ) {
				if ( str_starts_with( $group, 'parity-change-' ) ) {
					$this->markTestSkipped( 'Pins v1.1.6 behavior that ' . strtoupper( substr( $group, 14 ) ) . ' changes; the candidate is tested by tests/Integration/Candidate/' . strtoupper( substr( $group, 14 ) ) . '*Test.' );
				}
			}
		}
		$this->sent             = array();
		$this->transport_result = true;
		add_filter( 'pre_wp_mail', array( $this, 'fake_transport' ), 10, 2 );

		wp_set_current_user( self::$admin_id );
	}

	/**
	 * Fresh script and style queues: WP_UnitTestCase does not reset them, so
	 * an asset one test enqueues would otherwise stay enqueued in the next.
	 */
	protected static function reset_asset_queues(): void {
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp_scripts() recreates it.
		$GLOBALS['wp_styles']  = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp_styles() recreates it.
	}

	/**
	 * Removes files and the REST server; WP_UnitTestCase rolls back rows and options.
	 */
	public function tear_down(): void {
		foreach ( $this->created_files as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		$this->created_files       = array();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Resets the REST server between tests, as core tests do.
		parent::tear_down();
	}

	/**
	 * Runtime under test: v1.1.6 here; Candidate* subclasses return the rebuilt runtime.
	 */
	protected static function make_runtime(): Runtime {
		return new LegacyRuntime();
	}

	/**
	 * Fake transport: records the final arguments and reports $transport_result.
	 *
	 * @param null|bool            $short_circuit Earlier short-circuit value.
	 * @param array<string, mixed> $atts          Final wp_mail() arguments.
	 */
	public function fake_transport( $short_circuit, array $atts ): bool {
		unset( $short_circuit );
		$this->sent[] = $atts;

		return $this->transport_result;
	}

	/**
	 * Legacy table name.
	 */
	protected static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'wml_entries';
	}

	/**
	 * Stores an email given as a legacy row and returns the ID v1 uses for it.
	 *
	 * @param array<string, string> $row Column values; defaults fill the rest.
	 */
	protected function insert_row( array $row = array() ): int {
		$now = current_time( 'mysql' );
		$row = array_merge(
			array(
				'to_email'         => 'recipient@example.test',
				'subject'          => 'Synthetic subject',
				'message'          => '<p>Synthetic body</p>',
				'headers'          => '',
				'attachments'      => 'false',
				'sent_date'        => $now,
				'captured_gmt'     => current_time( 'mysql', true ),
				'attachments_file' => '',
			),
			$row
		);
		$id  = $this->runtime->insert_row( $row );
		$this->assertGreaterThan( 0, $id );

		return $id;
	}

	/**
	 * Every stored email in v1.1.6 row form, oldest first.
	 *
	 * @return list<array<string, string|null>>
	 */
	protected function rows(): array {
		return $this->runtime->rows();
	}

	/**
	 * Creates a file under uploads and returns its path relative to the uploads directory.
	 *
	 * @param string $relative Path such as "2026/01/a.pdf".
	 */
	protected function upload_file( string $relative ): string {
		$path = trailingslashit( wp_get_upload_dir()['basedir'] ) . $relative;
		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, 'synthetic' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture file in the disposable uploads directory.
		$this->created_files[] = $path;

		return $relative;
	}

	/**
	 * Boots the runtime's routes on a fresh REST server.
	 */
	protected function boot_rest(): WP_REST_Server {
		$server                    = new WP_REST_Server();
		$GLOBALS['wp_rest_server'] = $server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Fresh REST server per test, as core tests do.
		add_action( 'rest_api_init', array( $this->runtime, 'boot_rest' ) );
		do_action( 'rest_api_init', $server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		return $server;
	}

	/**
	 * Dispatches a JSON POST request.
	 *
	 * @param string $route Route such as "/wml/v1/wml_logs".
	 * @param mixed  $body  JSON-encodable body.
	 */
	protected function post_json( string $route, $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_do_request( $request );
	}

	/**
	 * Dispatches a form-encoded POST request (as the legacy send_mail route reads body params).
	 *
	 * @param string               $route  Route.
	 * @param array<string, mixed> $params Body parameters.
	 * @param array<string, mixed> $files  File parameters, as in $_FILES.
	 */
	protected function post_form( string $route, array $params, array $files = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_header( 'Content-Type', 'application/x-www-form-urlencoded' );
		$request->set_body_params( $params );
		$request->set_file_params( $files );

		return rest_do_request( $request );
	}

	/**
	 * The legacy message filter: wp_kses with the post tags plus <style>.
	 *
	 * Core's handling of disallowed tags differs by version (WordPress 7.2 also
	 * drops <script> contents, 6.9 keeps them as text), so tests compare with the
	 * running core instead of one version's output.
	 *
	 * @param string $html Input HTML.
	 */
	protected static function legacy_kses( string $html ): string {
		$allowed          = wp_kses_allowed_html( 'post' );
		$allowed['style'] = array();

		return wp_kses( $html, $allowed );
	}

	/**
	 * Asserts a WP_Error response with the given code and status.
	 *
	 * @param WP_REST_Response $response Response.
	 * @param string           $code     Error code.
	 * @param int              $status   HTTP status.
	 */
	protected function assert_error( WP_REST_Response $response, string $code, int $status ): void {
		$this->assertSame( $status, $response->get_status() );
		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertSame( $code, $data['code'] ?? null );
	}

	/**
	 * Drops the legacy table (DDL: only outside a test transaction).
	 */
	protected static function drop_legacy_table(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) );
	}
}

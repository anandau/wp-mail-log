<?php
/**
 * Proofs: attempt/outcome correlation on real WordPress mail hooks.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Data-layer proof against custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Integration\Proofs;

use RuntimeException;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\AttemptObserver;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\Outcome;

/**
 * Every scenario has one expected outcome per wp_mail() call. The acceptance
 * rule is zero wrong correlations: an outcome may be `unknown`, but it may
 * never claim a status that belongs to a different call. Each scenario also
 * proves that arguments, return values and the sent message are identical
 * with and without the observer.
 *
 * @coversNothing
 * @group proofs
 */
final class CorrelationScenarioTest extends ProofTestCase {

	/**
	 * Outcomes received from the observer, in emission order.
	 *
	 * @var list<Outcome>
	 */
	private array $outcomes = array();

	/**
	 * UUIDs announced at observation time, in order.
	 *
	 * @var list<string>
	 */
	private array $started = array();

	/**
	 * Matrix rows for the evidence report.
	 *
	 * @var array<string, mixed>
	 */
	private static array $matrix = array();

	/**
	 * Writes the scenario matrix to the evidence file.
	 */
	public static function tear_down_after_class(): void {
		Evidence::record( 'correlation.matrix', self::$matrix );
		parent::tear_down_after_class();
	}

	/**
	 * Each scenario produces exactly the expected outcomes and changes nothing.
	 *
	 * @dataProvider scenarios
	 *
	 * @param callable                                  $scenario Runs wp_mail() calls; returns their results.
	 * @param list<array{0: string, 1: string, 2: int}> $expected Expected [status, reason, depth] in call order.
	 * @param callable|null                             $setup    Registers hooks that must run before the observer's; returns a cleanup callable.
	 */
	public function test_scenario( callable $scenario, array $expected, ?callable $setup = null ): void {
		$name = (string) $this->dataName();

		// Reference run without the observer.
		$cleanup = null === $setup ? null : $setup();
		$without = $this->run_scenario( $scenario, null );
		if ( is_callable( $cleanup ) ) {
			$cleanup();
		}

		// Observed run.
		$this->outcomes = array();
		$this->started  = array();
		$observer       = new AttemptObserver(
			function ( Outcome $outcome ): void {
				$this->outcomes[] = $outcome;
			},
			function ( string $uuid ): void {
				$this->started[] = $uuid;
			}
		);
		// Hooks from $setup are registered first, so at equal priority they run before the observer's.
		$cleanup = null === $setup ? null : $setup();
		$observer->register();
		$with = $this->run_scenario( $scenario, $observer );
		$observer->finish();
		$observer->unregister();
		if ( is_callable( $cleanup ) ) {
			$cleanup();
		}

		$this->assertSame( $without, $with, 'Observer changed hook order, filter values, results or sent messages.' );
		$this->assertSame( 0, $observer->pending() );

		// Order outcomes by the order their calls started, then compare.
		$by_uuid = array();
		foreach ( $this->outcomes as $outcome ) {
			$this->assertArrayNotHasKey( $outcome->attempt_uuid, $by_uuid, 'An attempt was resolved twice.' );
			$by_uuid[ $outcome->attempt_uuid ] = $outcome;
		}
		$actual = array();
		foreach ( $this->started as $uuid ) {
			$this->assertArrayHasKey( $uuid, $by_uuid, 'An observed attempt has no outcome.' );
			$actual[] = array( $by_uuid[ $uuid ]->status, $by_uuid[ $uuid ]->reason, $by_uuid[ $uuid ]->depth );
		}

		self::$matrix[ $name ] = array(
			'expected' => $expected,
			'actual'   => $actual,
		);
		$this->assertSame( $expected, $actual );

		foreach ( $this->outcomes as $outcome ) {
			if ( null !== $outcome->error_message ) {
				$this->assertSame( AttemptObserver::summary( (string) $outcome->error_code ), $outcome->error_message, 'Only fixed summaries may be stored.' );
			}
		}
	}

	/**
	 * Scenario catalogue.
	 *
	 * @return array<string, array{0: callable, 1: list<array{0: string, 1: string, 2: int}>, 2?: callable}>
	 */
	public static function scenarios(): array {
		$sent   = array( 'sent', 'transport_reported_success', 1 );
		$failed = array( 'failed', 'transport_reported_failure', 1 );

		return array(
			'success'                                 => array(
				static fn (): array => array( wp_mail( 'a@example.test', 'S', 'Body' ) ),
				array( $sent ),
			),
			'transport failure'                       => array(
				static function (): array {
					self::mailer()->script = array( false );
					return array( wp_mail( 'a@example.test', 'S', 'Body' ) );
				},
				array( $failed ),
			),
			'invalid sender (failure before send)'    => array(
				static function (): array {
					$from = static fn (): string => 'not-an-address';
					add_filter( 'wp_mail_from', $from );
					$result = wp_mail( 'a@example.test', 'S', 'Body' );
					remove_filter( 'wp_mail_from', $from );
					return array( $result );
				},
				array( $failed ),
			),
			'no valid recipient'                      => array(
				static fn (): array => array( wp_mail( 'not-an-address', 'S', 'Body' ) ),
				array( $failed ),
			),
			'short-circuit true (queue/API plugin)'   => array(
				static fn (): array => self::with_pre( true, static fn (): array => array( wp_mail( 'a@example.test', 'S', 'Body' ) ) ),
				array( array( 'externally_handled', 'short_circuit_true', 1 ) ),
			),
			'short-circuit false'                     => array(
				static fn (): array => self::with_pre( false, static fn (): array => array( wp_mail( 'a@example.test', 'S', 'Body' ) ) ),
				array( array( 'externally_handled', 'short_circuit_false', 1 ) ),
			),
			'short-circuit non-boolean'               => array(
				static fn (): array => self::with_pre( 'queued', static fn (): array => array( wp_mail( 'a@example.test', 'S', 'Body' ) ) ),
				array( array( 'externally_handled', 'short_circuit_other', 1 ) ),
			),
			'nested mail from failure handler'        => array(
				static function (): array {
					self::mailer()->script = array( false, true );
					$alert = static function (): void {
						wp_mail( 'admin@example.test', 'Alert: mail failed', 'Body' );
					};
					add_action( 'wp_mail_failed', $alert );
					$result = wp_mail( 'a@example.test', 'S', 'Body' );
					remove_action( 'wp_mail_failed', $alert );
					return array( $result );
				},
				array( $failed, array( 'sent', 'transport_reported_success', 2 ) ),
			),
			'nested identical retry, handler runs before observer' => array(
				static function (): array {
					self::mailer()->script = array( false, true );
					return array( wp_mail( 'a@example.test', 'S', 'Body' ) );
				},
				array( $failed, array( 'sent', 'transport_reported_success', 2 ) ),
				static function (): callable {
					// Same priority as the observer but registered first, so it runs first:
					// the identical retry starts and finishes before the outer failure is seen.
					$retry = static function (): void {
						static $once = false;
						if ( ! $once ) {
							$once = true;
							wp_mail( 'a@example.test', 'S', 'Body' );
						}
					};
					add_action( 'wp_mail_failed', $retry, PHP_INT_MIN );
					return static function () use ( $retry ): void {
						remove_action( 'wp_mail_failed', $retry, PHP_INT_MIN );
					};
				},
			),
			'nested identical copy, success handler runs before observer' => array(
				static fn (): array => array( wp_mail( 'a@example.test', 'S', 'Body' ) ),
				array( $sent, array( 'sent', 'transport_reported_success', 2 ) ),
				static function (): callable {
					$copy = static function (): void {
						static $depth = 0;
						if ( 0 === $depth ) {
							++$depth;
							wp_mail( 'a@example.test', 'S', 'Body' );
							--$depth;
						}
					};
					add_action( 'wp_mail_succeeded', $copy, PHP_INT_MIN );
					return static function () use ( $copy ): void {
						remove_action( 'wp_mail_succeeded', $copy, PHP_INT_MIN );
					};
				},
			),
			'nested mail from success handler'        => array(
				static function (): array {
					// A recursion guard, not remove_all_actions() on its own priority: removing the
					// running priority triggers a core WP_Hook quirk pinned in WpHookQuirkTest.
					$copy = static function (): void {
						static $sending = false;
						if ( ! $sending ) {
							$sending = true;
							wp_mail( 'copy@example.test', 'Copy', 'Body' );
							$sending = false;
						}
					};
					add_action( 'wp_mail_succeeded', $copy );
					$result = wp_mail( 'a@example.test', 'S', 'Body' );
					remove_action( 'wp_mail_succeeded', $copy );
					return array( $result );
				},
				array( $sent, array( 'sent', 'transport_reported_success', 2 ) ),
			),
			'identical mails back to back'            => array(
				static fn (): array => array(
					wp_mail( 'a@example.test', 'Same', 'Body' ),
					wp_mail( 'a@example.test', 'Same', 'Body' ),
					wp_mail( 'a@example.test', 'Same', 'Body' ),
				),
				array( $sent, $sent, $sent ),
			),
			'failure between identical successes'     => array(
				static function (): array {
					self::mailer()->script = array( true, false, true );
					return array(
						wp_mail( 'a@example.test', 'Same', 'Body' ),
						wp_mail( 'a@example.test', 'Same', 'Body' ),
						wp_mail( 'a@example.test', 'Same', 'Body' ),
					);
				},
				array( $sent, $failed, $sent ),
			),
			'arguments changed after observation'     => array(
				static function (): array {
					$late = static function ( array $atts ): array {
						$atts['subject'] .= ' [changed later]';
						return $atts;
					};
					add_filter( 'wp_mail', $late, PHP_INT_MAX );
					$result = wp_mail( 'a@example.test', 'S', 'Body' );
					remove_filter( 'wp_mail', $late, PHP_INT_MAX );
					return array( $result );
				},
				array( array( 'unknown', 'fingerprint_mismatch', 1 ) ),
			),
			'arguments changed before observation'    => array(
				static function (): array {
					$early = static function ( array $atts ): array {
						$atts['to'] = 'rewritten@example.test';
						return $atts;
					};
					add_filter( 'wp_mail', $early, 5 );
					$result = wp_mail( 'a@example.test', 'S', 'Body' );
					remove_filter( 'wp_mail', $early, 5 );
					return array( $result );
				},
				array( $sent ),
			),
			'exception from phpmailer_init hook'      => array(
				static function (): array {
					$boom = static function (): void {
						throw new RuntimeException( 'Third-party hook failure' );
					};
					add_action( 'phpmailer_init', $boom );
					$caught = false;
					try {
						wp_mail( 'a@example.test', 'S', 'Body' );
					} catch ( RuntimeException $e ) {
						$caught = true;
					}
					remove_action( 'phpmailer_init', $boom );
					return array( $caught, wp_mail( 'b@example.test', 'Next', 'Body' ) );
				},
				array( array( 'unknown', 'no_terminal_event', 1 ), $sent ),
			),
			'filter applied without sending (custom replacement)' => array(
				static fn (): array => array(
					apply_filters(
						'wp_mail',
						array(
							'to'      => 'a@example.test',
							'subject' => 'Replacement transport',
							'message' => 'Body',
						)
					),
				),
				array( array( 'unknown', 'outside_wp_mail', 0 ) ),
			),
			'display names, spacing and case'         => array(
				static fn (): array => array( wp_mail( 'Alice <Alice@Example.test>,  bob@example.test ', 'S', 'Body' ) ),
				array( $sent ),
			),
			'array recipients and string attachments' => array(
				static fn (): array => self::with_fixture(
					static fn ( string $file ): array => array( wp_mail( array( 'a@example.test', 'b@example.test' ), 'S', 'Body', '', $file . "\n" ) )
				),
				array( $sent ),
			),
			'bcc, cc and attachment'                  => array(
				static fn (): array => self::with_fixture(
					static fn ( string $file ): array => array( wp_mail( 'a@example.test', 'S', 'Body', array( 'Cc: c@example.test', 'Bcc: hidden@example.test' ), array( $file ) ) )
				),
				array( $sent ),
			),
			'aborted call, then identical call the observer misses' => array(
				static fn ( ?AttemptObserver $observer ): array => self::abort_then_unobserved( $observer, 'a@example.test', 'S' ),
				array( array( 'unknown', 'no_terminal_event', 1 ) ),
			),
			'aborted call, then different call the observer misses' => array(
				static fn ( ?AttemptObserver $observer ): array => self::abort_then_unobserved( $observer, 'b@example.test', 'Other' ),
				array( array( 'unknown', 'no_terminal_event', 1 ) ),
			),
			'early pre filter throws, then identical call misses the start hook' => array(
				static function ( ?AttemptObserver $observer ): array {
					$throw = static function (): void {
						throw new RuntimeException( 'Early pre_wp_mail filter failure' );
					};
					add_filter( 'pre_wp_mail', $throw, 5 );
					$caught = false;
					try {
						wp_mail( 'a@example.test', 'S', 'Body' );
					} catch ( RuntimeException $e ) {
						$caught = true;
					}
					remove_filter( 'pre_wp_mail', $throw, 5 );
					$result = self::bypassing( $observer, array( 'start' ), static fn (): bool => wp_mail( 'a@example.test', 'S', 'Body' ) );
					return array( $caught, $result );
				},
				array( array( 'unknown', 'no_terminal_event', 1 ) ),
			),
			'aborted after arming, then identical call misses start and pre hooks' => array(
				static function ( ?AttemptObserver $observer ): array {
					$boom = static function (): void {
						throw new RuntimeException( 'Third-party hook failure' );
					};
					add_action( 'phpmailer_init', $boom );
					$caught = false;
					try {
						wp_mail( 'a@example.test', 'S', 'Body' );
					} catch ( RuntimeException $e ) {
						$caught = true;
					}
					remove_action( 'phpmailer_init', $boom );
					$result = self::bypassing( $observer, array( 'start', 'pre_entry', 'pre_exit' ), static fn (): bool => wp_mail( 'a@example.test', 'S', 'Body' ) );
					return array( $caught, $result );
				},
				array( array( 'unknown', 'no_terminal_event', 1 ) ),
			),
			'array headers'                           => array(
				static fn (): array => array( wp_mail( 'a@example.test', 'S', 'Body', array( 'Cc: c@example.test', 'Content-Type: text/html' ) ) ),
				array( $sent ),
			),
			'legacy v1.1.6 capture alongside'         => array(
				static function (): array {
					add_filter( 'wp_mail', array( \WML\Classes\Capture_Mail::class, 'log_email' ) );
					$result = wp_mail( 'a@example.test', 'Legacy logged', 'Body' );
					remove_filter( 'wp_mail', array( \WML\Classes\Capture_Mail::class, 'log_email' ) );
					global $wpdb;
					return array( $result, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE subject = %s', self::legacy_table(), 'Legacy logged' ) ) );
				},
				array( $sent ),
			),
		);
	}

	/**
	 * Runs a scenario on a fresh mailer and returns everything observable:
	 * scenario results; hook order with the exact value every filter and action
	 * received after the observer ran; and each message handed to the transport
	 * (To, Cc, Bcc, subject, body, headers).
	 *
	 * @param callable             $scenario Scenario; receives the observer (null in the reference run).
	 * @param AttemptObserver|null $observer Registered observer, if any.
	 * @return array<string, mixed>
	 */
	private function run_scenario( callable $scenario, ?AttemptObserver $observer ): array {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::legacy_table() ) );
		$GLOBALS['phpmailer'] = new ScriptedMailer( true ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Swaps the test suite's mock mailer, as reset_phpmailer_instance() does.
		self::$fixtures       = array();

		// Probes are added after the observer at the same priority, so they see its output.
		$hooks  = array();
		$probes = array(
			'wp_mail'           => static function ( mixed $atts ) use ( &$hooks ): mixed {
				$hooks[] = array( 'wp_mail', $atts );
				return $atts;
			},
			'pre_wp_mail'       => static function ( mixed $pre, mixed $atts = null ) use ( &$hooks ): mixed {
				$hooks[] = array( 'pre_wp_mail', $pre, $atts );
				return $pre;
			},
			'phpmailer_init'    => static function ( mixed $mailer ) use ( &$hooks ): void {
				$hooks[] = $mailer instanceof \PHPMailer\PHPMailer\PHPMailer
					? array( 'phpmailer_init', $mailer->getToAddresses(), $mailer->getCcAddresses(), $mailer->getBccAddresses(), $mailer->getAttachments(), $mailer->Subject ) // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
					: array( 'phpmailer_init', null );
			},
			'wp_mail_succeeded' => static function ( mixed $data ) use ( &$hooks ): void {
				$hooks[] = array( 'wp_mail_succeeded', $data );
			},
			'wp_mail_failed'    => static function ( mixed $error ) use ( &$hooks ): void {
				$hooks[] = array( 'wp_mail_failed', $error instanceof \WP_Error ? array( $error->get_error_message(), $error->get_error_data() ) : null );
			},
		);
		foreach ( $probes as $hook => $probe ) {
			add_filter( $hook, $probe, PHP_INT_MAX, 2 );
		}
		try {
			$results = $scenario( $observer );
		} finally {
			foreach ( $probes as $hook => $probe ) {
				remove_filter( $hook, $probe, PHP_INT_MAX );
			}
		}

		$observed = array(
			'results' => $results,
			'hooks'   => $hooks,
			'sent'    => array_map(
				// Message-ID, Date and MIME boundaries are random per send; compare everything else.
				static fn ( array $sent ): array => array(
					'to'      => $sent['to'],
					'cc'      => $sent['cc'],
					'bcc'     => $sent['bcc'],
					'subject' => $sent['subject'],
					'body'    => preg_replace( '/b[12]=_[A-Za-z0-9]+/', 'BOUNDARY', (string) $sent['body'] ),
					'header'  => preg_replace( array( '/^(Date|Message-ID):.*$/mi', '/b[12]=_[A-Za-z0-9]+/' ), array( '', 'BOUNDARY' ), (string) $sent['header'] ),
				),
				self::mailer()->mock_sent
			),
		);

		// Fixture files are unique per run: normalise only their generated path and name.
		$json = (string) wp_json_encode( $observed, JSON_UNESCAPED_SLASHES );
		foreach ( self::$fixtures as $file ) {
			$json = str_replace( array( $file, basename( $file ) ), array( 'FIXTURE_PATH', 'FIXTURE_NAME' ), $json );
		}
		$decoded = json_decode( $json, true );
		$this->assertIsArray( $decoded );

		return $decoded;
	}

	/**
	 * Synthetic attachment fixtures created during the current run.
	 *
	 * @var list<string>
	 */
	private static array $fixtures = array();

	/**
	 * Runs $callback with a unique, atomically created attachment file that is always removed.
	 *
	 * @param callable $callback Receives the fixture path.
	 * @return array<mixed>
	 */
	private static function with_fixture( callable $callback ): array {
		$file = tempnam( sys_get_temp_dir(), 'wml-proof-' );
		self::assertIsString( $file );
		self::$fixtures[] = $file;
		try {
			file_put_contents( $file, 'Synthetic attachment' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Synthetic fixture.
			return (array) $callback( $file );
		} finally {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Synthetic fixture.
		}
	}

	/**
	 * Runs $callback with some of the observer's hooks removed (simulating
	 * another plugin bypassing them for one call), then restores them.
	 *
	 * @param AttemptObserver|null $observer Observer (null in the reference run).
	 * @param string[]             $names    Keys of AttemptObserver::HOOKS to bypass.
	 * @param callable             $callback Call to run.
	 * @return mixed
	 */
	private static function bypassing( ?AttemptObserver $observer, array $names, callable $callback ): mixed {
		if ( null === $observer ) {
			return $callback();
		}
		foreach ( $names as $name ) {
			[ $hook, $method, $priority ] = AttemptObserver::HOOKS[ $name ];
			remove_filter( $hook, array( $observer, $method ), $priority );
		}
		try {
			return $callback();
		} finally {
			foreach ( $names as $name ) {
				[ $hook, $method, $priority, $args ] = AttemptObserver::HOOKS[ $name ];
				add_filter( $hook, array( $observer, $method ), $priority, $args );
			}
		}
	}

	/**
	 * An observed call aborts (exception escapes wp_mail) and the next call,
	 * with the given recipient and subject, is not observed at start.
	 *
	 * @param AttemptObserver|null $observer Observer (null in the reference run).
	 * @param string               $to       Recipient of the second call.
	 * @param string               $subject  Subject of the second call.
	 * @return array<mixed>
	 */
	private static function abort_then_unobserved( ?AttemptObserver $observer, string $to, string $subject ): array {
		$boom = static function (): void {
			throw new RuntimeException( 'Third-party hook failure' );
		};
		add_action( 'phpmailer_init', $boom );
		$caught = false;
		try {
			wp_mail( 'a@example.test', 'S', 'Body' );
		} catch ( RuntimeException $e ) {
			$caught = true;
		}
		remove_action( 'phpmailer_init', $boom );

		// Something removes the observer's start hook for the next call only.
		if ( null !== $observer ) {
			remove_filter( 'wp_mail', array( $observer, 'on_wp_mail' ), PHP_INT_MAX );
		}
		$result = wp_mail( $to, $subject, 'Body' );
		if ( null !== $observer ) {
			add_filter( 'wp_mail', array( $observer, 'on_wp_mail' ), PHP_INT_MAX );
		}

		return array( $caught, $result );
	}

	/**
	 * Runs $callback with a pre_wp_mail short-circuit returning $value.
	 *
	 * @param mixed    $value    Short-circuit value.
	 * @param callable $callback Scenario body.
	 * @return array<mixed>
	 */
	private static function with_pre( mixed $value, callable $callback ): array {
		$pre    = static fn (): mixed => $value;
		add_filter( 'pre_wp_mail', $pre );
		$result = $callback();
		remove_filter( 'pre_wp_mail', $pre );

		return (array) $result;
	}

	/**
	 * Current scripted mailer.
	 */
	private static function mailer(): ScriptedMailer {
		$mailer = $GLOBALS['phpmailer'];
		self::assertInstanceOf( ScriptedMailer::class, $mailer );

		return $mailer;
	}
}

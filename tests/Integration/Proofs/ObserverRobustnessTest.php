<?php
/**
 * Proofs: observer safety outside the happy path.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Proofs;

use RuntimeException;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\AttemptObserver;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\Outcome;

/**
 * Positive attribution needs an active, observed wp_mail() invocation; sink
 * failures never escape or stop later observation; provider diagnostics are
 * never stored verbatim.
 *
 * @coversNothing
 * @group proofs
 */
final class ObserverRobustnessTest extends ProofTestCase {

	/**
	 * Hooks fired outside any wp_mail() call never produce a positive outcome
	 * (review F1: "separated depth-zero hooks").
	 */
	public function test_terminal_event_outside_wp_mail_is_never_attributed(): void {
		$outcomes = array();
		$observer = new AttemptObserver(
			static function ( Outcome $outcome ) use ( &$outcomes ): void {
				$outcomes[] = $outcome;
			}
		);
		$atts     = array(
			'to'          => 'a@example.test',
			'subject'     => 'Depth zero',
			'message'     => 'Body',
			'attachments' => array(),
		);

		$observer->on_wp_mail( $atts );
		$observer->on_succeeded( $atts );
		$observer->on_failed( new \WP_Error( 'wp_mail_failed', 'Synthetic', $atts ) );
		$observer->finish();

		$this->assertSame( 0, $observer->pending() );
		$this->assertCount( 1, $outcomes );
		$this->assertSame( 'unknown', $outcomes[0]->status );
		$this->assertSame( 'outside_wp_mail', $outcomes[0]->reason );
	}

	/**
	 * A throwing outcome sink never escapes, and later attempts are still observed and reported.
	 */
	public function test_throwing_outcome_sink_is_isolated(): void {
		$delivered = array();
		$calls     = 0;
		$observer  = new AttemptObserver(
			static function ( Outcome $outcome ) use ( &$delivered, &$calls ): void {
				++$calls;
				if ( 1 === $calls ) {
					throw new RuntimeException( 'Sink failure' );
				}
				$delivered[] = $outcome->status;
			}
		);
		$observer->register();

		$this->assertTrue( wp_mail( 'a@example.test', 'First', 'Body' ) );
		$this->assertTrue( wp_mail( 'b@example.test', 'Second', 'Body' ) );
		$observer->finish();
		$observer->unregister();

		$this->assertSame( 2, $calls );
		$this->assertSame( array( 'sent' ), $delivered );
		$this->assertSame( 0, $observer->pending() );
	}

	/**
	 * Finalization completes for every pending attempt even if the sink always throws.
	 */
	public function test_finish_survives_a_throwing_sink(): void {
		$calls    = 0;
		$observer = new AttemptObserver(
			static function () use ( &$calls ): void {
				++$calls;
				throw new RuntimeException( 'Sink failure' );
			}
		);
		$boom     = static function (): void {
			throw new RuntimeException( 'Third-party hook failure' );
		};

		$observer->register();
		add_action( 'phpmailer_init', $boom );
		try {
			try {
				wp_mail( 'a@example.test', 'Aborted', 'Body' );
				$this->fail( 'The synthetic hook failure should escape wp_mail().' );
			} catch ( RuntimeException $e ) {
				$this->assertSame( 'Third-party hook failure', $e->getMessage() );
			}

			// The aborted attempt is genuinely pending and nothing was emitted yet.
			$this->assertSame( 1, $observer->pending() );
			$this->assertSame( 0, $calls );

			$observer->finish();

			$this->assertSame( 1, $calls, 'The throwing sink ran once, inside finish().' );
			$this->assertSame( 0, $observer->pending() );
		} finally {
			remove_action( 'phpmailer_init', $boom );
			$observer->unregister();
		}
	}

	/**
	 * A throwing start callback does not stop the attempt from being correlated.
	 */
	public function test_throwing_start_callback_is_isolated(): void {
		$statuses = array();
		$observer = new AttemptObserver(
			static function ( Outcome $outcome ) use ( &$statuses ): void {
				$statuses[] = $outcome->status;
			},
			static function (): void {
				throw new RuntimeException( 'Writer failure' );
			}
		);
		$observer->register();

		$this->assertTrue( wp_mail( 'a@example.test', 'Start fails', 'Body' ) );
		$this->assertTrue( wp_mail( 'b@example.test', 'Start fails again', 'Body' ) );
		$observer->finish();
		$observer->unregister();

		$this->assertSame( array( 'sent', 'sent' ), $statuses );
	}

	/**
	 * Provider diagnostics are reduced to an allowlisted code and a fixed summary
	 * (review F7). Assertions avoid echoing the synthetic inputs.
	 */
	public function test_provider_diagnostics_are_never_stored_verbatim(): void {
		$markers = array( 'SYNTH-SECRET-MARKER', 'BODY-FRAGMENT-MARKER', 'my secrets', 'smtp.conf', 'Bearer' );
		$mailer  = $GLOBALS['phpmailer'];
		$this->assertInstanceOf( ScriptedMailer::class, $mailer );
		$mailer->script          = array( false );
		$mailer->failure_message = 'Provider said: Authorization: Bearer SYNTH-SECRET-MARKER; echoed "BODY-FRAGMENT-MARKER"; config /var/my secrets/smtp.conf';

		$outcomes = array();
		$observer = new AttemptObserver(
			static function ( Outcome $outcome ) use ( &$outcomes ): void {
				$outcomes[] = $outcome;
			}
		);
		$observer->register();
		$this->assertFalse( wp_mail( 'a@example.test', 'Fails', 'BODY-FRAGMENT-MARKER' ) );
		$observer->finish();
		$observer->unregister();

		$this->assertCount( 1, $outcomes );
		$this->assertSame( 'failed', $outcomes[0]->status );
		$this->assertSame( 'phpmailer_42', $outcomes[0]->error_code );
		$stored = (string) $outcomes[0]->error_message;
		foreach ( $markers as $index => $marker ) {
			$this->assertFalse( str_contains( $stored, $marker ), "Diagnostic marker #{$index} was stored." );
		}
		$this->assertSame( AttemptObserver::summary( 'phpmailer_42' ), $stored );
	}
}

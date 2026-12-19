<?php
/**
 * Exceptions inside store writes never leak shared state or change mail (round 1, F1).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Store;

use RuntimeException;
use WPVibes\WPMailLog\Domain\Capture\Omission;
use WPVibes\WPMailLog\Domain\Storage\ProvisionResult;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;

/**
 * A query filter that throws on a store statement: the shared connection's
 * error suppression is restored to its exact previous value, the mail
 * arguments and the wp_mail() result are unchanged, and the event is counted.
 *
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\FailureStore
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\StoreProvisioner
 * @covers \WPVibes\WPMailLog\Application\Capture\EmailCaptureService
 * @covers \WPVibes\WPMailLog\Application\Capture\MailEventObserver
 */
final class FaultIsolationTest extends StoreTestCase {

	/**
	 * Initial suppression states.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function initial_states(): array {
		return array(
			'errors shown'      => array( false ),
			'errors suppressed' => array( true ),
		);
	}

	/**
	 * A throwing email INSERT: counted as capture_error, mail unchanged, state restored.
	 *
	 * @dataProvider initial_states
	 *
	 * @param bool $initial Suppression before the send.
	 */
	public function test_throwing_email_insert( bool $initial ): void {
		global $wpdb;
		$this->provision();
		$this->throw_on( 'INSERT INTO `' . self::table( StoreSchema::EMAILS ) . '`' );
		$seen = $this->watch_sent_subject();
		$wpdb->suppress_errors( $initial );

		$result = wp_mail( 'a@example.test', 'Unchanged subject', 'Body' );

		$this->assertSame( $initial, $this->suppression() );
		$this->assertTrue( $result );
		$this->assertSame( array( 'Unchanged subject' ), $seen->subjects );
		$this->assertSame( 1, $this->store->omissions->totals()[ Omission::CAPTURE_ERROR ]['count'] ?? 0 );
		$wpdb->suppress_errors( false );
	}

	/**
	 * A throwing failure INSERT or prune: wp_mail() still returns false and the call closes.
	 *
	 * @dataProvider throwing_failure_statements
	 *
	 * @param bool   $initial Suppression before the send.
	 * @param string $prefix  Statement that throws.
	 */
	public function test_throwing_failure_write( bool $initial, string $prefix ): void {
		global $wpdb;
		$this->provision();
		$this->throw_on( str_replace( '{failures}', self::table( StoreSchema::FAILURES ), $prefix ) );
		$this->mailer()->script = array( false );
		$wpdb->suppress_errors( $initial );

		$result = wp_mail( 'a@example.test', 'Fails', 'Body' );

		$this->assertSame( $initial, $this->suppression() );
		$this->assertFalse( $result );
		$this->assertSame( 0, $this->store->request->open_call() );
		$wpdb->suppress_errors( false );
	}

	/**
	 * Failure statements that throw, for both initial states.
	 *
	 * @return array<string, array{bool, string}>
	 */
	public static function throwing_failure_statements(): array {
		$cases = array();
		foreach ( self::initial_states() as $label => $state ) {
			$cases[ "insert, {$label}" ] = array( $state[0], 'INSERT INTO `{failures}`' );
			$cases[ "prune, {$label}" ]  = array( $state[0], 'DELETE FROM `{failures}`' );
		}

		return $cases;
	}

	/**
	 * A throwing CREATE TABLE: provisioning reports interrupted and restores the state.
	 *
	 * @dataProvider initial_states
	 *
	 * @param bool $initial Suppression before provisioning.
	 */
	public function test_throwing_create( bool $initial ): void {
		global $wpdb;
		$this->throw_on( 'CREATE TABLE IF NOT EXISTS `' . self::table( StoreSchema::FAILURES ) . '`' );
		$wpdb->suppress_errors( $initial );

		$result = $this->store->provisioner->provision( time() );

		$this->assertSame( $initial, $this->suppression() );
		$this->assertSame( ProvisionResult::FAILED, $result->state );
		$this->assertSame( 'interrupted', $result->reason );
		$wpdb->suppress_errors( false );
	}

	/**
	 * Current suppression state, read without changing it.
	 */
	private function suppression(): bool {
		global $wpdb;
		$state = $wpdb->suppress_errors( true );
		$wpdb->suppress_errors( $state );

		return $state;
	}

	/**
	 * Makes every query starting with $prefix throw.
	 *
	 * @param string $prefix Statement prefix.
	 */
	private function throw_on( string $prefix ): void {
		add_filter(
			'query',
			static function ( string $query ) use ( $prefix ): string {
				if ( str_starts_with( $query, $prefix ) ) {
					throw new RuntimeException( 'Synthetic database fault' );
				}

				return $query;
			}
		);
	}

	/**
	 * Records the subject PHPMailer receives.
	 *
	 * @return object{subjects: list<string>}
	 */
	private function watch_sent_subject(): object {
		$seen           = new \stdClass();
		$seen->subjects = array();
		add_action(
			'phpmailer_init',
			static function ( $mailer ) use ( $seen ): void {
				$seen->subjects[] = (string) $mailer->Subject; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			}
		);

		return $seen;
	}
}

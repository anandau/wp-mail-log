<?php
/**
 * Measurements for 1C: per-mail cost against v1.1.6 and first-provisioning latency.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom tables; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Integration\Store;

use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Tests\Integration\Proofs\Evidence;

/**
 * Records timings as evidence (WML_PROOF_EVIDENCE); assertions cover
 * correctness only. Excluded from the default run: `composer test:measure`.
 *
 * @coversNothing
 * @group measurement
 */
final class StoreMeasurementTest extends StoreTestCase {

	/**
	 * Per-mail cost: no logger, v1.1.6 capture and the new store, for a 1 KB and a 10 MB body.
	 */
	public function test_per_mail_cost_against_v116(): void {
		$this->provision();
		require_once dirname( __DIR__, 3 ) . '/classes/capture-mail.php';
		$bodies  = array(
			'1kb'  => str_repeat( 'x', 1024 ),
			'10mb' => str_repeat( "Ünïcödé line ✓ 0123456789\n", (int) ceil( 10 * 1024 * 1024 / 30 ) ),
		);
		$results = array();

		foreach ( $bodies as $size => $body ) {
			$runs = '1kb' === $size ? 20 : 3;

			$this->store->unregister();
			$results[ $size ]['no_logger_ms'] = $this->median_ms( $runs, $body );

			add_filter( 'wp_mail', array( \WML\Classes\Capture_Mail::class, 'log_email' ) );
			$results[ $size ]['v116_ms'] = $this->median_ms( $runs, $body );
			remove_filter( 'wp_mail', array( \WML\Classes\Capture_Mail::class, 'log_email' ) );

			$this->store->register();
			$results[ $size ]['store_ms'] = $this->median_ms( $runs, $body );
		}

		$stored = self::rows( StoreSchema::EMAILS );
		$this->assertSame( 23, count( $stored ) );
		$this->assertSame( hash( 'sha256', $bodies['10mb'] ), hash( 'sha256', (string) end( $stored )['message'] ) );

		Evidence::record( 'measurements.store_per_mail', $results );
	}

	/**
	 * Latency added to the one request that provisions after an update.
	 */
	public function test_first_provisioning_latency(): void {
		$this->seed_legacy();
		$start = hrtime( true );
		$this->store->maintenance->provision_if_needed();
		$first_ms = ( hrtime( true ) - $start ) / 1e6;

		$start = hrtime( true );
		$this->store->maintenance->provision_if_needed();
		$later_ms = ( hrtime( true ) - $start ) / 1e6;

		$this->assertTrue( $this->store->provisioner->is_recorded() );
		Evidence::record(
			'measurements.store_first_provisioning',
			array(
				'first_request_ms' => round( $first_ms, 2 ),
				'later_request_ms' => round( $later_ms, 3 ),
			)
		);
	}

	/**
	 * Median wall time of wp_mail() in milliseconds.
	 *
	 * @param int    $runs Runs.
	 * @param string $body Message body.
	 */
	private function median_ms( int $runs, string $body ): float {
		$times = array();
		for ( $i = 0; $i < $runs; $i++ ) {
			$start = hrtime( true );
			$this->assertTrue( wp_mail( 'a@example.test', 'Measured', $body ) );
			$times[] = ( hrtime( true ) - $start ) / 1e6;
		}
		sort( $times );

		return round( $times[ intdiv( count( $times ), 2 ) ], 2 );
	}
}

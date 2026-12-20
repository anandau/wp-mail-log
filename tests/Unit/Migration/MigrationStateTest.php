<?php
/**
 * D36: the stored migration state reads back only when well formed.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Unit\Migration;

use PHPUnit\Framework\TestCase;
use WPVibes\WPMailLog\Domain\Migration\MigrationState;

/**
 * Round trip and rejection of malformed values.
 *
 * @covers \WPVibes\WPMailLog\Domain\Migration\MigrationState
 */
final class MigrationStateTest extends TestCase {

	/**
	 * A stored state round-trips, and the counts add up.
	 */
	public function test_round_trip(): void {
		$state = new MigrationState( MigrationState::PAUSED, MigrationState::SCOPE_7_DAYS, '2026-12-13 10:00:00', 900, 40, 30, 5, 1, 2, 41, 2, '2026-12-20 04:00:00' );

		$this->assertEquals( $state, MigrationState::from( $state->to_array() ) );
		$this->assertSame( 38, $state->handled() );
		$this->assertTrue( $state->is_active() );
	}

	/**
	 * Malformed stored values.
	 *
	 * @return array<string, array{mixed}>
	 */
	public static function malformed(): array {
		$good = ( new MigrationState( MigrationState::RUNNING, MigrationState::SCOPE_ALL, null, 10, 0 ) )->to_array();

		return array(
			'not an array'           => array( 'running' ),
			'unknown status'         => array( array_merge( $good, array( 'status' => 'copying' ) ) ),
			'unknown scope'          => array( array_merge( $good, array( 'scope' => '90' ) ) ),
			'negative cursor'        => array( array_merge( $good, array( 'cursor' => -1 ) ) ),
			'string count'           => array( array_merge( $good, array( 'copied' => '3' ) ) ),
			'all scope with cutoff'  => array( array_merge( $good, array( 'cutoff' => '2026-12-13 10:00:00' ) ) ),
			'dated scope, no cutoff' => array( array_merge( $good, array( 'scope' => '30' ) ) ),
			'missing snapshot'       => array( array_diff_key( $good, array( 'snapshot_max' => true ) ) ),
		);
	}

	/**
	 * A malformed value is no state at all.
	 *
	 * @dataProvider malformed
	 *
	 * @param mixed $stored Stored value.
	 */
	public function test_malformed_is_null( mixed $stored ): void {
		$this->assertNull( MigrationState::from( $stored ) );
	}
}

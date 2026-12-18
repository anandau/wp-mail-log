<?php
/**
 * Base class for decision tests on the rebuilt runtime.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Tests\Integration\Parity\CandidateRuntime;
use WPVibes\WPMailLog\Tests\Integration\Parity\ParityTestCase;
use WPVibes\WPMailLog\Tests\Integration\Parity\Runtime;

/**
 * Same harness as the parity suite, always on the candidate runtime.
 */
abstract class CandidateTestCase extends ParityTestCase {

	/**
	 * The rebuilt runtime.
	 */
	protected static function make_runtime(): Runtime {
		return new CandidateRuntime();
	}

	/**
	 * The candidate runtime of the current test.
	 */
	protected function candidate(): CandidateRuntime {
		$this->assertInstanceOf( CandidateRuntime::class, $this->runtime );

		return $this->runtime;
	}

	/**
	 * Omission totals by reason, counts only.
	 *
	 * @return array<string, int>
	 */
	protected function omission_counts(): array {
		return array_map( static fn( array $total ): int => $total['count'], $this->candidate()->omissions->totals() );
	}
}

<?php
/**
 * Counts emails a privacy rule kept out of the log (Phase 2, 2E, D53).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

/**
 * Per rule, how many emails "Don't log" skipped and when last: a rule ID, a
 * number and a time only, never recipients, subjects or bodies (as D31).
 * One option, not autoloaded. Counts of removed rules are dropped when the
 * rules are saved. Like D31 the count is a lower bound: two emails skipped at
 * the same moment, or a failed write, can each lose an increment, so the
 * screen says "at least".
 */
final class PrivacySkipCounter {

	public const OPTION = 'wml_privacy_skipped';

	/**
	 * Counts one skipped email.
	 *
	 * @param string $rule Rule ID.
	 * @param int    $time Unix time.
	 */
	public function record( string $rule, int $time ): void {
		$counts          = $this->counts();
		$counts[ $rule ] = array(
			'count'    => ( $counts[ $rule ]['count'] ?? 0 ) + 1,
			'last_gmt' => gmdate( 'Y-m-d H:i:s', $time ),
		);
		update_option( self::OPTION, $counts, false );
	}

	/**
	 * Counts per rule ID.
	 *
	 * @return array<string, array{count: int, last_gmt: string}>
	 */
	public function counts(): array {
		$value  = get_option( self::OPTION, array() );
		$counts = array();
		foreach ( is_array( $value ) ? $value : array() as $rule => $entry ) {
			if ( is_string( $rule ) && is_array( $entry ) && is_int( $entry['count'] ?? null ) && is_string( $entry['last_gmt'] ?? null ) ) {
				$counts[ $rule ] = array(
					'count'    => $entry['count'],
					'last_gmt' => $entry['last_gmt'],
				);
			}
		}

		return $counts;
	}

	/**
	 * Keeps only the counts of these rules.
	 *
	 * @param string[] $rules Rule IDs that still exist.
	 */
	public function keep( array $rules ): void {
		$counts = array_intersect_key( $this->counts(), array_flip( $rules ) );
		if ( array() === $counts ) {
			delete_option( self::OPTION );

			return;
		}
		update_option( self::OPTION, $counts, false );
	}
}

<?php
/**
 * Counts emails a privacy rule kept out of the log (Phase 2, 2E, D53).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use wpdb;

/**
 * Per rule, how many emails "Don't log" skipped and when last: a rule ID, a
 * number and a time only, never recipients, subjects or bodies (as D31).
 * One option, not autoloaded. Counts of removed rules are dropped when the
 * rules are saved. Like D31 the count is a lower bound: two emails skipped at
 * the same moment, or a failed write, can each lose an increment, so the
 * screen says "at least".
 *
 * A rule ID of digits only (about 1 in 280 of the 12-hex-character IDs) is
 * an integer key once stored in a PHP array; it counts like any other (issue
 * #65: such counts were dropped). The option is read and written straight
 * to the database, like the rules themselves (OptionRow), so a cached copy of
 * a row that no longer exists cannot make an update change nothing.
 */
final class PrivacySkipCounter {

	public const OPTION = 'wml_privacy_skipped';

	/**
	 * Connection.
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Creates the counter.
	 *
	 * @param wpdb|null $db Connection; the global one by default.
	 * @throws \LogicException When there is no connection.
	 */
	public function __construct( ?wpdb $db = null ) {
		$global   = $GLOBALS['wpdb'] ?? null;
		$this->db = $db ?? ( $global instanceof wpdb ? $global : throw new \LogicException( 'No database connection.' ) );
	}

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
		$this->store( $counts );
	}

	/**
	 * Counts per rule ID; a digit-only ID is an integer key.
	 *
	 * @return array<array-key, array{count: int, last_gmt: string}>
	 */
	public function counts(): array {
		$value  = ( new OptionRow( $this->db, self::OPTION ) )->get();
		$counts = array();
		foreach ( is_array( $value ) ? $value : array() as $rule => $entry ) {
			if ( is_array( $entry ) && is_int( $entry['count'] ?? null ) && is_string( $entry['last_gmt'] ?? null ) ) {
				$counts[ (string) $rule ] = array(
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
		$this->store( array_intersect_key( $this->counts(), array_flip( $rules ) ) );
	}

	/**
	 * Writes the counts and drops any cached copy of the option.
	 *
	 * @param array<array-key, array{count: int, last_gmt: string}> $counts Counts per rule ID.
	 */
	private function store( array $counts ): void {
		( new OptionRow( $this->db, self::OPTION ) )->put( $counts );
		wp_cache_delete( self::OPTION, 'options' );
	}
}

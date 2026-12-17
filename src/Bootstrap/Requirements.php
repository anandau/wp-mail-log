<?php
/**
 * Platform requirement checks for the rebuilt plugin.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Bootstrap;

/**
 * Compares running PHP and WordPress versions with the supported floors.
 *
 * Pure value logic: callers pass the versions in, so the check can run before
 * any other plugin code is loaded and can be unit tested without WordPress.
 */
final class Requirements {

	public const MIN_PHP       = '8.1';
	public const MIN_WORDPRESS = '6.9';

	/**
	 * Creates a requirements check.
	 *
	 * @param string $min_php       Minimum supported PHP version.
	 * @param string $min_wordpress Minimum supported WordPress version.
	 */
	public function __construct(
		private readonly string $min_php = self::MIN_PHP,
		private readonly string $min_wordpress = self::MIN_WORDPRESS,
	) {}

	/**
	 * Returns the requirements the given environment does not meet.
	 *
	 * WordPress pre-releases of the minimum version (for example 6.9-RC1) are
	 * treated as below the floor, matching version_compare() semantics.
	 *
	 * @param string $php_version       Running PHP version, normally PHP_VERSION.
	 * @param string $wordpress_version Running WordPress version, normally $wp_version.
	 * @return array<'php'|'wp', array{required: string, actual: string}>
	 */
	public function unmet( string $php_version, string $wordpress_version ): array {
		$unmet = array();

		if ( ! self::is_at_least( $php_version, $this->min_php ) ) {
			$unmet['php'] = array(
				'required' => $this->min_php,
				'actual'   => $php_version,
			);
		}

		if ( ! self::is_at_least( $wordpress_version, $this->min_wordpress ) ) {
			$unmet['wp'] = array(
				'required' => $this->min_wordpress,
				'actual'   => $wordpress_version,
			);
		}

		return $unmet;
	}

	/**
	 * Whether every requirement is met.
	 *
	 * @param string $php_version       Running PHP version.
	 * @param string $wordpress_version Running WordPress version.
	 */
	public function are_met( string $php_version, string $wordpress_version ): bool {
		return array() === $this->unmet( $php_version, $wordpress_version );
	}

	/**
	 * Accepted version formats: 1–4 numeric parts, an optional attached
	 * pre-release (8.5.0RC1) and an optional distribution or pre-release tag
	 * (8.3.1-1ubuntu1, 6.9-RC1, 6.9-beta2-61234-src).
	 */
	private const VERSION_PATTERN = '/^(\d+(?:\.\d+){0,3})((?:(?:alpha|beta|RC|rc|dev)\d*)?(?:[-+~][0-9A-Za-z.+~-]+)?)$/D';

	/**
	 * Compares versions, treating an empty or malformed actual version as unmet.
	 *
	 * PHP's version_compare() ranks versions with different part counts
	 * inconsistently ("6.9" < "6.9.0", "8.5.0RC1" > "8.5"), so the numeric
	 * parts of both versions are padded to the same length first. That keeps
	 * "6.9" equal to a 6.9 floor and every pre-release of the floor below it.
	 *
	 * @param string $actual  Version being checked.
	 * @param string $minimum Minimum version (numeric parts only).
	 */
	private static function is_at_least( string $actual, string $minimum ): bool {
		if ( 1 !== preg_match( self::VERSION_PATTERN, $actual, $parts ) ) {
			return false;
		}

		$actual_numbers  = explode( '.', $parts[1] );
		$minimum_numbers = explode( '.', $minimum );
		$length          = max( count( $actual_numbers ), count( $minimum_numbers ) );

		$actual_padded  = implode( '.', array_pad( $actual_numbers, $length, '0' ) ) . $parts[2];
		$minimum_padded = implode( '.', array_pad( $minimum_numbers, $length, '0' ) );

		return version_compare( $actual_padded, $minimum_padded, '>=' );
	}
}

<?php
/**
 * IDs of stored emails in the wml/v1 API (D37).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Rest\V1;

/**
 * Maps email IDs to v1 IDs above every possible legacy ID, and parses v1 IDs
 * from requests without rounding (D37 A).
 *
 * The legacy `id` column is a signed INT, so it never exceeds 2147483647. A v1
 * ID is `email_id + 2147483648`, valid from 2147483648 to 2^53 − 1 so that it
 * stays an exact integer in JSON and JavaScript. Requests may give a v1 ID as
 * a JSON integer or as a string of 1–16 ASCII digits; anything else, or a value
 * outside the range, names no email. Requires 64-bit PHP integers: callers
 * check {@see self::supported()} first.
 */
final class V1Id {

	/**
	 * Added to an email ID; one more than the largest legacy ID.
	 */
	public const OFFSET = 2147483648;

	/**
	 * Largest v1 ID: 2^53 − 1.
	 */
	public const MAX = 9007199254740991;

	/**
	 * Largest email ID that has a v1 ID.
	 */
	public const MAX_EMAIL_ID = self::MAX - self::OFFSET;

	/**
	 * Whether v1 IDs fit in a PHP integer of the given size in bytes.
	 *
	 * @param int $int_size PHP_INT_SIZE, injectable for tests.
	 */
	public static function supported( int $int_size ): bool {
		return $int_size >= 8;
	}

	/**
	 * The v1 ID of an email, as the decimal string v1 responses carry.
	 *
	 * @param int $email_id Email ID, 1 to MAX_EMAIL_ID.
	 */
	public static function of( int $email_id ): string {
		return (string) ( $email_id + self::OFFSET );
	}

	/**
	 * The email ID a request value names, or null when it names none: wrong
	 * type or form, legacy range (stale pre-upgrade ID), or above the maximum.
	 *
	 * @param mixed $value Request value.
	 */
	public static function email_id( mixed $value ): ?int {
		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,16}$/D', $value ) ) {
			$value = (int) $value;
		}
		if ( ! is_int( $value ) || $value < self::OFFSET || $value > self::MAX ) {
			return null;
		}

		return $value - self::OFFSET;
	}
}

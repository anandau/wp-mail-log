<?php
/**
 * The old-log numbers the upgrade screen shows (D36).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Migration;

use WPVibes\WPMailLog\Application\Logs\LogQuery;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;

/**
 * Counted once and cached for an hour, with the time they were counted:
 * every old row, those from the last 7 and 30 days (`sent_date` compared as
 * site-local text), the oldest readable date, the approximate size, and how
 * many rows were not copied (the D35 identity rule). Recounted on request,
 * when a migration ends, and after the old log is deleted.
 */
final class OldLogOverview {

	public const CACHE = 'wml_old_log_overview';

	/**
	 * Whether the last get() found that the old table does not exist (as
	 * opposed to failing to read it).
	 *
	 * @var bool
	 */
	private bool $absent = false;

	/**
	 * Creates the overview.
	 *
	 * @param LegacyEntryRepository $legacy Old table.
	 * @param EmailRepository       $emails Email table.
	 */
	public function __construct(
		private readonly LegacyEntryRepository $legacy,
		private readonly EmailRepository $emails,
	) {}

	/**
	 * The numbers, or null when the old table is missing or cannot be read.
	 *
	 * @param int  $now   Current Unix time.
	 * @param bool $fresh Whether to recount instead of using the cache.
	 * @return array{as_of_gmt: string, total: int, last_7: int, last_30: int, oldest: string|null, size_bytes: int|null, not_copied: int}|null
	 */
	public function get( int $now, bool $fresh = false ): ?array {
		$presence     = $this->legacy->presence();
		$this->absent = false === $presence;
		if ( true !== $presence ) {
			if ( $this->absent ) {
				$this->forget();
			}

			return null;
		}
		$cached = $fresh ? null : self::cached( get_transient( self::CACHE ) );
		if ( null !== $cached ) {
			return $cached;
		}
		$since_7  = wp_date( 'Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS );
		$since_30 = wp_date( 'Y-m-d H:i:s', $now - 30 * DAY_IN_SECONDS );
		$stats    = false === $since_7 || false === $since_30 ? null : $this->legacy->stats( $since_7, $since_30 );
		if ( null === $stats ) {
			return null;
		}
		$copied     = $this->emails->copied();
		$not_copied = null === $copied ? $stats['total'] : $this->legacy->count_uncopied( LogQuery::from_v2( array() ), $copied > 0 );
		if ( null === $not_copied ) {
			return null;
		}
		$value = array(
			'as_of_gmt'  => gmdate( 'Y-m-d H:i:s', $now ),
			'total'      => $stats['total'],
			'last_7'     => $stats['last_7'],
			'last_30'    => $stats['last_30'],
			'oldest'     => $stats['oldest'],
			'size_bytes' => $this->legacy->size_bytes(),
			'not_copied' => $not_copied,
		);
		set_transient( self::CACHE, $value, HOUR_IN_SECONDS );

		return $value;
	}

	/**
	 * Whether the last get() returned null because there is no old table;
	 * false when it returned null because the old log could not be read.
	 */
	public function absent(): bool {
		return $this->absent;
	}

	/**
	 * Clears the cached numbers.
	 */
	public function forget(): void {
		delete_transient( self::CACHE );
	}

	/**
	 * A cached value when it has every field with the right type, else null.
	 *
	 * @param mixed $stored Transient value.
	 * @return array{as_of_gmt: string, total: int, last_7: int, last_30: int, oldest: string|null, size_bytes: int|null, not_copied: int}|null
	 */
	private static function cached( mixed $stored ): ?array {
		if ( ! is_array( $stored ) || ! is_string( $stored['as_of_gmt'] ?? null ) ) {
			return null;
		}
		foreach ( array( 'total', 'last_7', 'last_30', 'not_copied' ) as $key ) {
			if ( ! is_int( $stored[ $key ] ?? null ) ) {
				return null;
			}
		}
		$oldest = $stored['oldest'] ?? null;
		$size   = $stored['size_bytes'] ?? null;
		if ( ( null !== $oldest && ! is_string( $oldest ) ) || ( null !== $size && ! is_int( $size ) ) ) {
			return null;
		}

		return array(
			'as_of_gmt'  => $stored['as_of_gmt'],
			'total'      => $stored['total'],
			'last_7'     => $stored['last_7'],
			'last_30'    => $stored['last_30'],
			'oldest'     => $oldest,
			'size_bytes' => $size,
			'not_copied' => $stored['not_copied'],
		);
	}
}

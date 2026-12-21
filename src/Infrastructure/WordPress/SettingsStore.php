<?php
/**
 * The plugin's stored settings (Phase 2).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use WPVibes\WPMailLog\Domain\Privacy\PrivacyRules;
use wpdb;

/**
 * One option, `wml_settings`, not autoloaded and created on first save. Each
 * setting's default lives here, so a site that never saves keeps the
 * defaults. Uninstall leaves it in place, as v1.1.6 keeps its data. The
 * v1.1.6 option `wpv_wml_settings` is never read or written.
 *
 * Saves are serialized by a named lock and merge into a fresh database read
 * taken inside it, so the Settings screen's sections, saved independently,
 * never undo each other. Capture reads the privacy rules from the database
 * for every email (current_privacy()), never from a request's cache, and
 * tells an unreadable option from a missing one.
 */
final class SettingsStore {

	public const OPTION = 'wml_settings';

	/**
	 * Retention choices offered on the Settings screen, in days (D52).
	 */
	public const RETENTION_CHOICES = array( 7, 14, 30, 60, 90, 180, 365 );

	/**
	 * Longest custom retention, in days (ten years).
	 */
	public const MAX_RETENTION_DAYS = 3650;

	/**
	 * Seconds a save waits for another save to finish.
	 */
	public const LOCK_WAIT = 5;

	/**
	 * Connection; its options table follows switch_to_blog().
	 *
	 * @var wpdb
	 */
	private wpdb $db;

	/**
	 * Creates the store.
	 *
	 * @param wpdb|null $db        Connection; the global one when null.
	 * @param int       $lock_wait Seconds a save waits for another (tests use 0).
	 *
	 * @throws \LogicException When no connection is given and WordPress has none.
	 */
	public function __construct( ?wpdb $db = null, private readonly int $lock_wait = self::LOCK_WAIT ) {
		$global   = $GLOBALS['wpdb'] ?? null;
		$this->db = $db ?? ( $global instanceof wpdb ? $global : throw new \LogicException( 'No database connection.' ) );
	}

	/**
	 * Days after which emails are deleted automatically; 0 when off (the default, D52 A).
	 */
	public function retention_days(): int {
		return self::retention_in( get_option( self::OPTION, array() ) );
	}

	/**
	 * The retention in a stored settings value; 0 when missing or invalid.
	 *
	 * @param mixed $settings The option's value.
	 */
	public static function retention_in( mixed $settings ): int {
		$days = is_array( $settings ) ? ( $settings['retention_days'] ?? 0 ) : 0;

		return is_int( $days ) && self::valid_retention( $days ) ? $days : 0;
	}

	/**
	 * Stores the retention; other settings are kept.
	 *
	 * @param int $days Days, or 0 to switch it off.
	 * @return bool Whether it was stored; false when invalid, busy or unwritable.
	 */
	public function save_retention( int $days ): bool {
		return self::valid_retention( $days ) && $this->merge( array( 'retention_days' => $days ) );
	}

	/**
	 * The privacy switch and rules (2E, D53) for the Settings screen; content
	 * logged and no rules by default.
	 */
	public function privacy(): PrivacyRules {
		return PrivacyRules::from_settings( get_option( self::OPTION, array() ) );
	}

	/**
	 * The privacy switch and rules as stored now, read from the database past
	 * any cache, for capture. Defaults when the option does not exist; null
	 * when it cannot be read.
	 */
	public function current_privacy(): ?PrivacyRules {
		$row   = new OptionRow( $this->db, self::OPTION );
		$value = $row->get();

		return $row->failed() ? null : PrivacyRules::from_settings( $value );
	}

	/**
	 * Stores the privacy switch and rules; other settings are kept.
	 *
	 * @param PrivacyRules $rules Validated rules.
	 * @return bool Whether they were stored; false when busy or unwritable.
	 */
	public function save_privacy( PrivacyRules $rules ): bool {
		return $this->merge( $rules->to_settings() );
	}

	/**
	 * Whether a retention is allowed: 0 (off) or 1 to MAX_RETENTION_DAYS days.
	 *
	 * @param int $days Days.
	 */
	public static function valid_retention( int $days ): bool {
		return $days >= 0 && $days <= self::MAX_RETENTION_DAYS;
	}

	/**
	 * Merges values into the option under the settings lock: a fresh read,
	 * the merge, one write (not autoloaded), and a check that the write holds.
	 *
	 * @param array<string, mixed> $values Settings to set.
	 * @return bool False when the lock is busy or the option cannot be read or written.
	 */
	private function merge( array $values ): bool {
		$lock = new MigrationLock( $this->db, 'set', $this->lock_wait );
		if ( ! $lock->acquire() ) {
			return false;
		}
		try {
			$row     = new OptionRow( $this->db, self::OPTION );
			$current = $row->get();
			if ( $row->failed() ) {
				return false;
			}
			$settings = array_merge( is_array( $current ) ? $current : array(), $values );
			if ( ! $row->put( $settings ) ) {
				return false;
			}
			$check  = new OptionRow( $this->db, self::OPTION );
			$stored = $check->get();

			return ! $check->failed() && $stored === $settings;
		} finally {
			$lock->release();
		}
	}
}

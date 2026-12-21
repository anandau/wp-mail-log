<?php
/**
 * The plugin's stored settings (Phase 2).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use WPVibes\WPMailLog\Domain\Privacy\PrivacyRules;

/**
 * One option, `wml_settings`, not autoloaded and created on first save. Each
 * setting's default lives here, so a site that never saves keeps the
 * defaults. Uninstall leaves it in place, as v1.1.6 keeps its data. The
 * v1.1.6 option `wpv_wml_settings` is never read or written.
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
	 * @return bool Whether the option now holds that value.
	 */
	public function save_retention( int $days ): bool {
		if ( ! self::valid_retention( $days ) ) {
			return false;
		}
		$this->merge( array( 'retention_days' => $days ) );

		return $this->retention_days() === $days;
	}

	/**
	 * The privacy switch and rules (2E, D53); content logged and no rules by default.
	 */
	public function privacy(): PrivacyRules {
		return PrivacyRules::from_settings( get_option( self::OPTION, array() ) );
	}

	/**
	 * Stores the privacy switch and rules; other settings are kept.
	 *
	 * @param PrivacyRules $rules Validated rules.
	 * @return bool Whether the option now holds them.
	 */
	public function save_privacy( PrivacyRules $rules ): bool {
		$this->merge( $rules->to_settings() );

		return $this->privacy()->to_settings() === $rules->to_settings();
	}

	/**
	 * Merges values into the option, creating it not autoloaded.
	 *
	 * @param array<string, mixed> $values Settings to set.
	 */
	private function merge( array $values ): void {
		$settings = get_option( self::OPTION, null );
		$exists   = is_array( $settings );
		$settings = array_merge( $exists ? $settings : array(), $values );
		if ( $exists ) {
			update_option( self::OPTION, $settings, false );
		} else {
			add_option( self::OPTION, $settings, '', false );
		}
		wp_cache_delete( self::OPTION, 'options' );
	}

	/**
	 * Whether a retention is allowed: 0 (off) or 1 to MAX_RETENTION_DAYS days.
	 *
	 * @param int $days Days.
	 */
	public static function valid_retention( int $days ): bool {
		return $days >= 0 && $days <= self::MAX_RETENTION_DAYS;
	}
}

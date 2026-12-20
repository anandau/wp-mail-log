<?php
/**
 * An option read and written in the database directly.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Deliberately uncached: see the class comment.

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use wpdb;

/**
 * A non-autoloaded option that several requests change (the migration state
 * and its control request, D36). Reads go to the database, never to the
 * object cache, so a runner that has just taken the lock sees what another
 * request wrote. Writes are one statement each, and the cached copy is
 * cleared so get_option() elsewhere does not serve a stale value.
 */
final class OptionRow {

	/**
	 * Creates the option.
	 *
	 * @param wpdb   $db   Connection; its options table follows switch_to_blog().
	 * @param string $name Option name.
	 */
	public function __construct( private readonly wpdb $db, public readonly string $name ) {}

	/**
	 * The stored value, or null when the option is missing or cannot be read.
	 */
	public function get(): mixed {
		$suppress = $this->db->suppress_errors( true );
		try {
			$value = $this->db->get_var( $this->db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->db->options, $this->name ) );
		} finally {
			$this->db->suppress_errors( $suppress );
		}

		return is_string( $value ) ? maybe_unserialize( $value ) : null;
	}

	/**
	 * Stores a value, not autoloaded; true on success.
	 *
	 * @param mixed $value Value.
	 */
	public function put( mixed $value ): bool {
		$suppress = $this->db->suppress_errors( true );
		try {
			$sql    = $this->db->prepare(
				"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'off'",
				$this->db->options,
				$this->name,
				maybe_serialize( $value )
			);
			$result = is_string( $sql ) ? $this->db->query( $sql ) : false;
		} finally {
			$this->db->suppress_errors( $suppress );
			$this->forget();
		}

		return false !== $result;
	}

	/**
	 * Deletes the option.
	 */
	public function delete(): void {
		$suppress = $this->db->suppress_errors( true );
		try {
			$sql = $this->db->prepare( 'DELETE FROM %i WHERE option_name = %s', $this->db->options, $this->name );
			if ( is_string( $sql ) ) {
				$this->db->query( $sql );
			}
		} finally {
			$this->db->suppress_errors( $suppress );
			$this->forget();
		}
	}

	/**
	 * Clears cached copies, so get_option() reads the database again.
	 */
	private function forget(): void {
		wp_cache_delete( $this->name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}

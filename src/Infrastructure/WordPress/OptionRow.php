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
	 * Whether the last get() failed (as opposed to finding no option).
	 *
	 * @var bool
	 */
	private bool $failed = false;

	/**
	 * Creates the option.
	 *
	 * @param wpdb   $db   Connection; its options table follows switch_to_blog().
	 * @param string $name Option name.
	 */
	public function __construct( private readonly wpdb $db, public readonly string $name ) {}

	/**
	 * The stored value, or null when the option is missing or cannot be read
	 * (failed() tells which).
	 */
	public function get(): mixed {
		$sql = $this->db->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $this->db->options, $this->name );
		if ( ! is_string( $sql ) ) {
			$this->failed = true;

			return null;
		}
		$suppress = $this->db->suppress_errors( true );
		try {
			$value        = $this->db->get_var( $sql );
			$this->failed = '' !== $this->db->last_error;
		} finally {
			$this->db->suppress_errors( $suppress );
		}

		return ! $this->failed && is_string( $value ) ? maybe_unserialize( $value ) : null;
	}

	/**
	 * Whether the last get() could not read the option.
	 */
	public function failed(): bool {
		return $this->failed;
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
	 * Deletes the option; true when the statement ran (whether or not a row existed).
	 */
	public function delete(): bool {
		return null !== $this->delete_where( null );
	}

	/**
	 * Deletes the option only if it still holds exactly $value (compared as
	 * bytes), in one statement; true when that row was deleted. False when it holds another
	 * value (a newer write), is missing, or the statement failed.
	 *
	 * @param mixed $value Value read earlier.
	 */
	public function delete_if( mixed $value ): bool {
		return 1 === $this->delete_where( $value );
	}

	/**
	 * Runs the delete; the number of rows deleted, or null on failure.
	 *
	 * @param mixed $value Value the row must hold, or null for any.
	 */
	private function delete_where( mixed $value ): ?int {
		$sql = null === $value
			? $this->db->prepare( 'DELETE FROM %i WHERE option_name = %s', $this->db->options, $this->name )
			: $this->db->prepare( 'DELETE FROM %i WHERE option_name = %s AND CAST(option_value AS BINARY) = CAST(%s AS BINARY)', $this->db->options, $this->name, maybe_serialize( $value ) );
		if ( ! is_string( $sql ) ) {
			return null;
		}
		$suppress = $this->db->suppress_errors( true );
		try {
			$result = $this->db->query( $sql );
		} finally {
			$this->db->suppress_errors( $suppress );
			$this->forget();
		}

		return false === $result ? null : (int) $result;
	}

	/**
	 * Clears cached copies, so get_option() reads the database again.
	 */
	private function forget(): void {
		wp_cache_delete( $this->name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}

<?php
/**
 * One migration step at a time per site (D36); also one test email
 * reservation at a time per administrator (Phase 2, 2B).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Named locks are not cacheable.

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use wpdb;

/**
 * A MySQL named lock (`GET_LOCK`) for the current site; by default never waited for.
 *
 * Lock names are server-wide, so the name covers the database and the table
 * prefix: two sites, or two installs on one server, never share it. MySQL
 * releases the lock when the connection ends, so a runner that dies never
 * leaves it held.
 */
final class MigrationLock {

	/**
	 * Creates the lock.
	 *
	 * @param wpdb   $db    Connection; its prefix follows switch_to_blog().
	 * @param string $scope What the lock guards: `mig` for the migration, or
	 *                      `tst` plus a user ID for that user's test emails,
	 *                      `ret` for the automatic clean-up, `set` for
	 *                      settings saves. Letters and digits, at most 16.
	 * @param int    $wait  Seconds to wait for another holder; 0 never waits.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly string $scope = 'mig',
		private readonly int $wait = 0
	) {}

	/**
	 * Whether the last acquire() failed for a reason other than another
	 * holder (a query error), so no runner is known to hold the lock.
	 *
	 * @var bool
	 */
	private bool $failed = false;

	/**
	 * Takes the lock if it is free; true when this connection now holds it.
	 * False when another connection holds it, or when the lock queries fail
	 * (then failed() is true).
	 */
	public function acquire(): bool {
		$this->failed = true;
		$name         = $this->name();
		if ( null === $name ) {
			return false;
		}
		$got = $this->quietly( fn() => $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, %d)', $name, max( 0, $this->wait ) ) ) );
		$got = is_scalar( $got ) ? (string) $got : null;
		// GET_LOCK returns 1 when taken, 0 when another connection holds it, NULL on an error.
		$this->failed = '1' !== $got && '0' !== $got;

		return '1' === $got;
	}

	/**
	 * Whether the last acquire() failed on a query error.
	 */
	public function failed(): bool {
		return $this->failed;
	}

	/**
	 * Releases the lock.
	 */
	public function release(): void {
		$name = $this->name();
		if ( null !== $name ) {
			$this->quietly( fn() => $this->db->get_var( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ) );
		}
	}

	/**
	 * Lock name (at most 53 characters; MySQL allows 64), or null when the
	 * database name cannot be read. The migration's is `wml_mig_` and a hash.
	 */
	public function name(): ?string {
		$database = $this->quietly( fn() => $this->db->get_var( 'SELECT DATABASE()' ) );
		$scope    = substr( (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $this->scope ) ), 0, 16 );

		return is_string( $database ) && '' !== $scope ? 'wml_' . $scope . '_' . md5( $database . '|' . $this->db->prefix ) : null;
	}

	/**
	 * Runs a query with database errors suppressed.
	 *
	 * @param callable(): mixed $query Query.
	 */
	private function quietly( callable $query ): mixed {
		$suppress = $this->db->suppress_errors( true );
		try {
			return $query();
		} finally {
			$this->db->suppress_errors( $suppress );
		}
	}
}

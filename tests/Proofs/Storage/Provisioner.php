<?php
/**
 * Companion table provisioning prototype (Phase 0B-2 proof only).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Data-layer proof against custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Proofs\Storage;

use wpdb;

/**
 * Creates and verifies `{prefix}wml_entry_details` without touching legacy storage.
 *
 * Rules proven by tests/Integration/Proofs/ProvisionerTest.php:
 * - One provisioner per site at a time, using a MySQL advisory lock. The lock
 *   is released when the connection ends, so a crashed request cannot hold it.
 * - The version option is written only after the real structure is verified,
 *   and readiness re-verifies the structure instead of trusting the option.
 * - An existing table with a different structure is reported, never altered.
 * - Failures are recorded with a bounded retry delay and never throw, so the
 *   mail path can keep using legacy storage.
 */
final class Provisioner {

	public const VERSION_OPTION = 'wml_details_schema_version';
	public const RETRY_OPTION   = 'wml_details_provision_retry';

	private const MAX_BACKOFF = 3600;

	/**
	 * Verified readiness per table for the current request.
	 *
	 * @var array<string, bool>
	 */
	private array $verified = array();

	/**
	 * Creates a provisioner.
	 *
	 * @param wpdb          $db    Connection used for DDL and verification (injectable for permission tests).
	 * @param callable|null $fault Test-only fault injection, called with a step name; may throw.
	 */
	public function __construct(
		private readonly wpdb $db,
		private $fault = null,
	) {}

	/**
	 * Full companion table name for the connection's current site prefix.
	 */
	public function table(): string {
		return $this->db->prefix . CompanionSchema::TABLE_SUFFIX;
	}

	/**
	 * Creates or verifies the companion table. Never throws.
	 *
	 * @param int $now Current Unix time (injectable for backoff tests).
	 */
	public function provision( int $now ): ProvisionResult {
		// A connection without a site prefix (e.g. a fresh wpdb on multisite before
		// set_blog_id()) would create an unprefixed, cross-site table.
		if ( '' === $this->db->prefix ) {
			return new ProvisionResult( ProvisionResult::FAILED, 'missing_prefix' );
		}

		$retry = $this->retry_state();
		if ( $retry['after'] > $now ) {
			return new ProvisionResult( ProvisionResult::DEFERRED, 'retry_backoff' );
		}

		$lock = $this->lock_name();
		// The lock name is generated hex (see lock_name()), so it is safe as a literal and
		// needs no prepare(), which would fail noisily on a connection that has gone away.
		if ( '1' !== (string) $this->db->get_var( "SELECT GET_LOCK('{$lock}', 0)" ) ) {
			return new ProvisionResult( ProvisionResult::BUSY, 'lock_held' );
		}

		try {
			$result = $this->provision_locked();
		} catch ( \Throwable $e ) {
			$result = new ProvisionResult( ProvisionResult::FAILED, 'interrupted' );
		} finally {
			$this->db->query( "SELECT RELEASE_LOCK('{$lock}')" );
		}

		if ( $result->is_ready() ) {
			delete_option( self::RETRY_OPTION );
		} elseif ( ProvisionResult::FAILED === $result->state || ProvisionResult::SCHEMA_MISMATCH === $result->state ) {
			$this->record_failure( $now, $retry['failures'] + 1, $result->reason );
		}

		return $result;
	}

	/**
	 * Whether the companion table exists with the expected structure and a
	 * recorded version. Verified once per request; never trusts the option alone.
	 */
	public function is_ready(): bool {
		if ( '' === $this->db->prefix ) {
			return false;
		}

		$table = $this->table();
		if ( isset( $this->verified[ $table ] ) ) {
			return $this->verified[ $table ];
		}

		$ready = CompanionSchema::VERSION === get_option( self::VERSION_OPTION )
			&& $this->table_exists()
			&& '' === $this->structure_problem();

		$this->verified[ $table ] = $ready;

		return $ready;
	}

	/**
	 * Forgets cached readiness (for tests that change the schema mid-request).
	 */
	public function forget(): void {
		$this->verified = array();
	}

	/**
	 * Describes how the actual table differs from CompanionSchema, or '' when it matches.
	 */
	public function structure_problem(): string {
		$engine = $this->db->get_var(
			$this->db->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$this->table()
			)
		);
		if ( CompanionSchema::ENGINE !== $engine ) {
			return 'engine';
		}

		$columns = $this->db->get_results(
			$this->db->prepare(
				'SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$this->table()
			),
			ARRAY_A
		);
		$actual  = array();
		$extras  = array();
		foreach ( (array) $columns as $column ) {
			$name            = Row::str( $column, 'name' );
			$actual[ $name ] = array(
				// MySQL 5.7 reports display widths ("int(11)"); compare without them.
				'type'     => (string) preg_replace( '/^(tinyint|smallint|mediumint|int|bigint)\(\d+\)/', '$1', strtolower( Row::str( $column, 'type' ) ) ),
				'nullable' => 'YES' === Row::str( $column, 'nullable' ),
			);
			$extra           = strtolower( Row::str( $column, 'extra' ) );
			if ( '' !== $extra ) {
				$extras[ $name ] = $extra;
			}
		}
		ksort( $actual );
		$expected = CompanionSchema::COLUMNS;
		ksort( $expected );
		ksort( $extras );
		$expected_extras = CompanionSchema::EXTRA;
		ksort( $expected_extras );
		if ( $actual !== $expected || $extras !== $expected_extras ) {
			return 'columns';
		}

		$rows    = $this->db->get_results(
			$this->db->prepare(
				'SELECT INDEX_NAME AS name, COLUMN_NAME AS col, NON_UNIQUE AS non_unique, SUB_PART AS sub_part FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY INDEX_NAME, SEQ_IN_INDEX',
				$this->table()
			),
			ARRAY_A
		);
		$indexes = array();
		foreach ( (array) $rows as $row ) {
			if ( null !== Row::nullable_str( $row, 'sub_part' ) ) {
				return 'indexes'; // Prefix indexes cannot enforce uniqueness of the full value.
			}
			$name = Row::str( $row, 'name' );
			if ( ! isset( $indexes[ $name ] ) ) {
				$indexes[ $name ] = array(
					'unique'  => 0 === Row::int( $row, 'non_unique' ),
					'columns' => array(),
				);
			}
			$indexes[ $name ]['columns'][] = Row::str( $row, 'col' );
		}
		ksort( $indexes );
		$expected_indexes = CompanionSchema::INDEXES;
		ksort( $expected_indexes );

		return $indexes === $expected_indexes ? '' : 'indexes';
	}

	/**
	 * Provisioning steps, run while holding the lock.
	 */
	private function provision_locked(): ProvisionResult {
		if ( ! $this->table_exists() ) {
			$this->step( 'before_create' );

			$suppress = $this->db->suppress_errors( true );
			$created  = $this->db->query( CompanionSchema::create_sql( $this->table(), $this->db->get_charset_collate() ) );
			$this->db->suppress_errors( $suppress );

			if ( false === $created ) {
				return new ProvisionResult( ProvisionResult::FAILED, $this->classify_error() );
			}
			$this->step( 'after_create' );
		}

		$problem = $this->structure_problem();
		if ( '' !== $problem ) {
			return new ProvisionResult( ProvisionResult::SCHEMA_MISMATCH, $problem );
		}

		$this->step( 'before_version' );
		update_option( self::VERSION_OPTION, CompanionSchema::VERSION, false );
		$this->forget();

		// Confirm the stored value through the same Options API (and connection) that
		// wrote it, bypassing the object cache so a refused or failed write is seen.
		wp_cache_delete( self::VERSION_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( CompanionSchema::VERSION !== get_option( self::VERSION_OPTION ) ) {
			return new ProvisionResult( ProvisionResult::FAILED, 'version_not_recorded' );
		}

		return new ProvisionResult( ProvisionResult::READY );
	}

	/**
	 * Whether the companion table exists.
	 */
	private function table_exists(): bool {
		return null !== $this->db->get_var(
			$this->db->prepare(
				'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$this->table()
			)
		);
	}

	/**
	 * Maps the last database error to a safe reason code.
	 */
	private function classify_error(): string {
		// MySQL error 1142/1044 text: "CREATE command denied to user ..." / "Access denied for user ...".
		return 1 === preg_match( '/command denied|access denied/i', $this->db->last_error ) ? 'create_denied' : 'create_failed';
	}

	/**
	 * Current failure count and next allowed attempt.
	 *
	 * @return array{failures: int, after: int}
	 */
	private function retry_state(): array {
		$state = get_option( self::RETRY_OPTION );

		return array(
			'failures' => is_array( $state ) && isset( $state['failures'] ) && is_int( $state['failures'] ) ? $state['failures'] : 0,
			'after'    => is_array( $state ) && isset( $state['after'] ) && is_int( $state['after'] ) ? $state['after'] : 0,
		);
	}

	/**
	 * Records a failure with exponential backoff (60 s doubling, capped at 1 hour).
	 *
	 * @param int    $now      Current Unix time.
	 * @param int    $failures Consecutive failures including this one.
	 * @param string $reason   Reason code.
	 */
	private function record_failure( int $now, int $failures, string $reason ): void {
		$delay = (int) min( self::MAX_BACKOFF, 60 * ( 2 ** min( $failures - 1, 6 ) ) );
		update_option(
			self::RETRY_OPTION,
			array(
				'failures' => $failures,
				'after'    => $now + $delay,
				'reason'   => $reason,
			),
			false
		);
	}

	/**
	 * Advisory lock name, unique per database and site prefix (max 64 chars).
	 */
	private function lock_name(): string {
		return 'wml_details_' . substr( hash( 'sha256', (string) $this->db->get_var( 'SELECT DATABASE()' ) . '|' . $this->db->prefix ), 0, 40 );
	}

	/**
	 * Runs the fault-injection callback, if any.
	 *
	 * @param string $step Step name.
	 */
	private function step( string $step ): void {
		if ( null !== $this->fault ) {
			( $this->fault )( $step );
		}
	}
}

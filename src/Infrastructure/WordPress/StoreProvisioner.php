<?php
/**
 * Creates and verifies the store tables (D33).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use Throwable;
use wpdb;
use WPVibes\WPMailLog\Domain\Storage\ProvisionResult;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Domain\Storage\TableDefinition;

/**
 * Port of the Phase 0B-2 provisioner (tests/Proofs/Storage/Provisioner.php)
 * to the approved tables:
 * - one provisioner per site at a time, using a MySQL advisory lock that the
 *   server releases when the connection ends;
 * - CREATE TABLE IF NOT EXISTS only, never dbDelta or ALTER;
 * - the version option is written only after every table's real structure is
 *   verified, and readiness re-verifies instead of trusting the option;
 * - an existing table with a different structure is reported, never altered;
 * - failures back off from 60 s, doubling to 1 hour, and never throw;
 * - the legacy table, wml_db_version and wpv_wml_settings are never written.
 */
final class StoreProvisioner {

	/**
	 * Store version option. Autoloaded, so the per-request update check costs no query (D33 A).
	 */
	public const VERSION_OPTION = 'wml_store_db_version';

	/**
	 * Failure count and next allowed attempt (not autoloaded).
	 */
	public const RETRY_OPTION = 'wml_store_provision_retry';

	private const MAX_BACKOFF = 3600;

	/**
	 * Readiness verified in this request, per site prefix.
	 *
	 * @var array<string, bool>
	 */
	private array $verified = array();

	/**
	 * Creates a provisioner.
	 *
	 * @param wpdb                          $db    Connection used for DDL and verification.
	 * @param (callable(string): void)|null $fault Test-only fault injection, called with a step name; may throw.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly mixed $fault = null,
	) {}

	/**
	 * Full table name for the connection's current site prefix.
	 *
	 * @param TableDefinition $definition Table.
	 */
	public function table( TableDefinition $definition ): string {
		return $this->db->prefix . $definition->suffix;
	}

	/**
	 * Whether the stored version says the store is current. Reads the autoloaded
	 * option only; use is_ready() before writing.
	 */
	public function is_recorded(): bool {
		return StoreSchema::VERSION === get_option( self::VERSION_OPTION );
	}

	/**
	 * Creates or verifies every store table. Never throws.
	 *
	 * @param int $now Current Unix time (injectable for backoff tests).
	 */
	public function provision( int $now ): ProvisionResult {
		if ( '' === $this->db->prefix ) {
			return new ProvisionResult( ProvisionResult::FAILED, 'missing_prefix' );
		}

		$retry = $this->retry_state();
		if ( $retry['after'] > $now ) {
			return new ProvisionResult( ProvisionResult::DEFERRED, 'retry_backoff' );
		}

		$lock = $this->lock_name();
		// The lock name is generated hex, safe as a literal without prepare().
		if ( '1' !== (string) $this->db->get_var( "SELECT GET_LOCK('{$lock}', 0)" ) ) {
			return new ProvisionResult( ProvisionResult::BUSY, 'lock_held' );
		}

		try {
			$result = $this->provision_locked();
		} catch ( Throwable $e ) {
			unset( $e );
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
	 * Whether every table exists with the approved structure and the version is
	 * recorded. Verified once per request and site; never trusts the option alone.
	 */
	public function is_ready(): bool {
		if ( '' === $this->db->prefix ) {
			return false;
		}
		if ( isset( $this->verified[ $this->db->prefix ] ) ) {
			return $this->verified[ $this->db->prefix ];
		}

		$ready = $this->is_recorded();
		foreach ( StoreSchema::all() as $definition ) {
			$ready = $ready && $this->table_exists( $definition ) && '' === $this->structure_problem( $definition );
		}

		$this->verified[ $this->db->prefix ] = $ready;

		return $ready;
	}

	/**
	 * Forgets cached readiness (after provisioning, or in tests).
	 */
	public function forget(): void {
		$this->verified = array();
	}

	/**
	 * Describes how a table differs from its definition, or '' when it matches.
	 *
	 * @param TableDefinition $definition Table.
	 */
	public function structure_problem( TableDefinition $definition ): string {
		$table  = $this->table( $definition );
		$engine = $this->db->get_var(
			$this->db->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table )
		);
		if ( StoreSchema::ENGINE !== $engine ) {
			return 'engine';
		}

		$columns = $this->db->get_results(
			$this->db->prepare(
				'SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$table
			),
			ARRAY_A
		);
		$actual  = array();
		$extras  = array();
		foreach ( (array) $columns as $column ) {
			if ( ! is_array( $column ) ) {
				continue;
			}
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
		$expected = $definition->columns;
		$extra_ok = $definition->extra;
		ksort( $actual );
		ksort( $expected );
		ksort( $extras );
		ksort( $extra_ok );
		if ( $actual !== $expected || $extras !== $extra_ok ) {
			return 'columns';
		}

		$rows    = $this->db->get_results(
			$this->db->prepare(
				'SELECT INDEX_NAME AS name, COLUMN_NAME AS col, NON_UNIQUE AS non_unique, SUB_PART AS sub_part FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s ORDER BY INDEX_NAME, SEQ_IN_INDEX',
				$table
			),
			ARRAY_A
		);
		$indexes = array();
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( null !== Row::nullable_str( $row, 'sub_part' ) ) {
				return 'indexes'; // A prefix index cannot enforce uniqueness of the full value.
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
		$expected_indexes = $definition->indexes;
		ksort( $indexes );
		ksort( $expected_indexes );

		return $indexes === $expected_indexes ? '' : 'indexes';
	}

	/**
	 * Provisioning steps, run while holding the lock.
	 */
	private function provision_locked(): ProvisionResult {
		foreach ( StoreSchema::all() as $definition ) {
			if ( $this->table_exists( $definition ) ) {
				continue;
			}
			$this->step( 'before_create_' . $definition->suffix );

			$start    = StoreSchema::EMAILS === $definition->suffix ? $this->email_id_start() : 1;
			$suppress = $this->db->suppress_errors( true );
			try {
				$created = $this->db->query( $definition->create_sql( $this->table( $definition ), $this->db->get_charset_collate(), $start ) );
			} finally {
				$this->db->suppress_errors( $suppress ); // Restored on every exit, including a throwing query filter.
			}

			if ( false === $created ) {
				return new ProvisionResult( ProvisionResult::FAILED, $this->classify_error() );
			}
			$this->step( 'after_create_' . $definition->suffix );
		}

		foreach ( StoreSchema::all() as $definition ) {
			$problem = $this->structure_problem( $definition );
			if ( '' !== $problem ) {
				return new ProvisionResult( ProvisionResult::SCHEMA_MISMATCH, $definition->suffix . ':' . $problem );
			}
		}

		$this->step( 'before_version' );
		update_option( self::VERSION_OPTION, StoreSchema::VERSION, true );
		$this->forget();

		// Confirm through the same Options API, bypassing the object cache, so a refused write is seen.
		wp_cache_delete( self::VERSION_OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( ! $this->is_recorded() ) {
			return new ProvisionResult( ProvisionResult::FAILED, 'version_not_recorded' );
		}

		return new ProvisionResult( ProvisionResult::READY );
	}

	/**
	 * First email_id (docs/PHASE_1C_STORAGE.md, D37): 1 without the old table,
	 * otherwise one more than the larger of the old table's highest id and its
	 * AUTO_INCREMENT value. Cosmetic only: v1 safety relies on the ID offset.
	 *
	 * The counter is read from SHOW CREATE TABLE, which reports the live value;
	 * information_schema may return a cached one on MySQL 8. Read-only.
	 */
	private function email_id_start(): int {
		$legacy = $this->db->prefix . 'wml_entries';
		$exists = $this->db->get_var(
			$this->db->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $legacy )
		);
		if ( null === $exists ) {
			return 1;
		}
		$max     = $this->db->get_var( $this->db->prepare( 'SELECT MAX(id) FROM %i', $legacy ) );
		$create  = $this->db->get_row( $this->db->prepare( 'SHOW CREATE TABLE %i', $legacy ), ARRAY_N );
		$ddl     = is_array( $create ) && isset( $create[1] ) && is_string( $create[1] ) ? $create[1] : '';
		$counter = 1 === preg_match( '/ AUTO_INCREMENT=(\d+)/', $ddl, $m ) ? (int) $m[1] : 0;

		return max( is_numeric( $max ) ? (int) $max : 0, $counter ) + 1;
	}

	/**
	 * Whether a table exists.
	 *
	 * @param TableDefinition $definition Table.
	 */
	private function table_exists( TableDefinition $definition ): bool {
		return null !== $this->db->get_var(
			$this->db->prepare(
				'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$this->table( $definition )
			)
		);
	}

	/**
	 * Maps the last database error to a safe reason code.
	 */
	private function classify_error(): string {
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
	 * Advisory lock name, unique per database and site prefix (max 64 characters).
	 */
	private function lock_name(): string {
		return 'wml_store_' . substr( hash( 'sha256', (string) $this->db->get_var( 'SELECT DATABASE()' ) . '|' . $this->db->prefix ), 0, 40 );
	}

	/**
	 * Runs the fault-injection callback, if any.
	 *
	 * @param string $step Step name.
	 */
	private function step( string $step ): void {
		if ( is_callable( $this->fault ) ) {
			( $this->fault )( $step );
		}
	}
}

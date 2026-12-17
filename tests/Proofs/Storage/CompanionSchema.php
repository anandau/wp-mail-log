<?php
/**
 * Candidate companion table definition (Phase 0B-2 proof only).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Data-layer proof against custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Proofs\Storage;

/**
 * Candidate DDL and expected structure for `{prefix}wml_entry_details`.
 *
 * Test-only prototype for ADR-0002. Nothing in the plugin runtime creates this
 * table. Details are keyed by the legacy entry ID plus a full identity key
 * (EntryIdentity), so a reused legacy ID can never inherit another email's
 * details. entry_id is deliberately not unique: stale details of a deleted
 * email may coexist with the new email's details until swept.
 */
final class CompanionSchema {

	public const TABLE_SUFFIX = 'wml_entry_details';

	/**
	 * Candidate schema version; recorded only after the structure is verified.
	 */
	public const VERSION = '0.1-poc';

	/**
	 * Expected columns and their information_schema COLUMN_TYPE / nullability.
	 *
	 * @var array<string, array{type: string, nullable: bool}>
	 */
	public const COLUMNS = array(
		'detail_id'         => array(
			'type'     => 'bigint unsigned',
			'nullable' => false,
		),
		'entry_id'          => array(
			'type'     => 'int',
			'nullable' => false,
		),
		'entry_key'         => array(
			'type'     => 'char(64)',
			'nullable' => false,
		),
		'attempt_uuid'      => array(
			'type'     => 'char(36)',
			'nullable' => false,
		),
		'parent_entry_id'   => array(
			'type'     => 'int',
			'nullable' => true,
		),
		'status'            => array(
			'type'     => 'varchar(20)',
			'nullable' => false,
		),
		'status_reason'     => array(
			'type'     => 'varchar(40)',
			'nullable' => true,
		),
		'source_type'       => array(
			'type'     => 'varchar(20)',
			'nullable' => true,
		),
		'source_slug'       => array(
			'type'     => 'varchar(100)',
			'nullable' => true,
		),
		'source_confidence' => array(
			'type'     => 'varchar(10)',
			'nullable' => true,
		),
		'context'           => array(
			'type'     => 'varchar(10)',
			'nullable' => true,
		),
		'error_code'        => array(
			'type'     => 'varchar(64)',
			'nullable' => true,
		),
		'error_message'     => array(
			'type'     => 'varchar(255)',
			'nullable' => true,
		),
		'captured_gmt'      => array(
			'type'     => 'datetime',
			'nullable' => false,
		),
		'completed_gmt'     => array(
			'type'     => 'datetime',
			'nullable' => true,
		),
		'duration_ms'       => array(
			'type'     => 'int unsigned',
			'nullable' => true,
		),
	);

	/**
	 * Columns whose information_schema EXTRA must match (all others must be empty).
	 *
	 * @var array<string, string>
	 */
	public const EXTRA = array( 'detail_id' => 'auto_increment' );

	/**
	 * Required storage engine.
	 */
	public const ENGINE = 'InnoDB';

	/**
	 * Expected indexes: name => uniqueness and ordered full-length columns.
	 *
	 * @var array<string, array{unique: bool, columns: list<string>}>
	 */
	public const INDEXES = array(
		'PRIMARY'         => array(
			'unique'  => true,
			'columns' => array( 'detail_id' ),
		),
		'attempt_uuid'    => array(
			'unique'  => true,
			'columns' => array( 'attempt_uuid' ),
		),
		'entry_identity'  => array(
			'unique'  => false,
			'columns' => array( 'entry_id', 'entry_key' ),
		),
		'status_captured' => array(
			'unique'  => false,
			'columns' => array( 'status', 'captured_gmt' ),
		),
		'source_captured' => array(
			'unique'  => false,
			'columns' => array( 'source_slug', 'captured_gmt' ),
		),
	);

	/**
	 * CREATE TABLE statement. `IF NOT EXISTS` keeps concurrent creators safe;
	 * the structure is verified separately and never altered automatically.
	 *
	 * @param string $table   Full table name including the site prefix.
	 * @param string $collate Collation clause from $wpdb->get_charset_collate().
	 */
	public static function create_sql( string $table, string $collate ): string {
		return "CREATE TABLE IF NOT EXISTS `{$table}` (
			detail_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			entry_id INT NOT NULL,
			entry_key CHAR(64) NOT NULL,
			attempt_uuid CHAR(36) NOT NULL,
			parent_entry_id INT NULL,
			status VARCHAR(20) NOT NULL,
			status_reason VARCHAR(40) NULL,
			source_type VARCHAR(20) NULL,
			source_slug VARCHAR(100) NULL,
			source_confidence VARCHAR(10) NULL,
			context VARCHAR(10) NULL,
			error_code VARCHAR(64) NULL,
			error_message VARCHAR(255) NULL,
			captured_gmt DATETIME NOT NULL,
			completed_gmt DATETIME NULL,
			duration_ms INT UNSIGNED NULL,
			PRIMARY KEY  (detail_id),
			UNIQUE KEY attempt_uuid (attempt_uuid),
			KEY entry_identity (entry_id, entry_key),
			KEY status_captured (status, captured_gmt),
			KEY source_captured (source_slug, captured_gmt)
		) ENGINE=InnoDB {$collate}";
	}
}

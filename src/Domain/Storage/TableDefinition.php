<?php
/**
 * Approved definition of one store table.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Domain\Storage;

/**
 * Columns, indexes and DDL of a table approved under D20 (docs/PHASE_1C_STORAGE.md).
 *
 * The expected structure is compared with information_schema before the store
 * is marked ready; an existing table that differs is reported, never altered.
 */
final class TableDefinition {

	/**
	 * Creates a definition.
	 *
	 * @param string                                                    $suffix  Table name after the site prefix.
	 * @param array<string, array{type: string, nullable: bool}>        $columns Expected COLUMN_TYPE (without display widths) and nullability.
	 * @param array<string, string>                                     $extra   Columns whose EXTRA must match; all others must be empty.
	 * @param array<string, array{unique: bool, columns: list<string>}> $indexes Expected indexes with ordered full-length columns.
	 * @param string                                                    $body    Column and index clauses of CREATE TABLE.
	 */
	public function __construct(
		public readonly string $suffix,
		public readonly array $columns,
		public readonly array $extra,
		public readonly array $indexes,
		private readonly string $body,
	) {}

	/**
	 * CREATE TABLE statement. `IF NOT EXISTS` keeps concurrent creators safe.
	 *
	 * @param string $table          Full table name including the site prefix.
	 * @param string $collate        Clause from $wpdb->get_charset_collate().
	 * @param int    $auto_increment First AUTO_INCREMENT value (1 for the default).
	 */
	public function create_sql( string $table, string $collate, int $auto_increment = 1 ): string {
		$start = $auto_increment > 1 ? ' AUTO_INCREMENT=' . $auto_increment : '';

		return "CREATE TABLE IF NOT EXISTS `{$table}` ({$this->body}) ENGINE=InnoDB {$collate}{$start}";
	}
}

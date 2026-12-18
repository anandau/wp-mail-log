<?php
/**
 * The v1.1.6 legacy table contract.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Domain\Capture;

/**
 * Column limits and identifiers of `{prefix}wml_entries`, exactly as v1.1.6 creates it.
 */
final class LegacySchema {

	public const TABLE_SUFFIX   = 'wml_entries';
	public const VERSION_OPTION = 'wml_db_version';
	public const VERSION        = '1.1';

	/**
	 * VARCHAR limits in characters.
	 */
	public const TO_EMAIL_CHARS = 100;
	public const SUBJECT_CHARS  = 250;

	/**
	 * TEXT limit in bytes.
	 */
	public const TEXT_BYTES = 65535;

	/**
	 * Columns and types of the table v1.1.6 creates, in order (integer display widths ignored).
	 */
	public const COLUMNS = array(
		'id'               => 'int',
		'to_email'         => 'varchar(100)',
		'subject'          => 'varchar(250)',
		'message'          => 'text',
		'headers'          => 'text',
		'attachments'      => 'varchar(50)',
		'sent_date'        => 'varchar(50)',
		'captured_gmt'     => 'varchar(50)',
		'attachments_file' => 'text',
	);

	/**
	 * DDL used by v1.1.6, for a missing table only. `%1$s` is the table and `%2$s` the collation.
	 */
	public const CREATE_TABLE = 'CREATE TABLE IF NOT EXISTS %1$s (
            `id` int(11) PRIMARY KEY AUTO_INCREMENT NOT NULL,
            `to_email` VARCHAR(100) NOT NULL,
            `subject` VARCHAR(250) NOT NULL,
            `message` TEXT NOT NULL,
            `headers` TEXT NOT NULL,
            `attachments` VARCHAR(50) NOT NULL,
            `sent_date` VARCHAR(50) NOT NULL,
            `captured_gmt` VARCHAR(50) NOT NULL,
			`attachments_file` TEXT
            ) collate %2$s;';
}

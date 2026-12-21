<?php
/**
 * The approved store tables (D32, D34, D38).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Domain\Storage;

/**
 * Exact DDL approved by Anand on 2026-12-19 (docs/PHASE_1C_STORAGE.md).
 */
final class StoreSchema {

	/**
	 * Store version, recorded only after every table is verified.
	 */
	public const VERSION = '2'; // 2: wml_replays (Phase 2, 2F, D56).

	/**
	 * Required storage engine.
	 */
	public const ENGINE = 'InnoDB';

	/**
	 * Email table suffix (D34).
	 */
	public const EMAILS = 'wml_emails';

	/**
	 * Observed-failure table suffix (D32).
	 */
	public const FAILURES = 'wml_mail_failures';

	/**
	 * Resend and forward history (Phase 2, 2F, D56).
	 */
	public const REPLAYS = 'wml_replays';

	/**
	 * Every approved table.
	 *
	 * @return list<TableDefinition>
	 */
	public static function all(): array {
		return array( self::emails(), self::failures(), self::replays() );
	}

	/**
	 * `{prefix}wml_emails` (D34, D38).
	 */
	public static function emails(): TableDefinition {
		return new TableDefinition(
			self::EMAILS,
			array(
				'email_id'          => self::col( 'bigint unsigned' ),
				'attempt_uuid'      => self::col( 'char(36)' ),
				'origin'            => self::col( 'varchar(10)' ),
				'legacy_id'         => self::col( 'int', true ),
				'legacy_key'        => self::col( 'char(64)', true ),
				'created_gmt'       => self::col( 'datetime' ),
				'recipients'        => self::col( 'longtext' ),
				'subject'           => self::col( 'longtext' ),
				'message'           => self::col( 'longtext' ),
				'headers'           => self::col( 'longtext' ),
				'attachments'       => self::col( 'longtext' ),
				'embeds'            => self::col( 'longtext' ),
				'source_type'       => self::col( 'varchar(20)' ),
				'source_slug'       => self::col( 'varchar(100)' ),
				'source_confidence' => self::col( 'varchar(10)' ),
				'context'           => self::col( 'varchar(10)' ),
				'request_id'        => self::col( 'char(32)' ),
				'call_no'           => self::col( 'smallint unsigned' ),
			),
			array( 'email_id' => 'auto_increment' ),
			array(
				'PRIMARY'       => self::index( true, 'email_id' ),
				'attempt_uuid'  => self::index( true, 'attempt_uuid' ),
				'legacy_source' => self::index( true, 'legacy_id', 'legacy_key' ),
				'created_gmt'   => self::index( false, 'created_gmt' ),
				'request_id'    => self::index( false, 'request_id' ),
			),
			'email_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			attempt_uuid CHAR(36) NOT NULL,
			origin VARCHAR(10) NOT NULL,
			legacy_id INT NULL,
			legacy_key CHAR(64) NULL,
			created_gmt DATETIME NOT NULL,
			recipients LONGTEXT NOT NULL,
			subject LONGTEXT NOT NULL,
			message LONGTEXT NOT NULL,
			headers LONGTEXT NOT NULL,
			attachments LONGTEXT NOT NULL,
			embeds LONGTEXT NOT NULL,
			source_type VARCHAR(20) NOT NULL,
			source_slug VARCHAR(100) NOT NULL,
			source_confidence VARCHAR(10) NOT NULL,
			context VARCHAR(10) NOT NULL,
			request_id CHAR(32) NOT NULL,
			call_no SMALLINT UNSIGNED NOT NULL,
			PRIMARY KEY  (email_id),
			UNIQUE KEY attempt_uuid (attempt_uuid),
			UNIQUE KEY legacy_source (legacy_id, legacy_key),
			KEY created_gmt (created_gmt),
			KEY request_id (request_id)'
		);
	}

	/**
	 * `{prefix}wml_mail_failures` (D32, D38).
	 */
	public static function failures(): TableDefinition {
		return new TableDefinition(
			self::FAILURES,
			array(
				'failure_id'   => self::col( 'bigint unsigned' ),
				'failure_code' => self::col( 'varchar(40)' ),
				'failed_gmt'   => self::col( 'datetime' ),
				'request_id'   => self::col( 'char(32)' ),
				'open_call'    => self::col( 'smallint unsigned' ),
			),
			array( 'failure_id' => 'auto_increment' ),
			array(
				'PRIMARY'    => self::index( true, 'failure_id' ),
				'request_id' => self::index( false, 'request_id' ),
			),
			'failure_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			failure_code VARCHAR(40) NOT NULL,
			failed_gmt DATETIME NOT NULL,
			request_id CHAR(32) NOT NULL,
			open_call SMALLINT UNSIGNED NOT NULL,
			PRIMARY KEY  (failure_id),
			KEY request_id (request_id)'
		);
	}

	/**
	 * `{prefix}wml_replays` (Phase 2, 2F, D56 with the approved amendment):
	 * each end is an email's `attempt_uuid`, never its numeric ID.
	 */
	public static function replays(): TableDefinition {
		return new TableDefinition(
			self::REPLAYS,
			array(
				'replay_id'     => self::col( 'bigint unsigned' ),
				'original_uuid' => self::col( 'char(36)' ),
				'new_uuid'      => self::col( 'char(36)', true ),
				'kind'          => self::col( 'varchar(10)' ),
				'user_id'       => self::col( 'bigint unsigned' ),
				'replayed_gmt'  => self::col( 'datetime' ),
			),
			array( 'replay_id' => 'auto_increment' ),
			array(
				'PRIMARY'       => self::index( true, 'replay_id' ),
				'original_uuid' => self::index( false, 'original_uuid' ),
				'new_uuid'      => self::index( false, 'new_uuid' ),
			),
			'replay_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			original_uuid CHAR(36) NOT NULL,
			new_uuid CHAR(36) NULL,
			kind VARCHAR(10) NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL,
			replayed_gmt DATETIME NOT NULL,
			PRIMARY KEY  (replay_id),
			KEY original_uuid (original_uuid),
			KEY new_uuid (new_uuid)'
		);
	}

	/**
	 * Expected column shape.
	 *
	 * @param string $type     COLUMN_TYPE without display width.
	 * @param bool   $nullable Whether NULL is allowed.
	 * @return array{type: string, nullable: bool}
	 */
	private static function col( string $type, bool $nullable = false ): array {
		return array(
			'type'     => $type,
			'nullable' => $nullable,
		);
	}

	/**
	 * Expected index shape.
	 *
	 * @param bool   $unique     Whether the index is unique.
	 * @param string ...$columns Ordered columns.
	 * @return array{unique: bool, columns: list<string>}
	 */
	private static function index( bool $unique, string ...$columns ): array {
		return array(
			'unique'  => $unique,
			'columns' => array_values( $columns ),
		);
	}
}

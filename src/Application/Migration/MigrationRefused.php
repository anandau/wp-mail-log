<?php
/**
 * A migration or delete request that cannot be carried out (D36).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Migration;

use RuntimeException;

/**
 * Carries a stable reason code; the routes turn it into a REST error.
 */
final class MigrationRefused extends RuntimeException {

	public const INVALID_SCOPE     = 'invalid_scope';
	public const OLD_LOG_MISSING   = 'old_log_missing';
	public const MIGRATION_EXISTS  = 'migration_exists';
	public const MIGRATION_RUNNING = 'migration_running';
	public const NO_MIGRATION      = 'no_migration';
	public const INVALID_PREFIX    = 'invalid_prefix';
	public const DROP_FAILED       = 'drop_failed';
	public const CLEANUP_FAILED    = 'cleanup_failed';
	public const DATABASE_ERROR    = 'database_error';

	/**
	 * Creates the refusal.
	 *
	 * @param string $reason One of the reason constants.
	 */
	public function __construct( public readonly string $reason ) { // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- Promotes $reason.
		parent::__construct( $reason );
	}
}

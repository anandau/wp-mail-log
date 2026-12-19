<?php
/**
 * Result of a provisioning attempt.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Domain\Storage;

/**
 * Outcome of StoreProvisioner::provision().
 */
final class ProvisionResult {

	public const READY           = 'ready';
	public const BUSY            = 'busy';
	public const DEFERRED        = 'deferred';
	public const FAILED          = 'failed';
	public const SCHEMA_MISMATCH = 'schema_mismatch';

	/**
	 * Creates a result.
	 *
	 * @param string $state  One of the class constants.
	 * @param string $reason Machine-readable reason; never contains SQL, paths or credentials.
	 */
	public function __construct(
		public readonly string $state,
		public readonly string $reason = '',
	) {}

	/**
	 * Whether the store can be used.
	 */
	public function is_ready(): bool {
		return self::READY === $this->state;
	}
}

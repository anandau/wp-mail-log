<?php
/**
 * Reasons an email is not logged (D31 B).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Domain\Capture;

/**
 * Bounded set of omission reasons. Never carries mail content.
 */
final class Omission {

	public const INSERT_FAILED        = 'insert_failed';
	public const STORAGE_NOT_READY    = 'storage_not_ready';
	public const ENCODING_UNSUPPORTED = 'encoding_unsupported';
	public const CAPTURE_ERROR        = 'capture_error';

	/**
	 * Every reason the primary email store can report (D31 B, D34). Nothing is
	 * skipped for size: the D25 size reasons were removed with the legacy writer.
	 */
	public const STORE = array(
		self::STORAGE_NOT_READY,
		self::ENCODING_UNSUPPORTED,
		self::INSERT_FAILED,
		self::CAPTURE_ERROR,
	);
}

<?php
/**
 * Reasons an attempt is not logged (D25).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Domain\Capture;

/**
 * Bounded set of omission reasons. Never carries mail content.
 */
final class Omission {

	public const RECIPIENTS_TOO_LONG        = 'recipients_too_long';
	public const SUBJECT_TOO_LONG           = 'subject_too_long';
	public const MESSAGE_TOO_LONG           = 'message_too_long';
	public const HEADERS_TOO_LONG           = 'headers_too_long';
	public const UNSUPPORTED_HEADERS        = 'unsupported_headers';
	public const UNSUPPORTED_RECIPIENTS     = 'unsupported_recipients';
	public const ATTACHMENT_OUTSIDE_UPLOADS = 'attachment_outside_uploads';
	public const ATTACHMENTS_TOO_LONG       = 'attachments_too_long';
	public const ATTACHMENT_NAME_OVERRIDE   = 'attachment_name_override';
	public const EMBEDS_UNSUPPORTED         = 'embeds_unsupported';
	public const INSERT_FAILED              = 'insert_failed';
	public const STORAGE_NOT_READY          = 'storage_not_ready';
	public const ENCODING_UNSUPPORTED       = 'encoding_unsupported';
	public const CAPTURE_ERROR              = 'capture_error';

	/**
	 * Every reason, for validation and display.
	 */
	public const ALL = array(
		self::RECIPIENTS_TOO_LONG,
		self::SUBJECT_TOO_LONG,
		self::MESSAGE_TOO_LONG,
		self::HEADERS_TOO_LONG,
		self::UNSUPPORTED_HEADERS,
		self::UNSUPPORTED_RECIPIENTS,
		self::ATTACHMENT_OUTSIDE_UPLOADS,
		self::ATTACHMENTS_TOO_LONG,
		self::ATTACHMENT_NAME_OVERRIDE,
		self::EMBEDS_UNSUPPORTED,
		self::INSERT_FAILED,
		self::STORAGE_NOT_READY,
		self::ENCODING_UNSUPPORTED,
		self::CAPTURE_ERROR,
	);

	/**
	 * Reasons the primary email store can report (D31 B, D34). The size-based
	 * reasons above belong to the checkpoint 1B legacy writer and are removed
	 * with it in checkpoint 1C-2.
	 */
	public const STORE = array(
		self::STORAGE_NOT_READY,
		self::ENCODING_UNSUPPORTED,
		self::INSERT_FAILED,
		self::CAPTURE_ERROR,
	);
}

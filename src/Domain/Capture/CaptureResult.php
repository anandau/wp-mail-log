<?php
/**
 * Outcome of building a legacy row from wp_mail() arguments.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Domain\Capture;

/**
 * Either a faithful legacy row or the reason it cannot be represented (D25).
 */
final class CaptureResult {

	/**
	 * Creates a result.
	 *
	 * @param array<string, string>|null $row    Legacy columns without timestamps, or null.
	 * @param string|null                $reason Omission reason when $row is null.
	 */
	private function __construct(
		public readonly ?array $row,
		public readonly ?string $reason,
	) {}

	/**
	 * A representable attempt.
	 *
	 * @param array<string, string> $row Legacy columns without timestamps.
	 */
	public static function row( array $row ): self {
		return new self( $row, null );
	}

	/**
	 * An attempt the legacy schema cannot represent faithfully.
	 *
	 * @param string $reason One of Omission::ALL.
	 */
	public static function omitted( string $reason ): self {
		return new self( null, $reason );
	}
}

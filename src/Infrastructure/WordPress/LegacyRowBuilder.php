<?php
/**
 * Builds v1.1.6 legacy rows from wp_mail() arguments.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use WPVibes\WPMailLog\Domain\Capture\CaptureResult;
use WPVibes\WPMailLog\Domain\Capture\LegacySchema;
use WPVibes\WPMailLog\Domain\Capture\Omission;

/**
 * Reproduces the v1.1.6 row format byte for byte for every attempt it can
 * represent faithfully, and reports an omission for the rest (D25):
 * over-long values, headers or recipients it cannot serialize, embeds,
 * attachment name overrides, and attachments that are outside the current
 * site's uploads or contain the reference delimiter. It never truncates.
 *
 * Differences from v1.1.6, all from D25: string attachments are expanded the
 * way wp_mail() expands them (v1.1.6 stored none), and array headers are
 * stored joined with CRLF when that is exactly how wp_mail() reads them
 * (v1.1.6 stored an empty string).
 */
final class LegacyRowBuilder {

	/**
	 * Creates a builder.
	 *
	 * @param SiteUploads $uploads Current site's uploads, resolved per call.
	 */
	public function __construct( private readonly SiteUploads $uploads ) {}

	/**
	 * Builds the row for one attempt.
	 *
	 * @param array<mixed> $atts Final wp_mail() arguments.
	 */
	public function build( array $atts ): CaptureResult {
		$to = $this->recipients( $atts['to'] ?? '' );
		if ( null === $to ) {
			return CaptureResult::omitted( Omission::UNSUPPORTED_RECIPIENTS );
		}

		$headers = $this->headers( $atts['headers'] ?? '' );
		if ( null === $headers ) {
			return CaptureResult::omitted( Omission::UNSUPPORTED_HEADERS );
		}

		$embeds = $atts['embeds'] ?? array();
		if ( array() !== $embeds && '' !== $embeds ) {
			return CaptureResult::omitted( Omission::EMBEDS_UNSUPPORTED );
		}

		$files = $this->attachments( $atts['attachments'] ?? array() );
		if ( is_string( $files ) ) {
			return CaptureResult::omitted( $files );
		}

		$row = array(
			'to_email'         => $to,
			'subject'          => sanitize_text_field( self::scalar( $atts['subject'] ?? '' ) ),
			'message'          => MessageFilter::kses( self::scalar( $atts['message'] ?? '' ) ),
			'headers'          => $headers,
			'attachments'      => array() === $files ? 'false' : 'true',
			'attachments_file' => implode( ',', $files ),
		);

		$limits = array(
			array( 'to_email', LegacySchema::TO_EMAIL_CHARS, true, Omission::RECIPIENTS_TOO_LONG ),
			array( 'subject', LegacySchema::SUBJECT_CHARS, true, Omission::SUBJECT_TOO_LONG ),
			array( 'message', LegacySchema::TEXT_BYTES, false, Omission::MESSAGE_TOO_LONG ),
			array( 'headers', LegacySchema::TEXT_BYTES, false, Omission::HEADERS_TOO_LONG ),
			array( 'attachments_file', LegacySchema::TEXT_BYTES, false, Omission::ATTACHMENTS_TOO_LONG ),
		);
		foreach ( $limits as list( $column, $limit, $chars, $reason ) ) {
			$length = $chars ? mb_strlen( $row[ $column ], 'UTF-8' ) : strlen( $row[ $column ] );
			if ( $length > $limit ) {
				return CaptureResult::omitted( $reason );
			}
		}

		return CaptureResult::row( $row );
	}

	/**
	 * Recipients as v1.1.6 stores them: joined, split on commas, each sanitize_email()ed.
	 *
	 * @param mixed $to Recipients argument.
	 */
	private function recipients( mixed $to ): ?string {
		if ( is_array( $to ) ) {
			foreach ( $to as $address ) {
				if ( ! is_scalar( $address ) ) {
					return null;
				}
			}
			$to = implode( ', ', array_map( 'strval', $to ) );
		} elseif ( is_scalar( $to ) ) {
			$to = implode( ', ', explode( ',', (string) $to ) );
		} else {
			return null;
		}

		$addresses = strpos( $to, ',' ) !== false ? explode( ',', $to ) : array( $to );

		return implode( ', ', array_map( 'sanitize_email', $addresses ) );
	}

	/**
	 * Headers as stored text; null when they cannot be serialized faithfully.
	 *
	 * @param mixed $headers Headers argument.
	 */
	private function headers( mixed $headers ): ?string {
		if ( is_string( $headers ) ) {
			return $headers;
		}
		if ( ! is_array( $headers ) ) {
			return null;
		}

		$lines = array();
		foreach ( $headers as $line ) {
			if ( ! is_string( $line ) || strpbrk( $line, "\r\n" ) !== false ) {
				return null;
			}
			$lines[] = $line;
		}

		return implode( "\r\n", $lines );
	}

	/**
	 * Attachment references in the v1.1.6 format ("/2026/01/a.pdf").
	 *
	 * @param mixed $attachments Attachments argument.
	 * @return list<string>|string The references, or an omission reason.
	 */
	private function attachments( mixed $attachments ): array|string {
		if ( is_string( $attachments ) ) {
			$attachments = '' === $attachments ? array() : explode( "\n", str_replace( "\r\n", "\n", $attachments ) );
		}
		if ( ! is_array( $attachments ) ) {
			return Omission::ATTACHMENT_OUTSIDE_UPLOADS;
		}

		$files = array();
		foreach ( $attachments as $name => $path ) {
			if ( is_string( $name ) ) {
				return Omission::ATTACHMENT_NAME_OVERRIDE;
			}
			$reference = is_string( $path ) ? $this->uploads->reference_for( $path ) : null;
			if ( null === $reference ) {
				return Omission::ATTACHMENT_OUTSIDE_UPLOADS;
			}
			$files[] = $reference;
		}

		return $files;
	}

	/**
	 * String form of a scalar argument, '' otherwise.
	 *
	 * @param mixed $value Argument.
	 */
	private static function scalar( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}

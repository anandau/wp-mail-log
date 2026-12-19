<?php
/**
 * Builds a wml_emails row from wp_mail() arguments (D34).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Capture;

use JsonException;

/**
 * Stores the arguments raw, normalized only the way wp_mail() itself reads
 * them (WordPress 6.9 wp-includes/pluggable.php):
 * - `to`: a non-array is split on ",";
 * - `headers`: empty is no headers, a non-array is split on line breaks;
 * - `attachments` and `embeds`: a non-array is split on line breaks; string
 *   keys are the attachment name override or the embed CID.
 *
 * Nothing is sanitized or shortened. Text that is not valid UTF-8 cannot be
 * stored and is reported instead (encoding_unsupported).
 */
final class EmailRecordBuilder {

	/**
	 * JSON flags for stored arrays.
	 */
	private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

	/**
	 * Content columns for one email, or null when its text is not valid UTF-8.
	 *
	 * @param array<mixed> $atts wp_mail() arguments as seen by the wp_mail filter.
	 * @return array{recipients: string, subject: string, message: string, headers: string, attachments: string, embeds: string}|null
	 */
	public function build( array $atts ): ?array {
		$to          = $atts['to'] ?? '';
		$headers     = $atts['headers'] ?? '';
		$attachments = $atts['attachments'] ?? array();
		$embeds      = $atts['embeds'] ?? array();

		$recipients = is_array( $to ) ? array_values( $to ) : explode( ',', self::text( $to ) );
		if ( empty( $headers ) ) {
			$header_lines = array();
		} else {
			$header_lines = is_array( $headers ) ? array_values( $headers ) : self::lines( $headers );
		}

		$files = array();
		foreach ( is_array( $attachments ) ? $attachments : self::lines( $attachments ) as $key => $path ) {
			$files[] = array(
				'path' => $path,
				'name' => is_string( $key ) ? $key : null,
			);
		}
		$inline = array();
		foreach ( is_array( $embeds ) ? $embeds : self::lines( $embeds ) as $key => $path ) {
			$inline[] = array(
				'cid'  => (string) $key,
				'path' => $path,
			);
		}

		$subject = self::text( $atts['subject'] ?? '' );
		$message = self::text( $atts['message'] ?? '' );
		if ( ! self::valid( $subject ) || ! self::valid( $message ) ) {
			return null;
		}

		try {
			return array(
				'recipients'  => self::json( $recipients ),
				'subject'     => $subject,
				'message'     => $message,
				'headers'     => self::json( $header_lines ),
				'attachments' => self::json( $files ),
				'embeds'      => self::json( $inline ),
			);
		} catch ( JsonException $e ) {
			unset( $e );
			return null; // Invalid UTF-8 inside an array value.
		}
	}

	/**
	 * A scalar as text; anything else as its JSON form, so capture never fails on odd types.
	 *
	 * @param mixed $value Argument value.
	 */
	private static function text( mixed $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_scalar( $value ) ) {
			return is_bool( $value ) ? ( $value ? '1' : '' ) : (string) $value;
		}
		try {
			return (string) json_encode( $value, self::JSON ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- JSON_THROW_ON_ERROR is needed; wp_json_encode() re-encodes invalid UTF-8.
		} catch ( JsonException $e ) {
			unset( $e );
			return '';
		}
	}

	/**
	 * Splits a value on line breaks, as wp_mail() does.
	 *
	 * @param mixed $value Argument value.
	 * @return list<string>
	 */
	private static function lines( mixed $value ): array {
		return explode( "\n", str_replace( "\r\n", "\n", self::text( $value ) ) );
	}

	/**
	 * Whether text is valid UTF-8 (wpdb refuses to store anything else).
	 *
	 * @param string $text Text.
	 */
	private static function valid( string $text ): bool {
		return 1 === preg_match( '//u', $text );
	}

	/**
	 * JSON for an array column.
	 *
	 * @param array<mixed> $value Value.
	 * @throws JsonException On invalid UTF-8.
	 */
	private static function json( array $value ): string {
		return json_encode( $value, self::JSON ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- JSON_THROW_ON_ERROR is needed; wp_json_encode() re-encodes invalid UTF-8.
	}
}

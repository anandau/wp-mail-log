<?php
/**
 * Normalized mail fingerprint (Phase 0B-2 proof only).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Proofs\Correlation;

/**
 * Fingerprint that is equal for the `wp_mail` filter arguments and the data
 * core passes to `wp_mail_succeeded` / `wp_mail_failed` for the same call.
 *
 * Core reshapes some fields between those points: `to` becomes an exploded,
 * untrimmed array and `headers` is rebuilt without From/Content-Type/Cc/Bcc.
 * The fingerprint therefore uses recipients (address only, lowercased, sorted),
 * subject, a message hash and attachments, and deliberately excludes headers.
 * It is never stored with personal data; only the hash is kept in memory.
 */
final class MailFingerprint {

	/**
	 * Fingerprint of a `wp_mail` argument or terminal-event data array.
	 *
	 * @param array<mixed> $mail Mail arguments (to, subject, message, attachments).
	 */
	public static function of( array $mail ): string {
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					'to'          => self::recipients( $mail['to'] ?? array() ),
					'subject'     => is_scalar( $mail['subject'] ?? null ) ? (string) $mail['subject'] : '',
					'message'     => hash( 'sha256', is_scalar( $mail['message'] ?? null ) ? (string) $mail['message'] : '' ),
					'attachments' => self::attachments( $mail['attachments'] ?? array() ),
				)
			)
		);
	}

	/**
	 * Normalized recipient addresses.
	 *
	 * @param mixed $to Recipients as passed to or reshaped by wp_mail().
	 * @return list<string>
	 */
	private static function recipients( mixed $to ): array {
		$list = is_array( $to ) ? $to : explode( ',', is_scalar( $to ) ? (string) $to : '' );
		$out  = array();
		foreach ( $list as $recipient ) {
			if ( ! is_scalar( $recipient ) ) {
				continue;
			}
			$recipient = trim( (string) $recipient );
			if ( 1 === preg_match( '/<(.+)>\s*$/', $recipient, $match ) ) {
				$recipient = trim( $match[1] );
			}
			if ( '' !== $recipient ) {
				$out[] = strtolower( $recipient );
			}
		}
		sort( $out );

		return $out;
	}

	/**
	 * Normalized attachment list, matching core's newline split.
	 *
	 * @param mixed $attachments Attachments as passed to or reshaped by wp_mail().
	 * @return list<string>
	 */
	private static function attachments( mixed $attachments ): array {
		$list = is_array( $attachments )
			? $attachments
			: explode( "\n", str_replace( "\r\n", "\n", is_scalar( $attachments ) ? (string) $attachments : '' ) );
		$out  = array();
		foreach ( $list as $attachment ) {
			if ( is_scalar( $attachment ) && '' !== trim( (string) $attachment ) ) {
				$out[] = trim( (string) $attachment );
			}
		}
		sort( $out );

		return $out;
	}
}

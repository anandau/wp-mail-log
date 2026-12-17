<?php
/**
 * Maps wp_mail arguments to a v1.1.6 legacy row (Phase 0B-2 proof only).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Proofs\Correlation;

/**
 * Reproduces the column values classes/capture-mail.php (v1.1.6) writes.
 *
 * Proof that a replacement writer can keep producing rows the downgraded
 * plugin reads identically. LegacyRowParityTest compares this mapper with the
 * real legacy capture for the same input. Known v1.1.6 behaviour kept as is:
 * recipients sanitised and joined with ", ", subject sanitize_text_field,
 * message wp_kses with post tags plus <style>, headers stored as given (only
 * string headers fit the TEXT column), attachments reduced to the part from
 * "/uploads/" onwards.
 */
final class LegacyRowMapper {

	/**
	 * Maps final wp_mail() arguments to legacy column values.
	 *
	 * @param array<mixed> $atts         Final wp_mail() arguments.
	 * @param string       $sent_local   Site-local time (Y-m-d H:i:s).
	 * @param string       $captured_gmt UTC time (Y-m-d H:i:s).
	 * @return array<string, string>
	 */
	public static function map( array $atts, string $sent_local, string $captured_gmt ): array {
		// Same steps as v1.1.6: join with ", ", split on "," again, sanitize each part.
		$to         = $atts['to'] ?? '';
		$joined     = is_array( $to )
			? implode( ', ', array_map( static fn ( mixed $v ): string => is_scalar( $v ) ? (string) $v : '', $to ) )
			: implode( ', ', explode( ',', is_scalar( $to ) ? (string) $to : '' ) );
		$parts      = str_contains( $joined, ',' ) ? explode( ',', $joined ) : array( $joined );
		$recipients = array_map( 'sanitize_email', $parts );

		$attachments = $atts['attachments'] ?? array();
		$files       = array();
		if ( is_array( $attachments ) ) {
			foreach ( $attachments as $file ) {
				$file    = is_scalar( $file ) ? (string) $file : '';
				$files[] = substr( $file, (int) strpos( $file, '/uploads/' ) + strlen( '/uploads/' ) - 1 );
			}
		}

		$headers = $atts['headers'] ?? '';

		return array(
			'to_email'         => implode( ', ', $recipients ),
			'subject'          => sanitize_text_field( is_scalar( $atts['subject'] ?? null ) ? (string) $atts['subject'] : '' ),
			'message'          => wp_kses( is_scalar( $atts['message'] ?? null ) ? (string) $atts['message'] : '', self::allowed_html() ),
			'headers'          => is_scalar( $headers ) ? (string) $headers : '',
			'attachments'      => array() !== $files ? 'true' : 'false',
			'sent_date'        => $sent_local,
			'captured_gmt'     => $captured_gmt,
			'attachments_file' => implode( ',', $files ),
		);
	}

	/**
	 * The v1.1.6 allow-list: post tags plus a bare <style> tag.
	 *
	 * @return array<string, array<mixed>>
	 */
	private static function allowed_html(): array {
		$allowed = array();
		foreach ( wp_kses_allowed_html( 'post' ) as $tag => $attributes ) {
			$allowed[ (string) $tag ] = is_array( $attributes ) ? $attributes : array();
		}
		$allowed['style'] = array();

		return $allowed;
	}
}

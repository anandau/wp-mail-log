<?php
/**
 * A row of the primary email table, decoded.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Logs;

/**
 * Decodes the JSON columns of a `wml_emails` row (D34) and gives the v1 forms
 * of its fields (D37).
 *
 * Captured attachments carry an absolute `path` and an optional `name`; copied
 * old rows carry the v1.1.6 reference as `ref`. A column that does not decode
 * as its documented JSON form marks the email as not intact: it is still
 * listed, with that field empty, but never replayed.
 */
final class StoredEmail {

	/**
	 * Creates the value.
	 *
	 * @param int                                                                 $email_id    Email ID.
	 * @param string                                                              $created_gmt Capture time, `Y-m-d H:i:s` UTC.
	 * @param string[]                                                            $recipients  Recipients as stored.
	 * @param string                                                              $subject     Subject as stored.
	 * @param string                                                              $message     Body as stored.
	 * @param string[]                                                            $headers     Header lines as stored.
	 * @param list<array{path: string|null, ref: string|null, name: string|null}> $attachments Attachments.
	 * @param int                                                                 $embeds      Number of embeds.
	 * @param bool                                                                $intact      Whether every JSON column decoded.
	 * @param string|null                                                         $not_logged  Why the content was not logged (`privacy`), or null.
	 *
	 * @phpstan-param list<string> $recipients
	 * @phpstan-param list<string> $headers
	 */
	private function __construct(
		public readonly int $email_id,
		public readonly string $created_gmt,
		public readonly array $recipients,
		public readonly string $subject,
		public readonly string $message,
		public readonly array $headers,
		public readonly array $attachments,
		public readonly int $embeds,
		public readonly bool $intact,
		public readonly ?string $not_logged = null,
	) {}

	/**
	 * Decodes a row as wpdb returns it.
	 *
	 * @param array<string, mixed> $row Row with email_id, created_gmt, recipients, subject, message, headers, attachments, embeds.
	 */
	public static function from_row( array $row ): self {
		$intact = true;

		$recipients = self::strings( $row['recipients'] ?? null, $intact );
		$headers    = self::strings( $row['headers'] ?? null, $intact );

		$attachments = array();
		foreach ( self::decode( $row['attachments'] ?? null, $intact ) as $item ) {
			$fields = $item instanceof \stdClass ? get_object_vars( $item ) : array();
			$path   = $fields['path'] ?? null;
			$ref    = $fields['ref'] ?? null;
			$name   = $fields['name'] ?? null;
			if ( ( ! is_string( $path ) && ! is_string( $ref ) ) || ( null !== $name && ! is_string( $name ) ) ) {
				$intact = false;
				continue;
			}
			$attachments[] = array(
				'path' => is_string( $path ) ? $path : null,
				'ref'  => is_string( $path ) ? null : $ref,
				'name' => $name,
			);
		}

		return new self(
			self::integer( $row['email_id'] ?? null ),
			self::text( $row['created_gmt'] ?? null ),
			$recipients,
			self::text( $row['subject'] ?? null ),
			self::text( $row['message'] ?? null ),
			$headers,
			$attachments,
			count( self::decode( $row['embeds'] ?? null, $intact ) ),
			$intact,
			self::not_logged( $row['headers'] ?? null )
		);
	}

	/**
	 * The reason in a content-less email's marker (2E, D53), or null. Such an
	 * email is also not intact, so it is never replayed.
	 *
	 * @param mixed $json The `headers` column.
	 */
	private static function not_logged( mixed $json ): ?string {
		$value  = is_string( $json ) && str_starts_with( $json, '{' ) ? json_decode( $json ) : null;
		$reason = $value instanceof \stdClass ? ( $value->wml_not_logged ?? null ) : null;

		return 'privacy' === $reason ? 'privacy' : null;
	}

	/**
	 * Recipients as v1 shows them: each trimmed, joined with ", " (as v1.1.6 stored them).
	 */
	public function to_email(): string {
		return implode( ', ', array_map( 'trim', $this->recipients ) );
	}

	/**
	 * Header lines joined with CRLF, as v1.1.6 stored a header string.
	 */
	public function header_text(): string {
		return implode( "\r\n", $this->headers );
	}

	/**
	 * A JSON list column, or an empty list (marking the row not intact) when it is not one.
	 *
	 * Decoded without converting objects to arrays, so a JSON object (including
	 * `{}` and `{"0": ...}`) is never mistaken for a list. Objects inside the list
	 * stay `stdClass`.
	 *
	 * @param mixed $json   Column value.
	 * @param bool  $intact Cleared when the value is not a JSON list.
	 * @return list<mixed>
	 */
	private static function decode( mixed $json, bool &$intact ): array {
		$value = is_string( $json ) ? json_decode( $json ) : null;
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			$intact = false;

			return array();
		}

		return $value;
	}

	/**
	 * A JSON list of strings.
	 *
	 * @param mixed $json   Column value.
	 * @param bool  $intact Cleared when any element is not a string.
	 * @return list<string>
	 */
	private static function strings( mixed $json, bool &$intact ): array {
		$out = array();
		foreach ( self::decode( $json, $intact ) as $item ) {
			if ( ! is_string( $item ) ) {
				$intact = false;
				continue;
			}
			$out[] = $item;
		}

		return $out;
	}

	/**
	 * String form of a scalar column.
	 *
	 * @param mixed $value Column value.
	 */
	private static function text( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Integer form of a numeric column.
	 *
	 * @param mixed $value Column value.
	 */
	private static function integer( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}

<?php
/**
 * Maps an old log row to a copied email (D34, D36).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Domain\Migration;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The D34 "copied old email" column of every content field:
 * - `recipients`: `to_email` split on `, ` (empty is none);
 * - `subject`, `message`: as stored;
 * - `headers`: the stored string split on line breaks as core splits it (empty is none);
 * - `attachments`: one `{"ref": reference}` per non-empty entry of the
 *   comma-separated `attachments_file`;
 * - `created_gmt`: `captured_gmt` when it reads as `Y-m-d H:i:s`, otherwise
 *   `sent_date` read in the site time zone and converted to UTC.
 *
 * A row with neither date readable is not mapped ({@see self::UNREADABLE_DATE}).
 * A row whose text cannot be stored as JSON (not valid UTF-8) is reported as
 * {@see self::NOT_ENCODABLE}; the migration treats it as a failed insert.
 */
final class LegacyRowMapper {

	public const UNREADABLE_DATE = 'unreadable_date';
	public const NOT_ENCODABLE   = 'not_encodable';

	/**
	 * Creates the mapper.
	 *
	 * @param DateTimeZone $site Site time zone, in which v1.1.6 wrote `sent_date`.
	 */
	public function __construct( private readonly DateTimeZone $site ) {}

	/**
	 * The copied email's content columns, or the reason the row cannot be mapped.
	 *
	 * @param array<mixed> $row Old row as stored, with `legacy_key` computed by MySQL.
	 * @return array{legacy_id: int, legacy_key: string, created_gmt: string, recipients: string, subject: string, message: string, headers: string, attachments: string}|string
	 */
	public function map( array $row ): array|string {
		$created = self::gmt( self::text( $row, 'captured_gmt' ), new DateTimeZone( 'UTC' ) )
			?? self::gmt( self::text( $row, 'sent_date' ), $this->site );
		if ( null === $created ) {
			return self::UNREADABLE_DATE;
		}

		$to          = self::text( $row, 'to_email' );
		$headers     = self::text( $row, 'headers' );
		$attachments = array();
		foreach ( explode( ',', self::text( $row, 'attachments_file' ) ) as $reference ) {
			if ( '' !== $reference ) {
				$attachments[] = array( 'ref' => $reference );
			}
		}

		$recipients = self::json( '' === $to ? array() : explode( ', ', $to ) );
		$lines      = self::json( '' === $headers ? array() : explode( "\n", str_replace( "\r\n", "\n", $headers ) ) );
		$files      = self::json( $attachments );
		$subject    = self::text( $row, 'subject' );
		$message    = self::text( $row, 'message' );
		if ( null === $recipients || null === $lines || null === $files || ! self::utf8( $subject ) || ! self::utf8( $message ) ) {
			return self::NOT_ENCODABLE;
		}

		return array(
			'legacy_id'   => (int) self::text( $row, 'id' ),
			'legacy_key'  => self::text( $row, 'legacy_key' ),
			'created_gmt' => $created,
			'recipients'  => $recipients,
			'subject'     => $subject,
			'message'     => $message,
			'headers'     => $lines,
			'attachments' => $files,
		);
	}

	/**
	 * A `Y-m-d H:i:s` time in the given zone as UTC, or null when it does not
	 * read back exactly (including MySQL's zero date) or is outside the
	 * DATETIME years 1000–9999.
	 *
	 * Validity is checked in UTC, so a local time that falls in a daylight
	 * saving gap is still read, and converted as WordPress converts it.
	 *
	 * @param string       $value Stored text.
	 * @param DateTimeZone $zone  Zone the text is in.
	 */
	public static function gmt( string $value, DateTimeZone $zone ): ?string {
		$utc   = new DateTimeZone( 'UTC' );
		$check = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, $utc );
		if ( false === $check || $check->format( 'Y-m-d H:i:s' ) !== $value ) {
			return null;
		}
		$year = (int) $check->format( 'Y' );
		if ( $year < 1000 || $year > 9999 ) {
			return null;
		}
		$local = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, $zone );

		return false === $local ? null : $local->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Column text ('' for NULL or non-scalar).
	 *
	 * @param array<mixed> $row    Row.
	 * @param string       $column Column.
	 */
	private static function text( array $row, string $column ): string {
		$value = $row[ $column ] ?? '';

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * JSON as capture writes it, or null for text that is not valid UTF-8.
	 *
	 * @param array<mixed> $value Value.
	 */
	private static function json( array $value ): ?string {
		$json = json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Same encoding as capture; wp_json_encode would replace invalid text.

		return false === $json ? null : $json;
	}

	/**
	 * Whether text is valid UTF-8.
	 *
	 * @param string $text Text.
	 */
	private static function utf8( string $text ): bool {
		return 1 === preg_match( '//u', $text );
	}
}

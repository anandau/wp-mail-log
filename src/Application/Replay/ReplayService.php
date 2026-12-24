<?php
/**
 * Resend and forward of a logged email (v1 send_mail, with D27 replay safety).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Replay;

use WP_Error;
use WPVibes\WPMailLog\Application\Logs\StoredEmail;
use WPVibes\WPMailLog\Infrastructure\WordPress\ForwardUploads;
use WPVibes\WPMailLog\Infrastructure\WordPress\SiteUploads;

/**
 * Keeps the v1 request and response contract while enforcing D27:
 * - the confirmed address is validated as typed, before any cleanup;
 * - attachments must belong to the record and resolve to a file in the current site's uploads;
 * - records with any attachment outside the current site's uploads, missing or
 *   unreadable, or with a column that did not decode, are refused;
 * - records with any embed are refused as known-incomplete (D34): core's
 *   `wp_mail_embed_args` can have changed each embed after capture;
 * - stored paths and references are used exactly as stored, never trimmed or rewritten;
 * - a captured attachment name override is kept on resend and forward;
 * - uploads go to a private random temporary file and are always deleted; two
 *   uploads whose sanitized names collide are refused rather than one being dropped;
 * - mail goes only to the confirmed address: header lines that core would read
 *   as To, Cc or Bcc, and lines with control characters, are removed.
 */
final class ReplayService {

	public const NOT_FOUND_FILE   = 'File not found';
	public const TYPE_NOT_ALLOWED = 'File type not allowed';
	public const DUPLICATE_UPLOAD = 'Duplicate file name';
	public const INCOMPLETE       = 'wml_replay_incomplete';

	/**
	 * Moves an uploaded file; move_uploaded_file() by default.
	 *
	 * @var callable(string, string): bool
	 */
	private $mover;

	/**
	 * Creates the service.
	 *
	 * @param SiteUploads                           $uploads   Current site's uploads, resolved per call.
	 * @param (callable(string, string): bool)|null $mover     Upload mover, injectable for tests.
	 * @param ReplayHistory|null                    $history   Records each resend and forward (2F, D56).
	 * @param ForwardUploads|null                   $forwarded Keeps files uploaded with a v2 forward (D64).
	 */
	public function __construct(
		private readonly SiteUploads $uploads,
		?callable $mover = null,
		private readonly ?ReplayHistory $history = null,
		private readonly ?ForwardUploads $forwarded = null,
	) {
		$this->mover = $mover ?? static fn( string $from, string $to ): bool => move_uploaded_file( $from, $to );
	}

	/**
	 * Handles one v1 send_mail request for a found email.
	 *
	 * @param StoredEmail  $record The email the request's ID names.
	 * @param array<mixed> $params Body parameters.
	 * @param array<mixed> $files  File parameters.
	 * @return bool|string|WP_Error The v1 response: the wp_mail() result, a v1 error string, or a WP_Error.
	 */
	public function send( StoredEmail $record, array $params, array $files ): bool|string|WP_Error {
		$type = sanitize_key( self::scalar( $params['type'] ?? 'resend' ) );
		if ( ! in_array( $type, array( 'forward', 'resend' ), true ) ) {
			return new WP_Error( 'invalid_type', __( 'Invalid type.', 'wpv-wml' ), array( 'status' => 400 ) );
		}
		$email = trim( self::scalar( $params['to_email'] ?? '' ), " \t" );
		if ( ! is_email( $email ) || sanitize_email( $email ) !== $email ) {
			return new WP_Error( 'invalid_email', __( 'Invalid recipient email.', 'wpv-wml' ), array( 'status' => 400 ) );
		}

		if ( null !== $record->not_logged ) {
			return new WP_Error( self::INCOMPLETE, __( 'This email cannot be resent or forwarded: its content was not logged because of a privacy rule.', 'wpv-wml' ), array( 'status' => 409 ) );
		}
		if ( ! $record->intact || $record->embeds > 0 ) {
			return new WP_Error( self::INCOMPLETE, __( 'This email cannot be resent or forwarded: its stored copy is incomplete.', 'wpv-wml' ), array( 'status' => 409 ) );
		}

		$stored = $this->stored_files( $record );
		if ( null === $stored ) {
			return self::NOT_FOUND_FILE;
		}

		if ( 'forward' === $type ) {
			$selected = $this->requested_files( $params['includeAttachment'] ?? null, $stored );
			if ( null === $selected ) {
				return self::NOT_FOUND_FILE;
			}
			$headers = $record->header_text();
			$headers = '' === $headers ? 'Content-Type: text/html' : $headers;
		} else {
			$selected = $stored;
			$headers  = sanitize_textarea_field( self::scalar( $params['headers'] ?? '' ) );
		}

		$attachments = array();
		foreach ( $selected as $file ) {
			if ( null === $file['name'] ) {
				$attachments[] = $file['path'];
			} else {
				$attachments[ $file['name'] ] = $file['path'];
			}
		}

		$temporary = array();
		try {
			foreach ( $files as $file ) {
				$moved = $this->receive_upload( $file, $temporary );
				if ( is_string( $moved ) ) {
					return $moved;
				}
				if ( array_key_exists( $moved['name'], $attachments ) ) {
					return self::DUPLICATE_UPLOAD;
				}
				$attachments[ $moved['name'] ] = $moved['path'];
			}

			return $this->with_kept(
				$attachments,
				array(),
				fn( array $attachments ): bool => $this->sent( $record, $type, array( $email ), fn(): bool => wp_mail( $email, $record->subject, $record->message, self::without_routing_headers( $headers ), $attachments ) )
			);
		} finally {
			self::delete_all( $temporary );
		}
	}

	/**
	 * Handles a v2 resend or forward (checkpoint 1E-2), with the D27 rules and
	 * no uploads:
	 * - resend goes only to recipients the administrator confirmed, each of
	 *   which must be one of the record's own stored recipients, exactly as
	 *   stored; every stored attachment is attached again;
	 * - forward goes to one typed address, validated as typed, with only the
	 *   requested attachments, each of which must belong to the record, and
	 *   any files uploaded with it (D64): each is checked against the site's
	 *   allowed types and kept with the log; a name used twice is refused;
	 *   files the log does not name after sending are removed at once;
	 * - both send the stored subject, body and headers, without any header line
	 *   core would read as To, Cc or Bcc, so nobody the administrator did not
	 *   confirm receives the email. Stored headers are not changed otherwise
	 *   (unlike v1 forward, no Content-Type is added).
	 *
	 * @param StoredEmail  $record      The email.
	 * @param string       $type        `resend` or `forward`.
	 * @param string[]     $to          Confirmed recipients (resend) or the one typed address (forward).
	 * @param string[]     $attachments Requested attachment references (forward only).
	 * @param array<mixed> $uploads     Uploaded files, one $_FILES entry each (forward only).
	 * @phpstan-param list<string> $to
	 * @phpstan-param list<string> $attachments
	 * @phpstan-param list<mixed> $uploads
	 * @return bool|WP_Error The wp_mail() result, or why nothing was sent.
	 */
	public function replay( StoredEmail $record, string $type, array $to, array $attachments, array $uploads = array() ): bool|WP_Error {
		if ( array() !== $uploads && ( 'forward' !== $type || null === $this->forwarded ) ) {
			return new WP_Error( 'wml_upload_not_allowed', __( 'Files can only be added when forwarding.', 'wpv-wml' ), array( 'status' => 400 ) );
		}
		if ( count( $uploads ) > ForwardUploads::MAX_FILES ) {
			/* translators: %d: most files. */
			return new WP_Error( 'wml_too_many_files', sprintf( __( 'Add at most %d files.', 'wpv-wml' ), ForwardUploads::MAX_FILES ), array( 'status' => 400 ) );
		}
		if ( null !== $record->not_logged ) {
			return new WP_Error( self::INCOMPLETE, __( 'This email cannot be resent or forwarded: its content was not logged because of a privacy rule.', 'wpv-wml' ), array( 'status' => 409 ) );
		}
		if ( ! $record->intact || $record->embeds > 0 ) {
			return new WP_Error( self::INCOMPLETE, __( 'This email cannot be resent or forwarded: its stored copy is incomplete.', 'wpv-wml' ), array( 'status' => 409 ) );
		}
		$stored = $this->stored_files( $record );
		if ( null === $stored ) {
			return new WP_Error( self::INCOMPLETE, __( 'This email cannot be resent or forwarded: an attachment is missing or outside the uploads folder.', 'wpv-wml' ), array( 'status' => 409 ) );
		}

		if ( 'resend' === $type ) {
			$to = array_values( array_unique( $to ) );
			if ( array() === $to ) {
				return new WP_Error( 'wml_no_recipients', __( 'Confirm at least one recipient.', 'wpv-wml' ), array( 'status' => 400 ) );
			}
			foreach ( $to as $recipient ) {
				if ( ! in_array( $recipient, $record->recipients, true ) ) {
					return new WP_Error( 'wml_unknown_recipient', __( 'Resend can only go to the email’s own recipients. Use forward for another address.', 'wpv-wml' ), array( 'status' => 400 ) );
				}
			}
			$selected = $stored;
		} elseif ( 'forward' === $type ) {
			$email = 1 === count( $to ) ? trim( $to[0], " \t" ) : '';
			if ( ! is_email( $email ) || sanitize_email( $email ) !== $email ) {
				return new WP_Error( 'invalid_email', __( 'Invalid recipient email.', 'wpv-wml' ), array( 'status' => 400 ) );
			}
			$to       = array( $email );
			$selected = array();
			foreach ( array_values( array_unique( $attachments ) ) as $key ) {
				$key     = ltrim( $key, '/' );
				$matches = array_values( array_filter( $stored, static fn( array $file ): bool => $file['key'] === $key ) );
				if ( array() === $matches ) {
					return new WP_Error( 'wml_unknown_attachment', __( 'Only the email’s own attachments can be included.', 'wpv-wml' ), array( 'status' => 400 ) );
				}
				array_push( $selected, ...$matches );
			}
		} else {
			return new WP_Error( 'invalid_type', __( 'Invalid type.', 'wpv-wml' ), array( 'status' => 400 ) );
		}

		$files = array();
		foreach ( $selected as $file ) {
			if ( null === $file['name'] ) {
				$files[] = $file['path'];
			} else {
				$files[ $file['name'] ] = $file['path'];
			}
		}

		return $this->with_kept(
			$files,
			$uploads,
			fn( array $files ): bool => $this->sent( $record, $type, $to, fn(): bool => wp_mail( $to, $record->subject, $record->message, self::without_routing_headers( $record->header_text() ), $files ) )
		);
	}

	/**
	 * Sends with a fresh copy of each kept forward file (D64), so every
	 * folder belongs to one email, and with any files uploaded for a forward;
	 * afterwards each folder the log does not name is removed (the send was
	 * refused, a privacy rule left it out, or its capture failed).
	 *
	 * @param array<int|string, string>                 $files   Attachment paths, by name where named.
	 * @param array<mixed>                              $uploads Uploaded files, one $_FILES entry each.
	 * @param callable(array<int|string, string>): bool $send Sends with the given attachments.
	 * @phpstan-param list<mixed> $uploads
	 */
	private function with_kept( array $files, array $uploads, callable $send ): bool|WP_Error {
		$kept = null === $this->forwarded ? array() : ForwardUploads::tokens_in( $files );
		if ( null === $this->forwarded || ( array() === $kept && array() === $uploads ) ) {
			return $send( $files );
		}
		$after = $this->forwarded->newest();
		if ( null === $after ) {
			return new WP_Error( 'wml_try_again', __( 'The attachments could not be prepared. Try again.', 'wpv-wml' ), array( 'status' => 503 ) );
		}
		$made = array();
		try {
			foreach ( $files as $key => $path ) {
				$copy = $this->forwarded->copy( $path, $after );
				if ( false === $copy ) {
					return new WP_Error( 'wml_try_again', __( 'The attachments could not be prepared. Try again.', 'wpv-wml' ), array( 'status' => 503 ) );
				}
				if ( null !== $copy ) {
					$made[]        = $copy['token'];
					$files[ $key ] = $copy['path'];
				}
			}
			foreach ( $uploads as $upload ) {
				$file = $this->forwarded->keep( $upload, $after );
				if ( 'type' === $file ) {
					return new WP_Error( 'wml_upload_type', __( 'This type of file is not allowed on this site.', 'wpv-wml' ), array( 'status' => 400 ) );
				}
				if ( is_string( $file ) ) {
					return new WP_Error( 'wml_upload_failed', __( 'A file could not be uploaded. Try again.', 'wpv-wml' ), array( 'status' => 400 ) );
				}
				$made[] = $file['token'];
				if ( array_key_exists( $file['name'], $files ) ) {
					return new WP_Error( 'wml_duplicate_file', __( 'Two attachments have the same name. Rename one and try again.', 'wpv-wml' ), array( 'status' => 400 ) );
				}
				$files[ $file['name'] ] = $file['path'];
			}

			return $send( $files );
		} finally {
			$this->forwarded->release( $made ); // Removes what the log did not keep; a check that fails is left to the hourly sweep.
		}
	}

	/**
	 * Calls wp_mail() through $send, recording the resend or forward in the
	 * history when there is one.
	 *
	 * @param StoredEmail $record Original email.
	 * @param string      $type   `resend` or `forward`.
	 * @param string[]    $to     Recipients wp_mail() is called with.
	 * @param callable    $send   Calls wp_mail().
	 *
	 * @phpstan-param list<string> $to
	 * @phpstan-param callable(): bool $send
	 */
	private function sent( StoredEmail $record, string $type, array $to, callable $send ): bool {
		if ( null === $this->history ) {
			return $send();
		}

		return (bool) $this->history->around( $record->email_id, $type, $to, $send );
	}

	/**
	 * The record's attachments in order, each with its reference (without the
	 * leading slash), verified real path and any name override; null when any
	 * attachment cannot be represented as a reference to the current site's
	 * uploads or does not resolve there.
	 *
	 * @param StoredEmail $record Email.
	 * @return list<array{key: string, path: string, name: string|null}>|null
	 */
	private function stored_files( StoredEmail $record ): ?array {
		$out = array();
		foreach ( $record->attachments as $attachment ) {
			$reference = null === $attachment['path'] ? $attachment['ref'] : $this->uploads->reference_for( $attachment['path'] );
			$path      = null === $reference ? null : $this->uploads->resolve( $reference );
			if ( null === $reference || null === $path ) {
				return null;
			}
			$out[] = array(
				'key'  => ltrim( $reference, '/' ),
				'path' => $path,
				'name' => $attachment['name'],
			);
		}

		return $out;
	}

	/**
	 * Requested attachments, which must be among the record's own.
	 *
	 * @param mixed                                                     $requested includeAttachment JSON (keys are references).
	 * @param list<array{key: string, path: string, name: string|null}> $stored    The record's attachments.
	 * @return list<array{key: string, path: string, name: string|null}>|null Null when a requested file does not belong to the record.
	 */
	private function requested_files( mixed $requested, array $stored ): ?array {
		if ( ! is_string( $requested ) || '' === $requested ) {
			return array();
		}
		$keys = json_decode( $requested, true );
		if ( ! is_array( $keys ) ) {
			return array();
		}

		$out = array();
		foreach ( array_keys( $keys ) as $key ) {
			$key     = ltrim( (string) $key, '/' );
			$matches = array_values( array_filter( $stored, static fn( array $file ): bool => $file['key'] === $key ) );
			if ( array() === $matches ) {
				return null;
			}
			array_push( $out, ...$matches );
		}

		return $out;
	}

	/**
	 * Moves one upload to a private temporary file after checking its real type.
	 * The target is added to $temporary before the move, so it is always deleted.
	 *
	 * @param mixed    $file      One $_FILES entry.
	 * @param string[] $temporary Temporary files to delete; extended in place.
	 * @return array{name: string, path: string}|string The file, or a v1 error string.
	 */
	private function receive_upload( mixed $file, array &$temporary ): array|string {
		$error = is_array( $file ) ? ( $file['error'] ?? 1 ) : 1;
		if ( ! is_array( $file ) || ! is_string( $file['name'] ?? null ) || ! is_string( $file['tmp_name'] ?? null ) || ! is_numeric( $error ) || 0 !== (int) $error ) {
			return self::NOT_FOUND_FILE;
		}
		$name  = sanitize_file_name( $file['name'] );
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $name );
		if ( false === $check['ext'] || '' === $name ) {
			return self::TYPE_NOT_ALLOWED;
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$target = wp_tempnam( 'wml-upload' );
		if ( '' === $target ) {
			return self::NOT_FOUND_FILE;
		}
		$temporary[] = $target;
		if ( ! ( $this->mover )( $file['tmp_name'], $target ) ) {
			return self::NOT_FOUND_FILE;
		}

		return array(
			'name' => $name,
			'path' => $target,
		);
	}

	/**
	 * Keeps only header lines that core would not read as a recipient field.
	 *
	 * Splits like wp_mail() (CRLF to LF, then LF) and names fields like it
	 * (trim, text before the first colon, trim, lowercase). Lines containing any
	 * other control character are dropped as malformed.
	 *
	 * @param string $headers Header text.
	 */
	private static function without_routing_headers( string $headers ): string {
		$kept = array();
		foreach ( explode( "\n", str_replace( "\r\n", "\n", $headers ) ) as $line ) {
			if ( 1 === preg_match( '/[\x00-\x08\x0B-\x1F\x7F]/', $line ) ) {
				continue;
			}
			if ( str_contains( $line, ':' ) ) {
				$name = strtolower( trim( explode( ':', trim( $line ), 2 )[0] ) );
				if ( in_array( $name, array( 'to', 'cc', 'bcc' ), true ) ) {
					continue;
				}
			}
			$kept[] = $line;
		}

		return implode( "\r\n", $kept );
	}

	/**
	 * Deletes temporary files.
	 *
	 * @param string[] $paths Paths.
	 */
	private static function delete_all( array $paths ): void {
		foreach ( $paths as $path ) {
			if ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
	}

	/**
	 * String form of a scalar parameter.
	 *
	 * @param mixed $value Parameter.
	 */
	private static function scalar( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : '';
	}
}

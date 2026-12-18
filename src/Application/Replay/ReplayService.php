<?php
/**
 * Resend and forward of a logged email (v1 send_mail, with D27 replay safety).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Replay;

use WP_Error;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\SiteUploads;

/**
 * Keeps the v1 request and response contract while enforcing D27:
 * - the confirmed address is validated as typed, before any cleanup;
 * - attachments must belong to the record and resolve to a file in the current site's uploads;
 * - records whose attachment flag and references disagree, or with any unusable
 *   or ambiguous reference, are refused (D25);
 * - stored references are used exactly as stored, never trimmed or rewritten;
 * - uploads go to a private random temporary file and are always deleted; two
 *   uploads whose sanitized names collide are refused rather than one being dropped;
 * - mail goes only to the confirmed address: header lines that core would read
 *   as To, Cc or Bcc, and lines with control characters, are removed.
 */
final class ReplayService {

	public const NOT_FOUND_FILE   = 'File not found';
	public const TYPE_NOT_ALLOWED = 'File type not allowed';
	public const DUPLICATE_UPLOAD = 'Duplicate file name';

	/**
	 * Moves an uploaded file; move_uploaded_file() by default.
	 *
	 * @var callable(string, string): bool
	 */
	private $mover;

	/**
	 * Creates the service.
	 *
	 * @param LegacyEntryRepository                 $repository Legacy table.
	 * @param SiteUploads                           $uploads    Current site's uploads, resolved per call.
	 * @param (callable(string, string): bool)|null $mover      Upload mover, injectable for tests.
	 */
	public function __construct(
		private readonly LegacyEntryRepository $repository,
		private readonly SiteUploads $uploads,
		?callable $mover = null,
	) {
		$this->mover = $mover ?? static fn( string $from, string $to ): bool => move_uploaded_file( $from, $to );
	}

	/**
	 * Handles one v1 send_mail request.
	 *
	 * @param array<mixed> $params Body parameters.
	 * @param array<mixed> $files  File parameters.
	 * @return bool|string|WP_Error The v1 response: the wp_mail() result, a v1 error string, or a WP_Error.
	 */
	public function send( array $params, array $files ): bool|string|WP_Error {
		$id = absint( self::scalar( $params['id'] ?? 0 ) );
		if ( 0 === $id ) {
			return 'Invalid ID';
		}
		$record = $this->repository->find( $id );
		if ( null === $record ) {
			return new WP_Error( 'not_found', __( 'Log entry not found.', 'wpv-wml' ), array( 'status' => 404 ) );
		}
		$type = sanitize_key( self::scalar( $params['type'] ?? 'resend' ) );
		if ( ! in_array( $type, array( 'forward', 'resend' ), true ) ) {
			return new WP_Error( 'invalid_type', __( 'Invalid type.', 'wpv-wml' ), array( 'status' => 400 ) );
		}
		$email = trim( self::scalar( $params['to_email'] ?? '' ), " \t" );
		if ( ! is_email( $email ) || sanitize_email( $email ) !== $email ) {
			return new WP_Error( 'invalid_email', __( 'Invalid recipient email.', 'wpv-wml' ), array( 'status' => 400 ) );
		}

		$stored = $this->stored_files( $record );
		if ( null === $stored ) {
			return self::NOT_FOUND_FILE;
		}

		if ( 'forward' === $type ) {
			$attachments = $this->requested_files( $params['includeAttachment'] ?? null, $stored );
			if ( null === $attachments ) {
				return self::NOT_FOUND_FILE;
			}
			$headers = (string) ( $record['headers'] ?? '' );
			$headers = '' === $headers ? 'Content-Type: text/html' : $headers;
		} else {
			$attachments = array_values( $stored );
			$headers     = sanitize_textarea_field( self::scalar( $params['headers'] ?? '' ) );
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

			return wp_mail( $email, (string) ( $record['subject'] ?? '' ), (string) ( $record['message'] ?? '' ), self::without_routing_headers( $headers ), $attachments );
		} finally {
			self::delete_all( $temporary );
		}
	}

	/**
	 * The record's attachments as paths keyed by reference (without the leading
	 * slash); null when the record is incomplete or any reference is unusable.
	 *
	 * @param array<string, string|null> $record Legacy row.
	 * @return array<string, string>|null
	 */
	private function stored_files( array $record ): ?array {
		$flag  = $record['attachments'] ?? null;
		$files = (string) ( $record['files'] ?? '' );
		if ( '' === $files ) {
			return 'true' === $flag ? null : array();
		}
		if ( 'true' !== $flag ) {
			return null;
		}

		$out = array();
		foreach ( explode( ',', $files ) as $reference ) {
			$path = $this->uploads->resolve( $reference );
			if ( null === $path ) {
				return null;
			}
			$out[ ltrim( $reference, '/' ) ] = $path;
		}

		return $out;
	}

	/**
	 * Requested attachments, which must be among the record's own.
	 *
	 * @param mixed                 $requested includeAttachment JSON (keys are references).
	 * @param array<string, string> $stored    The record's attachments.
	 * @return list<string>|null Null when a requested file does not belong to the record.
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
			$key = ltrim( (string) $key, '/' );
			if ( ! isset( $stored[ $key ] ) ) {
				return null;
			}
			$out[] = $stored[ $key ];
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

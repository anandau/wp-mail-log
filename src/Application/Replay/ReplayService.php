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

/**
 * Keeps the v1 request and response contract while enforcing D27:
 * - attachments must belong to the record and resolve inside uploads;
 * - records with an unusable attachment reference are refused (D25);
 * - uploads go to a private random temporary file and are deleted after sending;
 * - mail goes only to the confirmed `to_email`: To, Cc and Bcc header lines
 *   are removed from stored and request headers.
 */
final class ReplayService {

	public const NOT_FOUND_FILE   = 'File not found';
	public const TYPE_NOT_ALLOWED = 'File type not allowed';

	/**
	 * Moves an uploaded file; move_uploaded_file() by default.
	 *
	 * @var callable(string, string): bool
	 */
	private $mover;

	/**
	 * Creates the service.
	 *
	 * @param LegacyEntryRepository                 $repository      Legacy table.
	 * @param string                                $uploads_basedir Uploads directory without a trailing slash.
	 * @param (callable(string, string): bool)|null $mover        Upload mover, injectable for tests.
	 */
	public function __construct(
		private readonly LegacyEntryRepository $repository,
		private readonly string $uploads_basedir,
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
		$email = sanitize_email( self::scalar( $params['to_email'] ?? '' ) );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', __( 'Invalid recipient email.', 'wpv-wml' ), array( 'status' => 400 ) );
		}

		$stored = $this->stored_files( (string) ( $record['files'] ?? '' ) );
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
		foreach ( $files as $file ) {
			$moved = $this->receive_upload( $file );
			if ( is_string( $moved ) ) {
				self::delete_all( $temporary );
				return $moved;
			}
			$temporary[]                   = $moved['path'];
			$attachments[ $moved['name'] ] = $moved['path'];
		}

		$result = wp_mail( $email, (string) ( $record['subject'] ?? '' ), (string) ( $record['message'] ?? '' ), self::without_routing_headers( $headers ), $attachments );
		self::delete_all( $temporary );

		return $result;
	}

	/**
	 * The record's attachments as absolute paths keyed by stored reference;
	 * null when any reference is unusable (outside uploads or missing).
	 *
	 * @param string $files Stored attachments_file value.
	 * @return array<string, string>|null
	 */
	private function stored_files( string $files ): ?array {
		$out = array();
		foreach ( explode( ',', $files ) as $reference ) {
			$reference = trim( $reference );
			if ( '' === $reference ) {
				continue;
			}
			$path = $this->contained( ltrim( (string) preg_replace( '#^/uploads/#', '', $reference ), '/' ) );
			if ( ! str_starts_with( $reference, '/' ) || null === $path ) {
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
	 *
	 * @param mixed $file One $_FILES entry.
	 * @return array{name: string, path: string}|string The file, or a v1 error string.
	 */
	private function receive_upload( mixed $file ): array|string {
		$error = is_array( $file ) ? ( $file['error'] ?? 1 ) : 1;
		if ( ! is_array( $file ) || ! is_string( $file['name'] ?? null ) || ! is_string( $file['tmp_name'] ?? null ) || ! is_numeric( $error ) || 0 !== (int) $error ) {
			return self::NOT_FOUND_FILE;
		}
		$name  = sanitize_file_name( $file['name'] );
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $name );
		if ( false === $check['ext'] || '' === $name ) {
			return self::TYPE_NOT_ALLOWED;
		}

		$target = wp_tempnam( 'wml-upload' );
		if ( '' === $target || ! ( $this->mover )( $file['tmp_name'], $target ) ) {
			if ( '' !== $target && is_file( $target ) ) {
				wp_delete_file( $target );
			}
			return self::NOT_FOUND_FILE;
		}

		return array(
			'name' => $name,
			'path' => $target,
		);
	}

	/**
	 * Path of an uploads-relative reference (as v1.1.6 builds it), or null when
	 * it does not resolve to a file inside uploads.
	 *
	 * @param string $relative Path relative to uploads.
	 */
	private function contained( string $relative ): ?string {
		$path = $this->uploads_basedir . '/' . $relative;
		$base = realpath( $this->uploads_basedir );
		$real = realpath( $path );
		if ( false === $base || false === $real || ! is_file( $real ) || ! str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) ) {
			return null;
		}

		return $path;
	}

	/**
	 * Removes To, Cc and Bcc header lines so mail reaches only the confirmed recipient.
	 *
	 * @param string $headers Header text.
	 */
	private static function without_routing_headers( string $headers ): string {
		$lines = preg_split( '/\r\n|\r|\n/', $headers );
		$kept  = array();
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			if ( 1 !== preg_match( '/^\s*(to|cc|bcc)\s*:/i', $line ) ) {
				$kept[] = $line;
			}
		}

		return implode( "\r\n", $kept );
	}

	/**
	 * Deletes temporary files.
	 *
	 * @param string[] $paths Paths.
	 *
	 * @phpstan-param list<string> $paths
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

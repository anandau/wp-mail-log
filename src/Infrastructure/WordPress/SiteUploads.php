<?php
/**
 * Legacy attachment references for the current site's uploads directory.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

/**
 * Maps files to v1.1.6 attachment references and back, for the site that is
 * current at the time of each call (switch_to_blog() safe).
 *
 * Version 1.1.6 stores the part of a path from its first "/uploads/" (keeping the
 * leading slash), so references are relative to that uploads root: "/2026/01/a.pdf"
 * on a main site, "/sites/2/2026/01/a.pdf" on a subsite. A reference resolves
 * only to a regular file inside the current site's own uploads directory; on a
 * multisite main site, "/sites/…" references belong to other sites and are refused.
 */
final class SiteUploads {

	private const MARKER = '/uploads/';

	/**
	 * Current site's uploads directory without a trailing slash, or null when unavailable.
	 */
	public function basedir(): ?string {
		$basedir = rtrim( wp_get_upload_dir()['basedir'], '/' );

		return '' === $basedir ? null : $basedir;
	}

	/**
	 * The v1.1.6 reference for a file of the current site, or null when it cannot be represented.
	 *
	 * @param string $path Absolute file path as passed to wp_mail().
	 */
	public function reference_for( string $path ): ?string {
		$basedir = $this->basedir();
		$root    = null === $basedir ? null : self::root( $basedir );
		if ( null === $basedir || null === $root || ! str_starts_with( $path, $basedir . '/' ) || self::unsafe( $path ) ) {
			return null;
		}

		$reference = substr( $path, strlen( $root ) );

		return $this->foreign( $reference ) ? null : $reference;
	}

	/**
	 * The file a stored reference names in the current site, or null when it is
	 * missing, ambiguous, not a regular file, or outside the site's uploads.
	 *
	 * References that start with "/uploads/" are also tried without that
	 * component (an older storage form); they resolve only when exactly one
	 * candidate exists.
	 *
	 * @param string $reference Stored reference.
	 */
	public function resolve( string $reference ): ?string {
		$basedir = $this->basedir();
		$root    = null === $basedir ? null : self::root( $basedir );
		if ( null === $basedir || null === $root || ! str_starts_with( $reference, '/' ) || self::unsafe( $reference ) || $this->foreign( $reference ) ) {
			return null;
		}

		$candidates = array( $root . $reference );
		if ( str_starts_with( $reference, self::MARKER ) ) {
			$candidates[] = $root . substr( $reference, strlen( self::MARKER ) - 1 );
		}

		$found = array_values( array_filter( $candidates, static fn( string $candidate ): bool => self::contained( $candidate, $basedir ) ) );

		return 1 === count( $found ) ? $found[0] : null;
	}

	/**
	 * The uploads root references are relative to: the uploads directory up to its first "/uploads".
	 *
	 * @param string $basedir Uploads directory without a trailing slash.
	 */
	private static function root( string $basedir ): ?string {
		$position = strpos( $basedir . '/', self::MARKER );

		return false === $position ? null : substr( $basedir, 0, $position + strlen( self::MARKER ) - 1 );
	}

	/**
	 * Whether a reference names another site's uploads (multisite main site only).
	 *
	 * @param string $reference Reference.
	 */
	private function foreign( string $reference ): bool {
		return is_multisite() && is_main_site() && str_starts_with( $reference, '/sites/' );
	}

	/**
	 * Whether a value contains the reference delimiter or control characters.
	 *
	 * @param string $value Path or reference.
	 */
	private static function unsafe( string $value ): bool {
		return str_contains( $value, ',' ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $value );
	}

	/**
	 * Whether a path is a regular file inside the given directory after resolving symlinks.
	 *
	 * @param string $path    Path.
	 * @param string $basedir Directory.
	 */
	private static function contained( string $path, string $basedir ): bool {
		$base = realpath( $basedir );
		$real = realpath( $path );

		return false !== $base && false !== $real && is_file( $real ) && str_starts_with( $real, $base . DIRECTORY_SEPARATOR );
	}
}

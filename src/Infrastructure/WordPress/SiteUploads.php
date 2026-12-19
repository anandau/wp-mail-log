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
 * only to the exact file it names, which must be a regular file inside the
 * current site's own uploads directory after resolving symlinks. Paths and
 * references with empty, "." or ".." segments are refused. On a multisite main
 * site, the "sites" tree belongs to other sites and is refused by name and by
 * real path. A resolved file must also be readable, because PHPMailer drops an
 * unreadable attachment and wp_mail() still sends the message without it.
 */
final class SiteUploads {

	private const MARKER = '/uploads/';

	/**
	 * Readability check for a resolved real path.
	 *
	 * @var \Closure(string): bool
	 */
	private readonly \Closure $readable;

	/**
	 * Creates the service.
	 *
	 * @param (\Closure(string): bool)|null $readable Readability check, injectable for tests; defaults to is_readable().
	 */
	public function __construct( ?\Closure $readable = null ) {
		$this->readable = $readable ?? static fn( string $path ): bool => is_readable( $path );
	}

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
	 * An existing file (or symlink) must also resolve inside the site's uploads.
	 *
	 * @param string $path Absolute file path as passed to wp_mail().
	 */
	public function reference_for( string $path ): ?string {
		$basedir = $this->basedir();
		$root    = null === $basedir ? null : self::root( $basedir );
		if ( null === $basedir || null === $root || ! str_starts_with( $path, $basedir . '/' ) || self::unsafe( $path ) || ! self::canonical( substr( $path, strlen( $basedir ) ) ) ) {
			return null;
		}

		$reference = substr( $path, strlen( $root ) );
		if ( $this->foreign( $reference ) ) {
			return null;
		}
		if ( ( file_exists( $path ) || is_link( $path ) ) && null === $this->contained( $path, $basedir ) ) {
			return null;
		}

		return $reference;
	}

	/**
	 * Whether a stored reference has the form of a current-site uploads
	 * reference (`/` then non-empty segments, no `.` or `..`, no delimiter or
	 * control character). Says nothing about whether the file exists.
	 *
	 * @param string $reference Stored reference.
	 */
	public function well_formed( string $reference ): bool {
		return ! self::unsafe( $reference ) && self::canonical( $reference ) && ! $this->foreign( $reference ) && ! str_contains( $reference, '\\' );
	}

	/**
	 * The verified real path of the file a stored reference names in the current
	 * site, or null when it is malformed, missing, not a regular file, not
	 * readable, or outside the site's uploads.
	 *
	 * The reference must be used exactly as stored: nothing is trimmed and no
	 * alternative form is tried, so a missing file is never replaced by a namesake.
	 *
	 * @param string $reference Stored reference.
	 */
	public function resolve( string $reference ): ?string {
		$basedir = $this->basedir();
		$root    = null === $basedir ? null : self::root( $basedir );
		if ( null === $basedir || null === $root || self::unsafe( $reference ) || ! self::canonical( $reference ) || $this->foreign( $reference ) ) {
			return null;
		}

		$real = $this->contained( $root . $reference, $basedir );

		return null !== $real && ( $this->readable )( $real ) ? $real : null;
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
	 * @param string $reference Canonical reference.
	 */
	private function foreign( string $reference ): bool {
		return is_multisite() && is_main_site() && str_starts_with( $reference, '/sites/' );
	}

	/**
	 * Whether a relative path starts with "/" and has no empty, "." or ".." segments.
	 *
	 * @param string $relative Path relative to a directory, with a leading slash.
	 */
	private static function canonical( string $relative ): bool {
		if ( ! str_starts_with( $relative, '/' ) ) {
			return false;
		}
		foreach ( explode( '/', substr( $relative, 1 ) ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}

		return true;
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
	 * The real path of a regular file inside the given uploads directory after
	 * resolving symlinks, or null. On a multisite main site the real path must
	 * also be outside the "sites" tree.
	 *
	 * @param string $path    Path.
	 * @param string $basedir Current site's uploads directory.
	 */
	private function contained( string $path, string $basedir ): ?string {
		$base = realpath( $basedir );
		$real = realpath( $path );
		if ( false === $base || false === $real || ! is_file( $real ) || ! str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) ) {
			return null;
		}
		if ( is_multisite() && is_main_site() && str_starts_with( $real, $base . DIRECTORY_SEPARATOR . 'sites' . DIRECTORY_SEPARATOR ) ) {
			return null;
		}

		return $real;
	}
}

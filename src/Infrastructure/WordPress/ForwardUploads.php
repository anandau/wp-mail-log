<?php
/**
 * Files uploaded with a forward, kept with the log (D64).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

/**
 * A file the administrator uploads when forwarding an email is kept, so the
 * forwarded email (which the log captures like any other) can be resent with
 * it. Each upload gets its own folder with a random 32-character name under
 * `uploads/wp-mail-log/forwarded/`; the `wp-mail-log` folder carries an
 * `.htaccess` that denies web access and an empty `index.php`. On servers that
 * ignore `.htaccess` (nginx), the random folder name keeps the file unguessable.
 *
 * A file is kept only while an email in the log names it (D64): it is removed
 * right after sending when the forward was not logged (a privacy rule, a
 * capture error), and when the last email naming it is deleted, by hand or by
 * the clean-up setting.
 */
final class ForwardUploads {

	/**
	 * Folder under uploads that holds the protection files.
	 */
	public const ROOT = 'wp-mail-log';

	/**
	 * Folder under ROOT that holds one folder per upload.
	 */
	public const FOLDER = 'forwarded';

	/**
	 * Most files one forward can upload.
	 */
	public const MAX_FILES = 10;

	/**
	 * Moves an uploaded file; move_uploaded_file() by default.
	 *
	 * @var callable(string, string): bool
	 */
	private $mover;

	/**
	 * Creates the store.
	 *
	 * @param \Closure                              $referenced Whether an email in the log names a folder (null on a database error).
	 * @param (callable(string, string): bool)|null $mover      Upload mover, injectable for tests.
	 * @phpstan-param \Closure(string): ?bool $referenced
	 */
	public function __construct(
		private readonly \Closure $referenced,
		?callable $mover = null,
	) {
		$this->mover = $mover ?? static fn( string $from, string $to ): bool => move_uploaded_file( $from, $to );
	}

	/**
	 * Keeps one uploaded file after checking its real type against the site's
	 * allowed types.
	 *
	 * @param mixed $file One $_FILES entry.
	 * @return array{name: string, path: string, token: string}|string The kept file, or why it was refused: `not_found` or `type`.
	 */
	public function keep( mixed $file ): array|string {
		$error = is_array( $file ) ? ( $file['error'] ?? 1 ) : 1;
		if ( ! is_array( $file ) || ! is_string( $file['name'] ?? null ) || ! is_string( $file['tmp_name'] ?? null ) || ! is_numeric( $error ) || 0 !== (int) $error ) {
			return 'not_found';
		}
		$name  = sanitize_file_name( $file['name'] );
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $name );
		if ( false === $check['ext'] || '' === $name ) {
			return 'type';
		}
		$base = $this->base();
		if ( null === $base ) {
			return 'not_found';
		}
		$token  = bin2hex( random_bytes( 16 ) );
		$folder = $base . '/' . $token;
		if ( ! wp_mkdir_p( $folder ) ) {
			return 'not_found';
		}
		$path = $folder . '/' . $name;
		if ( ! ( $this->mover )( $file['tmp_name'], $path ) ) {
			$this->remove( $token );
			return 'not_found';
		}

		return array(
			'name'  => $name,
			'path'  => $path,
			'token' => $token,
		);
	}

	/**
	 * Removes each of these folders that no email in the log names. A folder
	 * is kept when the check fails, so a database error never loses a file an
	 * email still needs.
	 *
	 * @param string[] $tokens Folder names.
	 */
	public function release( array $tokens ): void {
		foreach ( array_unique( $tokens ) as $token ) {
			if ( self::is_token( $token ) && false === ( $this->referenced )( $token ) ) {
				$this->remove( $token );
			}
		}
	}

	/**
	 * The folder name of a kept file's path, or null when the path is not one.
	 *
	 * @param string $path Absolute path as stored.
	 */
	public function token_of( string $path ): ?string {
		$base = $this->base( false );
		if ( null === $base ) {
			return null;
		}
		$prefix = wp_normalize_path( $base ) . '/';
		$path   = wp_normalize_path( $path );
		if ( ! str_starts_with( $path, $prefix ) ) {
			return null;
		}
		$parts = explode( '/', substr( $path, strlen( $prefix ) ) );

		return 2 === count( $parts ) && self::is_token( $parts[0] ) && '' !== $parts[1] ? $parts[0] : null;
	}

	/**
	 * Deletes a folder and the file in it.
	 *
	 * @param string $token Folder name.
	 */
	private function remove( string $token ): void {
		$base = $this->base( false );
		if ( null === $base || ! self::is_token( $token ) ) {
			return;
		}
		$folder = $base . '/' . $token;
		foreach ( (array) glob( $folder . '/{,.}*', GLOB_BRACE ) as $entry ) {
			if ( is_string( $entry ) && is_file( $entry ) ) {
				wp_delete_file( $entry );
			}
		}
		if ( is_dir( $folder ) ) {
			rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- An empty folder of our own.
		}
	}

	/**
	 * The folder holding the kept files, created with its protection files
	 * when $create; null when the uploads folder is unavailable.
	 *
	 * @param bool $create Whether to create it.
	 */
	private function base( bool $create = true ): ?string {
		$uploads = rtrim( wp_get_upload_dir()['basedir'], '/' );
		if ( '' === $uploads ) {
			return null;
		}
		$root = $uploads . '/' . self::ROOT;
		if ( $create ) {
			if ( ! wp_mkdir_p( $root . '/' . self::FOLDER ) ) {
				return null;
			}
			self::protect( $root );
		}

		return $root . '/' . self::FOLDER;
	}

	/**
	 * Writes the files that keep the folder off the web, when missing.
	 *
	 * @param string $root The plugin's folder under uploads.
	 */
	private static function protect( string $root ): void {
		$files = array(
			'.htaccess' => "# WP Mail Log: files kept with forwarded emails.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'index.php' => "<?php\n// Silence is golden.\n",
		);
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $root . '/' . $name ) ) {
				file_put_contents( $root . '/' . $name, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A small file in our own folder.
			}
		}
	}

	/**
	 * Whether a folder name is one keep() makes.
	 *
	 * @param string $token Folder name.
	 */
	private static function is_token( string $token ): bool {
		return 1 === preg_match( '/^[0-9a-f]{32}$/D', $token );
	}
}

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
 * `.htaccess` that denies web access, and every folder an empty `index.php`
 * so it cannot be listed. On servers that ignore `.htaccess` (nginx), a file
 * can be fetched by anyone who knows its full address; Anand accepted that
 * (D64 amendment, 2026-12-24) rather than keep files only on some servers.
 *
 * Each folder belongs to exactly one email: the one whose send made it. A
 * resend, or a forward that includes such a file, sends a fresh copy in a
 * folder of its own, so deleting an email deletes its folders with no search
 * of the log (D64: "if the mail is deleted, file associated with it should
 * also get deleted").
 *
 * Every folder that may have to go is first noted as a pending option
 * (`wml_fwd_<token>`, one row each, so concurrent writers never lose one):
 * when it is made (with the newest email ID at that moment) and before its
 * email is deleted (with that email's ID). Right after sending, the emails
 * logged since are read (a bounded read by primary key) and a folder no new
 * email names is removed; after a delete, folders whose email is gone are
 * removed. A note is dropped only when its folder is gone or owned. A check
 * that fails, or a request that ends early, leaves the note for the hourly
 * sweep, which takes only notes older than an hour so a send in progress is
 * never touched.
 */
final class ForwardUploads {

	/**
	 * Folder under uploads that holds the protection files.
	 */
	public const ROOT = 'wp-mail-log';

	/**
	 * Folder under ROOT that holds one folder per kept file.
	 */
	public const FOLDER = 'forwarded';

	/**
	 * Most files one forward can upload.
	 */
	public const MAX_FILES = 10;

	/**
	 * Prefix of the pending-check options.
	 */
	public const PENDING = 'wml_fwd_';

	/**
	 * Most pending notes one sweep takes.
	 */
	public const SWEEP_BATCH = 50;

	/**
	 * Most emails read after a send to find the one that keeps its files.
	 */
	public const RECENT_ROWS = 10000;

	/**
	 * Moves an uploaded file; move_uploaded_file() by default.
	 *
	 * @var callable(string, string): bool
	 */
	private $mover;

	/**
	 * Creates the store.
	 *
	 * @param EmailRepository                       $emails Email table.
	 * @param (callable(string, string): bool)|null $mover  Upload mover, injectable for tests.
	 */
	public function __construct(
		private readonly EmailRepository $emails,
		?callable $mover = null,
	) {
		$this->mover = $mover ?? static fn( string $from, string $to ): bool => move_uploaded_file( $from, $to );
	}

	/**
	 * The newest email ID now, read before making folders for a send; null on
	 * a database error.
	 */
	public function newest(): ?int {
		return $this->emails->max_id();
	}

	/**
	 * Keeps one uploaded file after checking its real type against the site's
	 * allowed types.
	 *
	 * @param mixed $file  One $_FILES entry.
	 * @param int   $after The newest email ID before the send.
	 * @return array{name: string, path: string, token: string}|string The kept file, or why it was refused: `not_found` or `type`.
	 */
	public function keep( mixed $file, int $after ): array|string {
		$error = is_array( $file ) ? ( $file['error'] ?? 1 ) : 1;
		if ( ! is_array( $file ) || ! is_string( $file['name'] ?? null ) || ! is_string( $file['tmp_name'] ?? null ) || ! is_numeric( $error ) || 0 !== (int) $error ) {
			return 'not_found';
		}
		$name  = sanitize_file_name( $file['name'] );
		$check = wp_check_filetype_and_ext( $file['tmp_name'], $name );
		if ( false === $check['ext'] || '' === $name ) {
			return 'type';
		}
		$tmp = $file['tmp_name'];

		return $this->place( $name, $after, fn( string $path ): bool => ( $this->mover )( $tmp, $path ) ) ?? 'not_found';
	}

	/**
	 * A fresh copy of a kept file for a new send, so each folder belongs to
	 * one email; null when $path is not a kept file.
	 *
	 * @param string $path  Path of a file this class kept.
	 * @param int    $after The newest email ID before the send.
	 * @return array{name: string, path: string, token: string}|false|null The copy, false when copying failed, null when not a kept file.
	 */
	public function copy( string $path, int $after ): array|false|null {
		if ( array() === self::tokens_in( array( $path ) ) ) {
			return null;
		}

		return $this->place( wp_basename( $path ), $after, static fn( string $to ): bool => is_file( $path ) && copy( $path, $to ) ) ?? false;
	}

	/**
	 * After a send: keeps each folder an email logged since $after names and
	 * removes the others. On a database error everything stays noted.
	 *
	 * @param string[] $tokens Folders made for the send.
	 * @param int      $after  The newest email ID before the send.
	 * @return int|null Folders removed, or null when the log could not be read.
	 */
	public function settle( array $tokens, int $after ): ?int {
		$tokens = self::valid( $tokens );
		if ( array() === $tokens ) {
			return 0;
		}
		$named = $this->emails->forwarded_folders_after( $after, self::RECENT_ROWS );
		if ( null === $named ) {
			return null;
		}
		$named   = array_flip( $named );
		$removed = 0;
		foreach ( $tokens as $token ) {
			if ( isset( $named[ $token ] ) ) {
				delete_option( self::PENDING . $token ); // Its email keeps it; deleting that email notes it again.
			} elseif ( $this->remove( $token ) ) {
				delete_option( self::PENDING . $token );
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Before a delete: notes each kept folder with the email that owns it.
	 * False when a note could not be written: then nothing may be deleted.
	 *
	 * @param array<string, int> $owners Email ID by folder name.
	 */
	public function note_owners( array $owners ): bool {
		foreach ( $owners as $token => $email_id ) {
			if ( self::is_token( (string) $token ) && ! self::note( (string) $token, array( 'owner' => $email_id ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * After a delete: removes each noted folder whose email is gone, and
	 * drops the note of each whose email is still there.
	 *
	 * @param array<string, int> $owners Email ID by folder name.
	 * @return int|null Folders removed, or null when the log could not be read.
	 */
	public function remove_orphans( array $owners ): ?int {
		$owners = array_filter( $owners, static fn( $id, $token ): bool => self::is_token( (string) $token ), ARRAY_FILTER_USE_BOTH );
		if ( array() === $owners ) {
			return 0;
		}
		$present = $this->emails->uuids( array_values( array_unique( array_map( 'intval', $owners ) ) ) );
		if ( null === $present ) {
			return null;
		}
		$removed = 0;
		foreach ( $owners as $token => $email_id ) {
			$token = (string) $token;
			if ( isset( $present[ $email_id ] ) ) {
				delete_option( self::PENDING . $token );
			} elseif ( $this->remove( $token ) ) {
				delete_option( self::PENDING . $token );
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Hourly: checks notes older than an hour, a batch at a time, left by a
	 * failed check or a request that ended early.
	 *
	 * @param int $now Current time.
	 * @return int|null Folders removed, or null on a database error.
	 */
	public function sweep( int $now = 0 ): ?int {
		$wpdb = $GLOBALS['wpdb'] ?? null;
		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}
		$now      = 0 === $now ? time() : $now;
		$suppress = $wpdb->suppress_errors( true );
		try {
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY option_id LIMIT %d', $wpdb->options, $wpdb->esc_like( self::PENDING ) . '%', self::SWEEP_BATCH ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own notes, read in a bounded batch.
			$error = '' !== $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		if ( $error || ! is_array( $rows ) ) {
			return null;
		}
		$owners  = array();
		$removed = 0;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['option_name'] ?? null ) || ! is_string( $row['option_value'] ?? null ) ) {
				continue;
			}
			$token = substr( $row['option_name'], strlen( self::PENDING ) );
			$note  = json_decode( $row['option_value'], true );
			if ( ! is_array( $note ) || ! is_int( $note['at'] ?? null ) || $note['at'] > $now - HOUR_IN_SECONDS ) {
				continue;
			}
			if ( is_int( $note['owner'] ?? null ) ) {
				$owners[ $token ] = $note['owner'];
			} elseif ( is_int( $note['after'] ?? null ) ) {
				$done = $this->settle( array( $token ), $note['after'] );
				if ( null === $done ) {
					return null;
				}
				$removed += $done;
			}
		}
		$done = $this->remove_orphans( $owners );

		return null === $done ? null : $removed + $done;
	}

	/**
	 * The folder names in stored attachment paths.
	 *
	 * @param iterable $paths Stored paths or attachment JSON.
	 * @return list<string>
	 *
	 * @phpstan-param iterable<mixed> $paths
	 */
	public static function tokens_in( iterable $paths ): array {
		$found = array();
		foreach ( $paths as $text ) {
			if ( is_string( $text ) && preg_match_all( '#/' . self::ROOT . '/' . self::FOLDER . '/([0-9a-f]{32})/#', str_replace( '\\/', '/', $text ), $matches ) ) {
				array_push( $found, ...$matches[1] );
			}
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * Makes a folder, notes it, and fills it; null on failure, leaving nothing.
	 *
	 * @param string                 $name  File name.
	 * @param int                    $after The newest email ID before the send.
	 * @param callable(string): bool $fill  Writes the file at the given path.
	 * @return array{name: string, path: string, token: string}|null
	 */
	private function place( string $name, int $after, callable $fill ): ?array {
		$base = $this->base();
		if ( null === $base || '' === $name ) {
			return null;
		}
		$token = bin2hex( random_bytes( 16 ) );
		if ( ! self::note( $token, array( 'after' => $after ) ) ) {
			return null; // Never keep a file nothing would remove.
		}
		$folder = $base . '/' . $token;
		$path   = $folder . '/' . $name;
		if ( ! wp_mkdir_p( $folder ) ) {
			delete_option( self::PENDING . $token );
			return null;
		}
		self::blank_index( $folder );
		if ( ! $fill( $path ) ) {
			if ( $this->remove( $token ) ) {
				delete_option( self::PENDING . $token );
			}
			return null;
		}

		return array(
			'name'  => $name,
			'path'  => $path,
			'token' => $token,
		);
	}

	/**
	 * Writes or replaces a folder's note; true when it is stored.
	 *
	 * @param string               $token Folder name.
	 * @param array<string, mixed> $note  What to check: `after` or `owner`.
	 */
	private static function note( string $token, array $note ): bool {
		$value = (string) wp_json_encode( array( 'at' => time() ) + $note );
		if ( add_option( self::PENDING . $token, $value, '', false ) ) {
			return true;
		}
		update_option( self::PENDING . $token, $value, false );

		return get_option( self::PENDING . $token ) === $value;
	}

	/**
	 * The valid folder names among these, once each.
	 *
	 * @param string[] $tokens Folder names.
	 * @return list<string>
	 */
	private static function valid( array $tokens ): array {
		return array_values( array_filter( array_unique( $tokens ), array( self::class, 'is_token' ) ) );
	}

	/**
	 * Deletes a folder and the files in it; true when it is gone.
	 *
	 * @param string $token Folder name.
	 */
	private function remove( string $token ): bool {
		$base = $this->base( false );
		if ( null === $base || ! self::is_token( $token ) ) {
			return false;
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

		return ! file_exists( $folder );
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
			self::blank_index( $root . '/' . self::FOLDER );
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
	 * Writes an empty index.php so the folder is not listed, when missing.
	 *
	 * @param string $folder Folder.
	 */
	private static function blank_index( string $folder ): void {
		if ( ! file_exists( $folder . '/index.php' ) ) {
			file_put_contents( $folder . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A small file in our own folder.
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

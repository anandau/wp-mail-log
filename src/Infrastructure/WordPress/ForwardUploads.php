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
 * it. Each kept file gets its own folder with a random 32-character name
 * under `uploads/wp-mail-log/forwarded/`; the `wp-mail-log` folder carries an
 * `.htaccess` that denies web access, and every folder an empty `index.php`
 * so it cannot be listed. On servers that ignore `.htaccess` (nginx), a file
 * can be fetched by anyone who knows its full address; Anand accepted that
 * (D64 amendment, 2026-12-24) rather than keep files only on some servers.
 *
 * A file is kept while an email in the log names it (D64: "if the mail is
 * deleted, file associated with it should also get deleted"). The log keeps
 * the list of those emails itself, without searching:
 * - each folder has a note, `wml_fwd_<token>`, for as long as it exists;
 * - each email that names it has an owner row, `wml_fwo_<token>_<email ID>`,
 *   written when the email is logged, however it was sent (one row each, so
 *   concurrent writers never lose one; the rows are found by name prefix).
 *
 * A folder is removed only when none of its owners exist any more: right
 * after a send that left it unlogged, after its last email is deleted (by
 * hand or by the clean-up setting), or by the hourly sweep, which finishes
 * any check that failed or was cut short. A resend, or a forward including a
 * kept file, sends a fresh copy, so most folders have a single owner.
 *
 * Accepted limit (D64 amendment 2): if an owner row cannot be written when
 * an email is logged and the folder has another owner, deleting that other
 * email removes the folder; the remaining email then shows the attachment as
 * missing. A full read of the log before each removal was declined.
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
	 * Prefix of the folder notes.
	 */
	public const PENDING = 'wml_fwd_';

	/**
	 * Prefix of the owner rows.
	 */
	public const OWNER = 'wml_fwo_';

	/**
	 * Option holding the sweep's position (the last note's option ID).
	 */
	public const CURSOR = 'wml_fwd_cursor';

	/**
	 * Most notes one sweep takes.
	 */
	public const SWEEP_BATCH = 50;

	/**
	 * Most emails one check reads when an owner row may be missing.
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
	 * @param EmailRepository                       $emails      Email table.
	 * @param (callable(string, string): bool)|null $mover       Upload mover, injectable for tests.
	 * @param int                                   $recent_rows Most emails one check reads (tests use fewer).
	 * @param int                                   $sweep_batch Most notes one sweep takes (tests use fewer).
	 */
	public function __construct(
		private readonly EmailRepository $emails,
		?callable $mover = null,
		private readonly int $recent_rows = self::RECENT_ROWS,
		private readonly int $sweep_batch = self::SWEEP_BATCH,
	) {
		$this->mover = $mover ?? static fn( string $from, string $to ): bool => move_uploaded_file( $from, $to );
	}

	/**
	 * Records that a just-logged email names kept folders; called for every
	 * captured email. False when an owner row could not be written.
	 *
	 * @param int    $email_id    The new email.
	 * @param string $attachments Its attachments as stored.
	 */
	public static function register( int $email_id, string $attachments ): bool {
		if ( $email_id < 1 || ! str_contains( $attachments, self::FOLDER ) ) {
			return true;
		}
		$stored = true;
		foreach ( self::tokens_in( array( $attachments ) ) as $token ) {
			$stored = self::own( $token, $email_id ) && $stored;
		}

		return $stored;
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
	 * A fresh copy of a kept file for a new send; null when $path is not a
	 * kept file.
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
	 * Removes each of these folders that no existing email owns; returns how
	 * many were removed, or null when some check could not finish (those
	 * folders stay noted for the hourly sweep).
	 *
	 * A folder whose owners are all gone is removed. A folder that never had
	 * an owner row (its send was not logged, or the row could not be written)
	 * is only removed when no email logged since it was made names it, read
	 * RECENT_ROWS emails at a time by primary key; a check that has not
	 * reached the newest email resumes from where it stopped.
	 *
	 * @param string[] $tokens Folder names.
	 */
	public function release( array $tokens ): ?int {
		$removed  = 0;
		$complete = true;
		foreach ( array_values( array_filter( array_unique( $tokens ), array( self::class, 'is_token' ) ) ) as $token ) {
			$owners = self::owners( $token );
			if ( null === $owners ) {
				$complete = false;
				continue;
			}
			if ( array() !== $owners ) {
				$present = $this->emails->uuids( $owners );
				if ( null === $present ) {
					$complete = false;
					continue;
				}
				foreach ( $owners as $owner ) {
					if ( ! isset( $present[ $owner ] ) ) {
						delete_option( self::OWNER . $token . '_' . $owner );
					}
				}
				if ( array() !== $present ) {
					continue; // Still in use.
				}
			} else {
				$unnamed = $this->unnamed( $token );
				if ( true !== $unnamed ) {
					$complete = $complete && false === $unnamed;
					continue;
				}
			}
			if ( $this->remove( $token ) ) {
				delete_option( self::PENDING . $token );
				++$removed;
			} else {
				$complete = false;
			}
		}

		return $complete ? $removed : null;
	}

	/**
	 * Before a delete: makes sure every email being deleted is recorded as an
	 * owner of the kept folders it names, so the check afterwards sees it.
	 * False when a row could not be written: then nothing may be deleted.
	 *
	 * @param array<int, list<string>> $paths Attachment paths by email ID.
	 * @return list<string>|false The folders named, or false.
	 */
	public function owned_by( array $paths ): array|false {
		$tokens = array();
		foreach ( $paths as $email_id => $list ) {
			foreach ( self::tokens_in( $list ) as $token ) {
				if ( ! self::own( $token, (int) $email_id ) ) {
					return false;
				}
				$tokens[] = $token;
			}
		}

		return array_values( array_unique( $tokens ) );
	}

	/**
	 * Hourly: checks the next batch of folders, after the last one checked,
	 * starting over at the end; folders made in the last hour are left to the
	 * send that made them.
	 *
	 * @param int $now Current time.
	 * @return int|null Folders removed, or null when some check could not finish.
	 */
	public function sweep( int $now = 0 ): ?int {
		$wpdb = $GLOBALS['wpdb'] ?? null;
		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}
		$now      = 0 === $now ? time() : $now;
		$cursor   = get_option( self::CURSOR, 0 );
		$cursor   = is_numeric( $cursor ) ? (int) $cursor : 0;
		$suppress = $wpdb->suppress_errors( true );
		try {
			$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT option_id, option_name, option_value FROM %i WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id LIMIT %d', $wpdb->options, $wpdb->esc_like( self::PENDING ) . str_repeat( '_', 32 ), $cursor, $this->sweep_batch ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own notes, read in a bounded batch.
			$error = '' !== $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		if ( $error || ! is_array( $rows ) ) {
			return null;
		}
		$due  = array();
		$last = 0;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_numeric( $row['option_id'] ?? null ) || ! is_string( $row['option_name'] ?? null ) || ! is_string( $row['option_value'] ?? null ) ) {
				continue;
			}
			$last = (int) $row['option_id'];
			$note = json_decode( $row['option_value'], true );
			if ( is_array( $note ) && is_int( $note['at'] ?? null ) && $note['at'] <= $now - HOUR_IN_SECONDS ) {
				$due[] = substr( $row['option_name'], strlen( self::PENDING ) );
			}
		}
		// Next time after this batch, or from the start once at the end.
		update_option( self::CURSOR, count( $rows ) < $this->sweep_batch ? 0 : $last, false );

		return $this->release( $due );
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
	 * For a folder that never had an owner row: true when no email logged
	 * since it was made names it; false when one does (now recorded as its
	 * owner); null when that is not known yet: the read stopped before the
	 * newest email (where it stopped is recorded) or failed.
	 *
	 * @param string $token Folder name.
	 */
	private function unnamed( string $token ): ?bool {
		$value = get_option( self::PENDING . $token, '' );
		$note  = is_string( $value ) ? json_decode( $value, true ) : null;
		$at    = is_array( $note ) && is_int( $note['at'] ?? null ) ? $note['at'] : time();
		$after = is_array( $note ) && is_int( $note['after'] ?? null ) ? $note['after'] : 0;
		$found = $this->emails->forwarded_folders_after( $after, $this->recent_rows );
		if ( null === $found ) {
			return null;
		}
		if ( isset( $found['owners'][ $token ] ) ) {
			return self::own( $token, $found['owners'][ $token ] ) ? false : null;
		}
		if ( ! $found['complete'] ) {
			self::note(
				$token,
				array(
					'after' => $found['last'],
					'at'    => $at,
				)
			);
			return null;
		}

		return true;
	}

	/**
	 * The owner email IDs of a folder, or null on a database error.
	 *
	 * @param string $token Folder name.
	 * @return list<int>|null
	 */
	private static function owners( string $token ): ?array {
		$wpdb = $GLOBALS['wpdb'] ?? null;
		if ( ! $wpdb instanceof \wpdb ) {
			return null;
		}
		$prefix   = self::OWNER . $token . '_';
		$suppress = $wpdb->suppress_errors( true );
		try {
			$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Our own rows, found by indexed name prefix.
			$error = '' !== $wpdb->last_error;
		} finally {
			$wpdb->suppress_errors( $suppress );
		}
		if ( $error ) {
			return null;
		}
		$ids = array();
		foreach ( $names as $name ) {
			$id = substr( (string) $name, strlen( $prefix ) );
			if ( ctype_digit( $id ) ) {
				$ids[] = (int) $id;
			}
		}

		return $ids;
	}

	/**
	 * Writes an owner row; true when it is stored.
	 *
	 * @param string $token    Folder name.
	 * @param int    $email_id Email ID.
	 */
	private static function own( string $token, int $email_id ): bool {
		$name = self::OWNER . $token . '_' . $email_id;

		return add_option( $name, '1', '', false ) || false !== get_option( $name );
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
	 * Writes or replaces a folder's note; true when it is stored. The note's
	 * time stays that of the folder.
	 *
	 * @param string               $token Folder name.
	 * @param array<string, mixed> $note  What to keep: `after`, the newest email ID already checked.
	 */
	private static function note( string $token, array $note ): bool {
		$value = (string) wp_json_encode( $note + array( 'at' => time() ) );
		if ( add_option( self::PENDING . $token, $value, '', false ) ) {
			return true;
		}
		update_option( self::PENDING . $token, $value, false );

		return get_option( self::PENDING . $token ) === $value;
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
		$folder  = $base . '/' . $token;
		$entries = is_dir( $folder ) ? scandir( $folder ) : false;
		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( is_file( $folder . '/' . $entry ) ) {
				wp_delete_file( $folder . '/' . $entry );
			}
		}
		$left = is_dir( $folder ) ? scandir( $folder ) : false;
		if ( is_array( $left ) && array() === array_diff( $left, array( '.', '..' ) ) ) {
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

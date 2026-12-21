<?php
/**
 * CSV download of the old log before it is deleted (D36 B).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streams to php://output; no file is written.

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use WPVibes\WPMailLog\Domain\Capture\LegacySchema;

/**
 * Streams every old row, all nine columns as stored, read in batches of 500
 * so memory does not grow with the log. Nothing is written to disk.
 *
 * The file holds personal data: only `manage_options` users with a valid
 * nonce get it, and it is sent with no-cache headers. Every cell that a
 * spreadsheet could read as a formula (one starting, after any leading
 * spaces, with `=`, `+`, `-` or `@`, or starting with a tab or carriage
 * return) is prefixed with `'`. It is a readable copy, not a backup that can
 * be restored.
 */
final class OldLogCsv {

	public const ACTION = 'wml_old_log_csv';

	/**
	 * Rows read per query.
	 */
	public const BATCH = 500;

	/**
	 * Creates the download.
	 *
	 * @param LegacyEntryRepository $legacy Old table.
	 */
	public function __construct( private readonly LegacyEntryRepository $legacy ) {}

	/**
	 * Registers the admin-post handler.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'download' ) );
	}

	/**
	 * The download link with its nonce, for the current user.
	 */
	public static function url(): string {
		// Not wp_nonce_url(): it HTML-escapes the URL (&amp;), and this one goes
		// into JSON for an href, where &amp; would be sent as part of a name.
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'_wpnonce' => wp_create_nonce( self::ACTION ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The admin-post handler: checks, headers, the rows, then exits.
	 */
	public function download(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to download the old table.', 'wpv-wml' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		if ( ! $this->legacy->exists() ) {
			wp_die( esc_html__( 'The old table does not exist.', 'wpv-wml' ), '', array( 'response' => 404 ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="wp-mail-log-old-log-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' );
		if ( false !== $out ) {
			$this->write( $out );
			fclose( $out );
		}
		exit;
	}

	/**
	 * Writes the CSV (UTF-8 byte order mark, header row, one row per old
	 * entry); the number of entries written. When a read fails part way, a
	 * last line says the file is incomplete.
	 *
	 * @param resource $out Writable stream.
	 */
	public function write( $out ): int {
		$columns = array_keys( LegacySchema::COLUMNS );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, $columns, ',', '"', '', "\r\n" );
		$after   = 0;
		$written = 0;
		while ( true ) {
			$rows = $this->legacy->rows_after( $after, self::BATCH );
			if ( null === $rows ) {
				fputcsv( $out, array( self::cell( __( 'Incomplete: the old table could not be read completely.', 'wpv-wml' ) ) ), ',', '"', '', "\r\n" );
				break;
			}
			if ( array() === $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				$cells = array();
				foreach ( $columns as $column ) {
					$cells[] = self::cell( (string) ( $row[ $column ] ?? '' ) );
				}
				fputcsv( $out, $cells, ',', '"', '', "\r\n" );
				$after = (int) ( $row['id'] ?? $after );
				++$written;
			}
			if ( function_exists( 'flush' ) ) {
				flush();
			}
		}

		return $written;
	}

	/**
	 * A cell a spreadsheet will show as text, never run as a formula.
	 *
	 * @param string $value Stored value.
	 */
	public static function cell( string $value ): string {
		return 1 === preg_match( '/^(?:[\t\r]|[ ]*[=+\-@])/', $value ) ? "'" . $value : $value;
	}
}

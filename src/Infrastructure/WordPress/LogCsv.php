<?php
/**
 * CSV export of the email log as it is filtered (Phase 2, 2C, D54).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streams to php://output; no file is written.

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use WPVibes\WPMailLog\Application\Logs\LogList;
use WPVibes\WPMailLog\Application\Logs\LogQuery;
use WPVibes\WPMailLog\Application\Logs\StoredEmail;

/**
 * Streams the rows the Email Logs screen shows for the same search, status
 * tab and filters: new emails, then old rows not copied, newest first. Rows
 * are read in batches, so memory does not grow with the log; nothing is
 * written to disk.
 *
 * By default only the details are exported: date, recipients, subject,
 * status, source, context and failure. The message and headers are added
 * only when the administrator asks for them (D54 A), read one email at a
 * time; a message or header block over LogList::MAX_CELL_BYTES is replaced
 * by a note with its size. At most LIMIT rows go in one file; a last line
 * says when the file was cut short or a read failed.
 *
 * The file holds personal data: only `manage_options` users with a valid
 * nonce get it, and it is sent with no-cache headers. Cells a spreadsheet
 * could run as formulas are made text, as in the old-table export.
 */
final class LogCsv {

	public const ACTION = 'wml_log_csv';

	/**
	 * Most rows in one file.
	 */
	public const LIMIT = 100000;

	/**
	 * Creates the export.
	 *
	 * @param LogList $logs The email list.
	 */
	public function __construct( private readonly LogList $logs ) {}

	/**
	 * Registers the admin-post handler.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'download' ) );
	}

	/**
	 * The export address with its nonce, for the current user; the screen
	 * appends the filters.
	 */
	public static function url(): string {
		// Not wp_nonce_url(): it HTML-escapes the URL, and this one goes into JSON.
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
			wp_die( esc_html__( 'Sorry, you are not allowed to export the email log.', 'wpv-wml' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$params  = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked above by check_admin_referer().
		$params  = is_array( $params ) ? $params : array();
		$content = '1' === ( is_scalar( $params['content'] ?? null ) ? (string) $params['content'] : '' );
		$query   = LogQuery::from_v2( $params );
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="wp-mail-log-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' );
		if ( false !== $out ) {
			$this->write( $out, $query, $content );
			fclose( $out );
		}
		exit;
	}

	/**
	 * Writes the CSV: UTF-8 byte order mark, header row, one row per email.
	 *
	 * @param resource $out     Writable stream.
	 * @param LogQuery $query   Validated query.
	 * @param bool     $content Whether to add the message and headers.
	 * @param int      $limit   Most rows (tests use a small one).
	 * @return int Rows written.
	 */
	public function write( $out, LogQuery $query, bool $content, int $limit = self::LIMIT ): int {
		fwrite( $out, "\xEF\xBB\xBF" );
		$header = array(
			__( 'Date', 'wpv-wml' ),
			__( 'Recipients', 'wpv-wml' ),
			__( 'Subject', 'wpv-wml' ),
			__( 'Status', 'wpv-wml' ),
			__( 'Source', 'wpv-wml' ),
			__( 'Context', 'wpv-wml' ),
			__( 'Failure', 'wpv-wml' ),
		);
		if ( $content ) {
			$header[] = __( 'Message', 'wpv-wml' );
			$header[] = __( 'Headers', 'wpv-wml' );
		}
		self::line( $out, $header );

		$result = $this->logs->export(
			$query,
			function ( array $row, string $type ) use ( $out, $content ): void {
				self::line( $out, 'old' === $type ? self::old_cells( $row, $content ) : self::email_cells( $row, $content ) );
			},
			$limit,
			$content
		);
		if ( ! $result['complete'] ) {
			self::line( $out, array( __( 'Incomplete: the email log could not be read completely.', 'wpv-wml' ) ) );
		} elseif ( $result['more'] ) {
			self::line(
				$out,
				array(
					sprintf(
						/* translators: %s: maximum number of rows in one file. */
						__( 'Cut short: one file holds at most %s emails. Narrow the filters to export the rest.', 'wpv-wml' ),
						number_format_i18n( $limit )
					),
				)
			);
		}

		return $result['written'];
	}

	/**
	 * Cells of a new email, in the words the Email Logs screen uses.
	 *
	 * @param array<string, mixed> $row     Row with its `marks`.
	 * @param bool                 $content Whether to add the message and headers.
	 * @return list<string>
	 */
	private static function email_cells( array $row, bool $content ): array {
		$email   = StoredEmail::from_row( $row );
		$marks   = is_array( $row['marks'] ?? null ) ? $row['marks'] : array();
		$failed  = is_array( $marks['failed'] ?? null ) ? $marks['failed'] : null;
		$request = is_array( $marks['request'] ?? null ) ? $marks['request'] : null;
		$count   = is_numeric( $request['failures'] ?? null ) ? (int) $request['failures'] : 0;

		$failure = '';
		if ( null !== $failed ) {
			$status  = __( 'Failed', 'wpv-wml' );
			$code    = is_string( $failed['code'] ?? null ) ? $failed['code'] : '';
			$failure = sprintf(
				/* translators: 1: failure description, 2: failure code, 3: date and time. */
				__( '%1$s (%2$s) at %3$s', 'wpv-wml' ),
				self::failure_label( $code ),
				$code,
				get_date_from_gmt( is_string( $failed['failed_gmt'] ?? null ) ? $failed['failed_gmt'] : '', 'Y-m-d H:i:s' )
			);
		} elseif ( null !== $request ) {
			$status  = __( 'Failure in request', 'wpv-wml' );
			$failure = sprintf(
				/* translators: %d: number of failures. */
				_n( '%d mail failure in the same request; it cannot be tied to this email.', '%d mail failures in the same request; they cannot be tied to this email.', $count, 'wpv-wml' ),
				$count
			);
		} else {
			$status = __( 'Logged', 'wpv-wml' );
		}
		if ( 'test' === ( $row['origin'] ?? null ) ) {
			/* translators: %s: the email's status, such as Logged. */
			$status = sprintf( __( '%s (test email)', 'wpv-wml' ), $status );
		}

		$cells = array(
			get_date_from_gmt( $email->created_gmt, 'Y-m-d H:i:s' ),
			implode( ', ', $email->recipients ),
			$email->subject,
			$status,
			self::source( is_string( $row['source_type'] ?? null ) ? $row['source_type'] : '', is_string( $row['source_slug'] ?? null ) ? $row['source_slug'] : '' ),
			self::context( is_string( $row['context'] ?? null ) ? $row['context'] : '' ),
			$failure,
		);
		if ( $content && null !== $email->not_logged ) {
			$note    = __( 'Content not logged (privacy rule)', 'wpv-wml' );
			$cells[] = $note;
			$cells[] = $note;
		} elseif ( $content ) {
			$cells[] = is_string( $row['message_note'] ?? null ) ? $row['message_note'] : $email->message;
			$cells[] = is_string( $row['headers_note'] ?? null ) ? $row['headers_note'] : implode( "\n", $email->headers );
		}

		return $cells;
	}

	/**
	 * Cells of an old row, as stored by v1.1.6, which recorded no status,
	 * source or context.
	 *
	 * @param array<string, mixed> $row     Old row.
	 * @param bool                 $content Whether to add the message and headers.
	 * @return list<string>
	 */
	private static function old_cells( array $row, bool $content ): array {
		$cells = array(
			is_scalar( $row['sent_date'] ?? null ) ? (string) $row['sent_date'] : '',
			is_scalar( $row['to_email'] ?? null ) ? (string) $row['to_email'] : '',
			is_scalar( $row['subject'] ?? null ) ? (string) $row['subject'] : '',
			__( 'Not tracked (old table)', 'wpv-wml' ),
			__( 'Not tracked', 'wpv-wml' ),
			__( 'Not tracked', 'wpv-wml' ),
			'',
		);
		if ( $content ) {
			$cells[] = is_string( $row['message_note'] ?? null ) ? $row['message_note'] : ( is_scalar( $row['message'] ?? null ) ? (string) $row['message'] : '' );
			$cells[] = is_string( $row['headers_note'] ?? null ) ? $row['headers_note'] : ( is_scalar( $row['headers'] ?? null ) ? (string) $row['headers'] : '' );
		}

		return $cells;
	}

	/**
	 * The sender as the screen names it.
	 *
	 * @param string $type Source type.
	 * @param string $slug Source slug.
	 */
	private static function source( string $type, string $slug ): string {
		if ( 'core' === $type ) {
			return __( 'WordPress core', 'wpv-wml' );
		}
		if ( '' === $slug ) {
			return __( 'Unknown', 'wpv-wml' );
		}

		return match ( $type ) {
			/* translators: %s: plugin folder name. */
			'plugin'    => sprintf( __( 'Plugin: %s', 'wpv-wml' ), $slug ),
			/* translators: %s: must-use plugin file or folder name. */
			'mu-plugin' => sprintf( __( 'Must-use plugin: %s', 'wpv-wml' ), $slug ),
			/* translators: %s: theme folder name. */
			'theme'     => sprintf( __( 'Theme: %s', 'wpv-wml' ), $slug ),
			default     => $slug,
		};
	}

	/**
	 * Where the sending request ran, as the screen names it.
	 *
	 * @param string $context Stored context.
	 */
	private static function context( string $context ): string {
		return match ( $context ) {
			''         => __( 'Not tracked', 'wpv-wml' ),
			'cli'      => __( 'WP-CLI', 'wpv-wml' ),
			'cron'     => __( 'Scheduled task (cron)', 'wpv-wml' ),
			'rest'     => __( 'REST API', 'wpv-wml' ),
			'ajax'     => __( 'Ajax', 'wpv-wml' ),
			'admin'    => __( 'Admin screen', 'wpv-wml' ),
			'frontend' => __( 'Site front end', 'wpv-wml' ),
			default    => $context,
		};
	}

	/**
	 * A readable name for a stored failure code, as the screen shows it.
	 *
	 * @param string $code Stored code.
	 */
	private static function failure_label( string $code ): string {
		return match ( $code ) {
			'phpmailer_0'    => __( 'Mail library error', 'wpv-wml' ),
			'phpmailer_1'    => __( 'Mail library error, sending continued', 'wpv-wml' ),
			'phpmailer_2'    => __( 'Critical mail library error', 'wpv-wml' ),
			'wp_mail_failed' => __( 'WordPress mail failure', 'wpv-wml' ),
			default          => __( 'Mail failure reported by another plugin', 'wpv-wml' ),
		};
	}

	/**
	 * Writes one CSV line with every cell made safe for spreadsheets.
	 *
	 * @param resource $out   Writable stream.
	 * @param string[] $cells Cells.
	 */
	private static function line( $out, array $cells ): void {
		fputcsv( $out, array_map( array( OldLogCsv::class, 'cell' ), $cells ), ',', '"', '', "\r\n" );
	}
}

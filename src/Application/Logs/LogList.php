<?php
/**
 * The v2 email list: new emails, then old rows that were not copied (D35 B).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Logs;

use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\FailureStore;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;

/**
 * Pages over `wml_emails` (newest first by `created_gmt DESC, email_id DESC`),
 * then over the old rows that were not copied (newest first by `id`). With N
 * matching new emails, a page at offset o reads rows o… of the new part and,
 * when that is short, fills up from the old part at offset max(0, o − N).
 * Each page reads at most one page from each table.
 *
 * Failures are linked to emails only by their request (D38): an email whose
 * call number equals a failure's open call gets the Failed label; every other
 * failure of a request that still has emails gives each of them a request
 * marker.
 */
final class LogList {

	/**
	 * Transient holding the unfiltered number of old rows not copied, with its fingerprint.
	 */
	public const OLD_TOTAL_CACHE = 'wml_old_log_total';

	/**
	 * Creates the list.
	 *
	 * @param EmailRepository       $emails   Email table.
	 * @param LegacyEntryRepository $legacy   Old table, read-only.
	 * @param FailureStore          $failures Observed failures.
	 */
	public function __construct(
		private readonly EmailRepository $emails,
		private readonly LegacyEntryRepository $legacy,
		private readonly FailureStore $failures,
	) {}

	/**
	 * One page of the list.
	 *
	 * @param LogQuery $query Validated v2 query.
	 * When the email table cannot be read (for example its provisioning has
	 * not succeeded yet), the new part is empty and the old part is listed in
	 * full: no row can have been copied into a table that cannot be read.
	 *
	 * @return array{emails: list<array<string, mixed>>, marks: array<int, array{failed: array{code: string, failed_gmt: string}|null, request: array{request_id: string, failures: int, emails: int}|null}>, old: list<array<string, string|null>>, total_new: int, total_old: int, new_available: bool, old_available: bool}|null
	 *         Null when neither table can be read.
	 */
	public function page( LogQuery $query ): ?array {
		$failures  = $this->failures->newest();
		$requests  = array_values( array_unique( array_column( $failures, 'request_id' ) ) );
		$offset    = $query->page_size * $query->page_index;
		$total_new = $this->emails->count( $query, $requests );
		$emails    = null !== $total_new && $offset < $total_new ? $this->emails->summaries( $query, $offset, $query->page_size, $requests ) : array();

		$old           = array();
		$total_old     = 0;
		$old_available = $this->legacy->exists();
		if ( $old_available && $query->includes_old_log() ) {
			$copied     = null === $total_new ? 0 : $this->emails->copied();
			$copies     = null !== $copied && $copied > 0;
			$old_offset = max( 0, $offset - (int) $total_new );
			$room       = $query->page_size - count( $emails );
			$total_old  = $query->narrowed() ? $this->legacy->count_uncopied( $query, $copies ) : $this->old_total( $copied, false );
			if ( $room > 0 ) {
				// Always read the page: a cached total never decides which rows are shown.
				$old = $this->legacy->uncopied( $query, $old_offset, $room, $copies ) ?? array();
				if ( ! $query->narrowed() && null !== $total_old && count( $old ) !== min( $room, max( 0, $total_old - $old_offset ) ) ) {
					$total_old = $this->old_total( $copied, true ); // The page disagrees with the cache: recount now.
				}
			}
			$total_old = $total_old ?? 0;
			if ( array() !== $old ) {
				$total_old = max( $total_old, $old_offset + count( $old ) ); // Rows actually reached; an empty page proves nothing.
			}
		}
		if ( null === $total_new && ! $old_available ) {
			return null;
		}

		return array(
			'emails'        => $emails,
			'marks'         => $this->marks( $emails, $failures ),
			'old'           => $old,
			'total_new'     => (int) $total_new,
			'total_old'     => $total_old,
			'new_available' => null !== $total_new,
			'old_available' => $old_available,
		);
	}

	/**
	 * One email with its body and failure marks, or null.
	 *
	 * @param int $email_id Email ID.
	 * @return array{email: array<string, mixed>, marks: array{failed: array{code: string, failed_gmt: string}|null, request: array{request_id: string, failures: int, emails: int}|null}}|null
	 */
	public function email( int $email_id ): ?array {
		$row = $this->emails->detail( $email_id );
		if ( null === $row ) {
			return null;
		}
		$marks = $this->marks( array( $row ), $this->failures->newest() );

		return array(
			'email' => $row,
			'marks' => $marks[ $email_id ] ?? array(
				'failed'  => null,
				'request' => null,
			),
		);
	}

	/**
	 * One old row that was not copied, with its body, or null.
	 *
	 * @param int $id Old ID.
	 * @return array<string, string|null>|null
	 */
	public function old_entry( int $id ): ?array {
		if ( ! $this->legacy->exists() ) {
			return null;
		}
		$copied = $this->emails->copied(); // Null when the email table cannot be read: nothing can count as copied.

		return $this->legacy->find_uncopied( $id, null !== $copied && $copied > 0 );
	}

	/**
	 * The newest stored failures (D26, D32), each with its request's email
	 * count and the email it labels, if any (D38).
	 *
	 * @return list<array{failure_id: int, failure_code: string, failed_gmt: string, request_id: string, open_call: int, emails: int, labelled: int|null}>
	 */
	public function failures(): array {
		$failures = $this->failures->newest();
		$requests = array_values( array_unique( array_column( $failures, 'request_id' ) ) );
		$sizes    = $this->emails->request_sizes( $requests );
		$calls    = $this->emails->calls( $requests, array_column( $failures, 'open_call' ) );

		$out = array();
		foreach ( $failures as $failure ) {
			$failure['emails']   = $sizes[ $failure['request_id'] ] ?? 0;
			$failure['labelled'] = $calls[ $failure['request_id'] ][ $failure['open_call'] ] ?? null;
			$out[]               = $failure;
		}

		return $out;
	}

	/**
	 * Failure marks for emails, keyed by email ID; emails without one are left out.
	 *
	 * @param list<array<string, mixed>>                                                                                 $emails   Email rows with email_id, request_id and call_no.
	 * @param list<array{failure_id: int, failure_code: string, failed_gmt: string, request_id: string, open_call: int}> $failures Newest first.
	 * @return array<int, array{failed: array{code: string, failed_gmt: string}|null, request: array{request_id: string, failures: int, emails: int}|null}>
	 */
	private function marks( array $emails, array $failures ): array {
		$by_request = array();
		foreach ( $failures as $failure ) {
			if ( '' !== $failure['request_id'] ) {
				$by_request[ $failure['request_id'] ][] = $failure;
			}
		}
		$requests = array();
		foreach ( $emails as $email ) {
			$request = is_string( $email['request_id'] ?? null ) ? $email['request_id'] : '';
			if ( isset( $by_request[ $request ] ) ) {
				$requests[ $request ] = true;
			}
		}
		if ( array() === $requests ) {
			return array();
		}
		$requests = array_map( 'strval', array_keys( $requests ) );
		$sizes    = $this->emails->request_sizes( $requests );
		$open     = array();
		foreach ( $requests as $request ) {
			$open = array_merge( $open, array_column( $by_request[ $request ], 'open_call' ) );
		}
		$calls = $this->emails->calls( $requests, $open );

		$labels    = array();
		$unmatched = array();
		foreach ( $requests as $request ) {
			$unmatched[ $request ] = 0;
			foreach ( $by_request[ $request ] as $failure ) {
				$email_id = $failure['open_call'] > 0 ? ( $calls[ $request ][ $failure['open_call'] ] ?? null ) : null;
				if ( null === $email_id ) {
					++$unmatched[ $request ];
				} elseif ( ! isset( $labels[ $email_id ] ) ) {
					$labels[ $email_id ] = array(
						'code'       => $failure['failure_code'],
						'failed_gmt' => $failure['failed_gmt'],
					); // Newest failure of that call.
				}
			}
		}

		$marks = array();
		foreach ( $emails as $email ) {
			$email_id = is_numeric( $email['email_id'] ?? null ) ? (int) $email['email_id'] : 0;
			$request  = is_string( $email['request_id'] ?? null ) ? $email['request_id'] : '';
			if ( ! isset( $unmatched[ $request ] ) ) {
				continue;
			}
			$marks[ $email_id ] = array(
				'failed'  => $labels[ $email_id ] ?? null,
				'request' => $unmatched[ $request ] > 0 ? array(
					'request_id' => $request,
					'failures'   => $unmatched[ $request ],
					'emails'     => $sizes[ $request ] ?? 0,
				) : null,
			);
		}

		return $marks;
	}

	/**
	 * The unfiltered number of old rows not copied, counted once and cached (D35).
	 *
	 * The cache only sets the total; it never decides which rows a page shows.
	 * It is keyed by the old table's highest ID and the number of copied rows,
	 * so a copy, a delete of a copied record, or old rows written during a
	 * downgrade recount it. It is also recounted as soon as a page of the old
	 * part disagrees with it (for example a restored row with a reused ID and
	 * different content), cleared on activation, and expires after an hour.
	 *
	 * @param int|null $copied Number of copied rows, or null when unknown.
	 * @param bool     $fresh  Whether to ignore the cached value.
	 */
	private function old_total( ?int $copied, bool $fresh ): ?int {
		$max = $this->legacy->max_id();
		if ( null === $max ) {
			return null;
		}
		if ( null === $copied ) {
			return $this->legacy->count_uncopied( LogQuery::from_v2( array() ), false ); // As page(): nothing counts as copied.
		}
		$fingerprint = $max . ':' . $copied;
		$cached      = get_transient( self::OLD_TOTAL_CACHE );
		if ( ! $fresh && is_array( $cached ) && ( $cached['fingerprint'] ?? null ) === $fingerprint && is_int( $cached['total'] ?? null ) ) {
			return $cached['total'];
		}
		$total = $this->legacy->count_uncopied( LogQuery::from_v2( array() ), $copied > 0 );
		if ( null !== $total ) {
			set_transient(
				self::OLD_TOTAL_CACHE,
				array(
					'fingerprint' => $fingerprint,
					'total'       => $total,
				),
				HOUR_IN_SECONDS
			);
		}

		return $total;
	}
}

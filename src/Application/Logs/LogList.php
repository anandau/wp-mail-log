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
	 * Transient holding the number of emails and of copied old rows up to an email ID.
	 */
	public const NEW_TOTAL_CACHE = 'wml_email_totals';

	/**
	 * IDs below the cached highest ID that every read recounts.
	 */
	private const RECOUNT_WINDOW = 1000;

	/**
	 * Badge sets when the query needs none.
	 */
	private const NO_SETS = array(
		'failed'    => array(),
		'unmatched' => array(),
	);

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
		$failures = $this->failures->newest();
		$requests = array_values( array_unique( array_column( $failures, 'request_id' ) ) );
		$sets     = $query->uses_failures() ? $this->failure_sets( $failures ) : self::NO_SETS;
		$failed   = $sets['failed'];
		$offset   = $query->page_size * $query->page_index;
		$totals   = $this->new_totals( false );
		$exact    = false;
		if ( ! $query->narrowed() && null !== $totals && $offset + $query->page_size > $totals['total'] ) {
			// The page reaches the cached end of the new part, so it may hold old
			// rows: the boundary between the parts must be exact (review round 1 F1).
			$totals = $this->new_totals( true );
			$exact  = true;
		}
		$cached = ! $query->narrowed() && null !== $totals;
		if ( ! $query->includes_new() ) {
			// The old-log status lists only old rows (D45): no new email is counted
			// or read; the table is only probed, so an unreadable one still shows.
			$total_new = null === $this->emails->max_id() ? null : 0;
		} else {
			$total_new = $cached ? $totals['total'] : $this->emails->count( $query, $requests, $failed, $sets['unmatched'] );
		}
		$emails = null !== $total_new && $offset < $total_new ? $this->emails->summaries( $query, $offset, $query->page_size, $requests, $failed, $sets['unmatched'] ) : array();
		if ( $cached && ! $exact && count( $emails ) !== min( $query->page_size, max( 0, (int) $total_new - $offset ) ) ) {
			$totals    = $this->new_totals( true ); // The page disagrees with the cache: recount now.
			$total_new = null === $totals ? $this->emails->count( $query, $requests, $failed, $sets['unmatched'] ) : $totals['total'];
		}
		if ( null !== $total_new && array() !== $emails ) {
			$total_new = max( $total_new, $offset + count( $emails ) );
		}

		$old           = array();
		$total_old     = 0;
		$old_available = $this->legacy->exists();
		$search_old    = $old_available && $query->includes_old_log();
		$copied        = null;
		$remaining     = null;
		if ( $search_old ) {
			$copied = null === $total_new ? 0 : ( null === $totals ? $this->emails->copied() : $totals['copied'] );
			// D59: once every old row has its copy, filtered lists (search, filters,
			// statuses) do not search the old table. The count is cached by old max
			// ID and copied count, so deleting a copy (or 1.1.6 logging again)
			// recounts it; the unfiltered list still reads old rows and recounts
			// when its page disagrees (a row restored with other content).
			$remaining  = $this->old_total( $copied, false );
			$search_old = ! $query->narrowed() || 0 !== $remaining;
		}
		if ( $search_old ) {
			$copies     = null !== $copied && $copied > 0;
			$old_offset = max( 0, $offset - (int) $total_new );
			$room       = $query->page_size - count( $emails );
			$total_old  = $query->narrowed() ? $this->legacy->count_uncopied( $query, $copies ) : $remaining;
			if ( $room > 0 ) {
				// Always read the page here: past D59, a cached total never decides which rows are shown.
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
	 * Largest message or header block, in bytes, the export reads into one
	 * cell; a larger one is replaced by a note with its size, so one huge
	 * email cannot exhaust PHP's memory.
	 */
	public const MAX_CELL_BYTES = 16777216;

	/**
	 * Reads every row the query matches, in list order, for the CSV export
	 * (Phase 2, 2C): new emails, then old rows that were not copied, in
	 * batches, handing each row to $emit. New emails come with the same
	 * failure marks the list shows.
	 *
	 * The export is bounded by the highest email ID when it starts: later
	 * emails are left out, and an old row counts as copied only when its copy
	 * is within that bound, so a row migrated during the export still appears
	 * once. Batches hold only the listed fields; with $content each email's
	 * message and headers are read on their own, one at a time.
	 *
	 * Every read that decides what belongs in the file must succeed. When the
	 * email table's or the old table's presence, the highest email ID or the
	 * number of copied rows cannot be read, nothing is emitted and the result
	 * is incomplete; a table that does not exist is simply left out.
	 *
	 * @param LogQuery $query    Validated v2 query; paging is ignored.
	 * @param callable $emit     Receives each row and its type, `email` or `old`.
	 * @param int      $limit    Most rows to emit.
	 * @param bool     $content  Whether rows carry `message` and `headers`.
	 * @param int      $batch    Rows read per query.
	 * @param int      $max_cell Largest message or header block read, in bytes (tests use a small one).
	 * @return array{written: int, complete: bool, more: bool} Rows emitted; false complete when a read failed; true more when rows beyond the limit match.
	 *
	 * @phpstan-param callable(array<string, mixed>, string): void $emit
	 */
	public function export( LogQuery $query, callable $emit, int $limit, bool $content, int $batch = 500, int $max_cell = self::MAX_CELL_BYTES ): array {
		$written    = 0;
		$batch      = max( 1, $batch );
		$incomplete = array(
			'written'  => 0,
			'complete' => false,
			'more'     => false,
		);

		$new_table = $this->emails->presence();
		$old_table = $query->includes_old_log() ? $this->legacy->presence() : false;
		if ( null === $new_table || null === $old_table ) {
			return $incomplete;
		}
		$max_id = $new_table ? $this->emails->max_id() : null;
		$copied = $new_table && $old_table ? $this->emails->copied() : 0;
		if ( ( $new_table && null === $max_id ) || null === $copied ) {
			return $incomplete;
		}

		$failures = $this->failures->newest();
		$requests = array_values( array_unique( array_column( $failures, 'request_id' ) ) );
		$sets     = $query->uses_failures() ? $this->failure_sets( $failures ) : self::NO_SETS;
		$failed   = $sets['failed'];

		if ( null !== $max_id && $query->includes_new() ) {
			$after = null;
			while ( true ) {
				$rows = $this->emails->export_batch( $query, $max_id, $after, min( $batch, $limit - $written + 1 ), $requests, $failed, $content, $sets['unmatched'] );
				if ( null === $rows ) {
					return array( 'written' => $written ) + $incomplete;
				}
				if ( array() === $rows ) {
					break;
				}
				$marks = $this->marks( $rows, $failures );
				foreach ( $rows as $row ) {
					if ( $written >= $limit ) {
						return array(
							'written'  => $written,
							'complete' => true,
							'more'     => true,
						);
					}
					$email_id = is_numeric( $row['email_id'] ?? null ) ? (int) $row['email_id'] : 0;
					$after    = array( is_string( $row['created_gmt'] ?? null ) ? $row['created_gmt'] : '', $email_id );
					if ( $content ) {
						$payload = self::sized( $row, fn( bool $message, bool $headers ) => $this->emails->payload( $email_id, $message, $headers ), $max_cell );
						if ( null === $payload ) {
							return array( 'written' => $written ) + $incomplete;
						}
						if ( false === $payload ) {
							continue; // Deleted since the batch was read: the list no longer shows it either.
						}
						$row = array_merge( $row, $payload );
					}
					$row['marks'] = $marks[ $email_id ] ?? array(
						'failed'  => null,
						'request' => null,
					);
					$emit( $row, 'email' );
					unset( $row, $payload );
					++$written;
				}
			}
		}

		if ( $old_table ) {
			$through = null !== $max_id && $copied > 0 ? $max_id : null;
			$before  = PHP_INT_MAX;
			while ( true ) {
				$rows = $this->legacy->export_batch( $query, $before, min( $batch, $limit - $written + 1 ), $through, $content );
				if ( null === $rows ) {
					return array( 'written' => $written ) + $incomplete;
				}
				if ( array() === $rows ) {
					break;
				}
				foreach ( $rows as $row ) {
					if ( $written >= $limit ) {
						return array(
							'written'  => $written,
							'complete' => true,
							'more'     => true,
						);
					}
					$id     = (int) ( $row['id'] ?? 0 );
					$before = $id;
					if ( $content ) {
						$payload = self::sized( $row, fn( bool $message, bool $headers ) => $this->legacy->payload( $id, $message, $headers ), $max_cell );
						if ( null === $payload ) {
							return array( 'written' => $written ) + $incomplete;
						}
						if ( false === $payload ) {
							continue;
						}
						$row = array_merge( $row, $payload );
					}
					$emit( $row, 'old' );
					unset( $row, $payload );
					++$written;
				}
			}
		}

		return array(
			'written'  => $written,
			'complete' => true,
			'more'     => false,
		);
	}

	/**
	 * One row's content. A field larger than $max_cell bytes is not read: its
	 * `message_note` or `headers_note` says why, with its size, and the field
	 * comes back empty.
	 *
	 * @param array<string, mixed> $row      Batch row with `message_bytes` and `headers_bytes`.
	 * @param callable             $read     Reads the content: (with message, with headers).
	 * @param int                  $max_cell Largest field read, in bytes.
	 * @return array<string, string>|false|null `message`, `headers` and any notes; false or null as the payload readers.
	 *
	 * @phpstan-param callable(bool, bool): (array{message: string, headers: string}|false|null) $read
	 */
	private static function sized( array $row, callable $read, int $max_cell ): array|false|null {
		$notes = array();
		foreach ( array( 'message', 'headers' ) as $field ) {
			$bytes = is_numeric( $row[ $field . '_bytes' ] ?? null ) ? (int) $row[ $field . '_bytes' ] : 0;
			if ( $bytes > $max_cell ) {
				$notes[ $field . '_note' ] = sprintf(
					/* translators: 1: size in bytes, 2: limit in bytes. */
					__( '[Not exported: %1$s bytes, over the %2$s-byte limit for one cell.]', 'wpv-wml' ),
					number_format_i18n( $bytes ),
					number_format_i18n( $max_cell )
				);
			}
		}
		$payload = $read( ! isset( $notes['message_note'] ), ! isset( $notes['headers_note'] ) );
		if ( ! is_array( $payload ) ) {
			return $payload;
		}

		return $payload + $notes;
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
	 * Sources an email in the log can have, for the Source filter's list
	 * (D65): WordPress core, Unknown, every installed plugin, must-use plugin
	 * and theme, and any other source among the newest emails (a plugin
	 * removed since), as `type:slug` values sorted by type, then slug.
	 *
	 * @param list<array{type: string, slug: string}> $installed Installed plugins, must-use plugins and themes.
	 * @return list<array{type: string, slug: string}>
	 */
	public function sources( array $installed ): array {
		$all = array(
			'core:wordpress' => array(
				'type' => 'core',
				'slug' => 'wordpress',
			),
			'unknown:'       => array(
				'type' => 'unknown',
				'slug' => '',
			),
		);
		foreach ( array_merge( $installed, $this->emails->recent_sources() ?? array() ) as $source ) {
			if ( LogQuery::valid_source( $source['type'] . ':' . $source['slug'] ) ) {
				$all[ $source['type'] . ':' . $source['slug'] ] = $source;
			}
		}
		$order = array_flip( LogQuery::SOURCE_TYPES );
		$list  = array_values( $all );
		usort( $list, static fn( array $a, array $b ): int => array( $order[ $a['type'] ], $a['slug'] ) <=> array( $order[ $b['type'] ], $b['slug'] ) );

		return $list;
	}

	/**
	 * The badge sets of the newest failures, resolved as marks() resolves
	 * them (D38): `failed`, the emails whose call was open when a failure
	 * happened (the Failed label); `unmatched`, the requests with a failure no
	 * email of theirs carries (a marker with no open call, or a call that was
	 * not logged or was deleted), whose other emails show Failure in request.
	 *
	 * @param list<array{failure_id: int, failure_code: string, failed_gmt: string, request_id: string, open_call: int}> $failures Newest first.
	 * @return array{failed: list<int>, unmatched: list<string>}
	 */
	private function failure_sets( array $failures ): array {
		$named = array_values( array_filter( $failures, static fn( array $failure ): bool => '' !== $failure['request_id'] ) );
		if ( array() === $named ) {
			return self::NO_SETS;
		}
		$calls     = $this->emails->calls( array_values( array_unique( array_column( $named, 'request_id' ) ) ), array_values( array_filter( array_column( $named, 'open_call' ), static fn( int $call ): bool => $call > 0 ) ) );
		$ids       = array();
		$unmatched = array();
		foreach ( $named as $failure ) {
			$email_id = $failure['open_call'] > 0 ? ( $calls[ $failure['request_id'] ][ $failure['open_call'] ] ?? null ) : null;
			if ( null === $email_id ) {
				$unmatched[ $failure['request_id'] ] = $failure['request_id'];
			} else {
				$ids[ $email_id ] = $email_id;
			}
		}

		return array(
			'failed'    => array_values( $ids ),
			'unmatched' => array_values( $unmatched ),
		);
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
	 * The number of emails and of copied old rows, counted once and then kept
	 * current from IDs near and above the cached highest ID (1D-2: the full
	 * count takes seconds at a million emails).
	 *
	 * Emails only grow by new IDs. Each read recounts the last RECOUNT_WINDOW
	 * IDs up to the cached highest ID as well as every ID above it, in one
	 * primary-key range, so an email whose ID was allocated before the count
	 * but committed after it (a slow transaction) is still counted, as is any
	 * change inside the window. The one delete path (DeleteService) and
	 * activation clear the cache, and it is recounted after an hour.
	 *
	 * The cache never decides which rows a page shows. A page that reaches the
	 * cached end of the new part, and so may hold old rows, is placed from a
	 * fresh count; a page inside it recounts when it shows fewer emails than
	 * the cached total promises. A late commit further below the cached
	 * highest ID than the window, or a removal outside the plugin, can make
	 * the total reported on a page inside the new part briefly wrong, but
	 * never hides an email or moves the boundary to the old rows.
	 *
	 * @param bool $fresh Whether to ignore the cached value.
	 * @return array{total: int, copied: int}|null Null on a database error.
	 */
	private function new_totals( bool $fresh ): ?array {
		$max = $this->emails->max_id();
		if ( null === $max ) {
			return null;
		}
		$now    = time();
		$stored = get_transient( self::NEW_TOTAL_CACHE );
		$cached = $fresh ? null : self::cached_totals( $stored );
		if ( null !== $cached && $cached['max'] <= $max && $cached['until'] > $now ) {
			$recount = $this->emails->totals( max( 0, $cached['max'] - self::RECOUNT_WINDOW ), $max, max( 0, $max - self::RECOUNT_WINDOW ) );
			if ( null === $recount ) {
				return null;
			}
			$total  = $cached['total'] - $cached['window_total'] + $recount['total'];
			$copied = $cached['copied'] - $cached['window_copied'] + $recount['copied'];
			$until  = $cached['until'];
		} else {
			$recount = $this->emails->totals( 0, $max, max( 0, $max - self::RECOUNT_WINDOW ) );
			if ( null === $recount ) {
				return null;
			}
			$total  = $recount['total'];
			$copied = $recount['copied'];
			$until  = $now + HOUR_IN_SECONDS;
		}
		$value = array(
			'max'           => $max,
			'total'         => $total,
			'copied'        => $copied,
			'window_total'  => $recount['window_total'],
			'window_copied' => $recount['window_copied'],
			'until'         => $until,
		);
		if ( $value !== $stored ) {
			set_transient( self::NEW_TOTAL_CACHE, $value, max( 1, $until - $now ) );
		}

		return array(
			'total'  => $total,
			'copied' => $copied,
		);
	}

	/**
	 * The stored totals when every value is an integer, else null.
	 *
	 * @param mixed $stored Transient value.
	 * @return array<string, int>|null
	 */
	private static function cached_totals( mixed $stored ): ?array {
		if ( ! is_array( $stored ) ) {
			return null;
		}
		$cached = array();
		foreach ( array( 'max', 'total', 'copied', 'window_total', 'window_copied', 'until' ) as $key ) {
			if ( ! is_int( $stored[ $key ] ?? null ) ) {
				return null;
			}
			$cached[ $key ] = $stored[ $key ];
		}

		return $cached;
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

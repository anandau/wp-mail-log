<?php
/**
 * Deletes emails from the primary table, for v1 and v2.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Logs;

use WPVibes\WPMailLog\Application\Migration\OldLogOverview;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\ForwardUploads;
use WPVibes\WPMailLog\Infrastructure\WordPress\ReplayStore;

/**
 * The one delete path of both APIs. Only `wml_emails` rows are deleted; the
 * old table is never written (D35). Deleting a copied record makes its old
 * row count as not copied again while the old table exists; the old-log
 * total notices that through its fingerprint ({@see LogList}), and the
 * old-log screen's cached numbers are cleared so it does not keep saying
 * every old email is in the new log.
 *
 * Files kept with forwarded emails (D64) go with their email: each folder
 * belongs to one email, so its folders are read and noted with its ID before
 * the delete, and removed after it once that email is gone. When the paths
 * cannot be read or noted nothing is deleted, so no file is ever left without
 * an email or a note; a failed check leaves the note for the hourly sweep.
 *
 * Resend history (2F, D56) is deleted first: the emails' UUIDs are read, the
 * history rows naming them are deleted, and only then the emails. When
 * either history step fails nothing is deleted and the caller gets an error,
 * so a plugin-requested delete never leaves history naming a deleted email.
 * If the email delete then fails, those emails merely lose their history.
 */
final class DeleteService {

	/**
	 * Creates the service.
	 *
	 * @param EmailRepository     $emails    Email table.
	 * @param ReplayStore|null    $replays   Resend history.
	 * @param ForwardUploads|null $forwarded Files kept with forwarded emails (D64), removed with the last email naming them.
	 */
	public function __construct(
		private readonly EmailRepository $emails,
		private readonly ?ReplayStore $replays = null,
		private readonly ?ForwardUploads $forwarded = null,
	) {}

	/**
	 * Deletes the emails with these IDs, all at most $max.
	 *
	 * @param int[] $ids Email IDs.
	 * @param int   $max Largest email ID that may be deleted.
	 * @return int|null Number deleted, or null on a database error.
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function delete( array $ids, int $max ): ?int {
		if ( array() === $ids ) {
			return 0;
		}

		if ( null !== $this->replays ) {
			$uuids = $this->emails->uuids( array_values( array_filter( $ids, static fn( int $id ): bool => $id <= $max ) ) );
			if ( null === $uuids || null === $this->replays->forget( array_values( $uuids ) ) ) {
				return null; // History could not be cleared: delete nothing.
			}
		}
		$owners = array();
		if ( null !== $this->forwarded ) {
			$paths = $this->emails->attachment_paths( array_values( array_filter( $ids, static fn( int $id ): bool => $id <= $max ) ) );
			if ( null === $paths ) {
				return null; // The files could not be read: delete nothing.
			}
			foreach ( $paths as $email_id => $list ) {
				foreach ( ForwardUploads::tokens_in( $list ) as $token ) {
					$owners[ $token ] = $email_id;
				}
			}
			if ( ! $this->forwarded->note_owners( $owners ) ) {
				return null; // The files could not be noted: delete nothing.
			}
		}
		$deleted = $this->emails->delete( $ids, $max );
		if ( null !== $this->forwarded && array() !== $owners ) {
			$this->forwarded->remove_orphans( $owners ); // On a database error the notes stay for the hourly sweep.
		}
		delete_transient( LogList::NEW_TOTAL_CACHE ); // Recount: the cached totals only grow by new IDs.
		// A deleted copy counts as not copied again; also after a partial failure.
		delete_transient( OldLogOverview::CACHE );

		return $deleted;
	}
}

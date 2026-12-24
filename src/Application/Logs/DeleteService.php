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
 * Files uploaded with a forward (D64) go with the last email naming them:
 * their folders are read before the delete and removed after it unless
 * another email still names them. When the paths cannot be read the files
 * stay; a file is never removed while an email needs it.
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
		$tokens = array();
		if ( null !== $this->forwarded ) {
			foreach ( $this->emails->attachment_paths( array_values( array_filter( $ids, static fn( int $id ): bool => $id <= $max ) ) ) ?? array() as $path ) {
				$token = $this->forwarded->token_of( $path );
				if ( null !== $token ) {
					$tokens[] = $token;
				}
			}
		}
		$deleted = $this->emails->delete( $ids, $max );
		if ( null !== $this->forwarded && array() !== $tokens ) {
			// A file another email still names (a resend of the forward) stays.
			$this->forwarded->release( $tokens );
		}
		delete_transient( LogList::NEW_TOTAL_CACHE ); // Recount: the cached totals only grow by new IDs.
		// A deleted copy counts as not copied again; also after a partial failure.
		delete_transient( OldLogOverview::CACHE );

		return $deleted;
	}
}

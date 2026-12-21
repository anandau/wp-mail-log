<?php
/**
 * Resend and forward history (Phase 2, 2F, D56).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Replay;

use Throwable;
use WPVibes\WPMailLog\Application\Capture\CaptureTag;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\ReplayStore;

/**
 * Records each resend and forward, and reads an email's history.
 *
 * The new email is found as the test email is (CaptureTag): the capture of
 * the resend's own wp_mail() call, addressed to exactly the recipients it was
 * sent to. When it cannot be identified or was not logged, the history says
 * so instead of linking another email. Links are stored by `attempt_uuid`
 * and shown only while the other end exists: a missing end reads as deleted.
 * Recording never changes what is sent or what the route returns.
 */
final class ReplayHistory {

	/**
	 * Creates the history.
	 *
	 * @param CaptureTag      $tag     Finds the new email's capture.
	 * @param EmailRepository $emails  Email table, for UUIDs.
	 * @param ReplayStore     $replays History table.
	 */
	public function __construct(
		private readonly CaptureTag $tag,
		private readonly EmailRepository $emails,
		private readonly ReplayStore $replays,
	) {}

	/**
	 * Sends a resend or forward through $send and records it when wp_mail()
	 * ran (its result is a bool, sent or not).
	 *
	 * @param int      $email_id Original email ID.
	 * @param string   $kind     `resend` or `forward`.
	 * @param string[] $to       The exact recipients wp_mail() is called with.
	 * @param callable $send     Calls wp_mail() and returns its result.
	 * @return mixed What $send returned.
	 *
	 * @phpstan-param list<string> $to
	 */
	public function around( int $email_id, string $kind, array $to, callable $send ): mixed {
		$this->tag->arm( $to );
		try {
			$result = $send();
		} finally {
			$new_id = $this->tag->disarm();
		}
		if ( is_bool( $result ) ) {
			$this->record( $email_id, $kind, $new_id );
		}

		return $result;
	}

	/**
	 * An email's history for its detail view: its resends and forwards, and
	 * where it came from. Empty when it cannot be read.
	 *
	 * @param int $email_id Email ID.
	 * @return array{replays: list<array<string, mixed>>, origin: array<string, mixed>|null}
	 */
	public function for_email( int $email_id ): array {
		$empty = array(
			'replays' => array(),
			'origin'  => null,
		);
		$uuid  = $this->emails->uuids( array( $email_id ) )[ $email_id ] ?? null;
		if ( null === $uuid ) {
			return $empty;
		}
		$rows   = $this->replays->from( $uuid ) ?? array();
		$origin = $this->replays->origin( $uuid );
		$ends   = array_values( array_filter( array_merge( array_column( $rows, 'new_uuid' ), array( $origin['original_uuid'] ?? null ) ), 'is_string' ) );
		$ids    = $this->emails->ids_by_uuid( $ends );
		if ( null === $ids ) {
			return $empty;
		}

		$replays = array();
		foreach ( $rows as $row ) {
			$new       = $row['new_uuid'];
			$replays[] = self::entry( $row ) + array(
				'state' => null === $new ? 'not_logged' : ( isset( $ids[ $new ] ) ? 'linked' : 'deleted' ),
				'id'    => null === $new ? null : ( $ids[ $new ] ?? null ),
			);
		}

		return array(
			'replays' => $replays,
			'origin'  => null === $origin ? null : self::entry( $origin ) + array(
				'state' => isset( $ids[ $origin['original_uuid'] ] ) ? 'linked' : 'deleted',
				'id'    => $ids[ $origin['original_uuid'] ] ?? null,
			),
		);
	}

	/**
	 * Stores one row; never throws.
	 *
	 * @param int      $email_id Original email ID.
	 * @param string   $kind     Kind.
	 * @param int|null $new_id   New email ID, or null when not identified and logged.
	 */
	private function record( int $email_id, string $kind, ?int $new_id ): void {
		try {
			$ids      = null === $new_id ? array( $email_id ) : array( $email_id, $new_id );
			$uuids    = $this->emails->uuids( $ids ) ?? array();
			$original = $uuids[ $email_id ] ?? null;
			if ( null === $original ) {
				return;
			}
			$this->replays->record( $original, null === $new_id ? null : ( $uuids[ $new_id ] ?? null ), $kind, get_current_user_id(), gmdate( 'Y-m-d H:i:s' ) );
		} catch ( Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Who, when and how, for display.
	 *
	 * @param array{kind: string, user_id: int, replayed_gmt: string} $row History row.
	 * @return array{kind: string, user: string, date: string}
	 */
	private static function entry( array $row ): array {
		$user = get_userdata( $row['user_id'] );

		return array(
			'kind' => $row['kind'],
			'user' => $user instanceof \WP_User ? $user->display_name : __( 'a deleted user', 'wpv-wml' ),
			'date' => get_date_from_gmt( $row['replayed_gmt'], 'Y-m-d H:i:s' ),
		);
	}
}

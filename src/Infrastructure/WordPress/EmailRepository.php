<?php
/**
 * Writes to `{prefix}wml_emails` (D34).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table; the object cache does not apply.

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

use wpdb;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;

/**
 * One prepared INSERT per captured email; reads and the v1 adapter follow in 1C-2.
 */
final class EmailRepository {

	/**
	 * Creates the repository.
	 *
	 * @param wpdb $db Connection; its prefix follows switch_to_blog().
	 */
	public function __construct( private readonly wpdb $db ) {}

	/**
	 * Table name for the current site.
	 */
	public function table(): string {
		return $this->db->prefix . StoreSchema::EMAILS;
	}

	/**
	 * Inserts a captured email.
	 *
	 * @param array{recipients: string, subject: string, message: string, headers: string, attachments: string, embeds: string} $content Content columns.
	 * @param array{type: string, slug: string, confidence: string}                                                             $source  Origin.
	 * @param string                                                                                                            $context Execution context.
	 * @param string                                                                                                            $request Request ID.
	 * @param int                                                                                                               $call    Call number, 0 beyond the range.
	 * @param string                                                                                                            $gmt     Capture time, `Y-m-d H:i:s` UTC.
	 * @return int|null New email_id, or null when the database refused the row.
	 */
	public function insert_captured( array $content, array $source, string $context, string $request, int $call, string $gmt ): ?int {
		$suppress = $this->db->suppress_errors( true );
		try {
			$inserted = $this->db->insert(
				$this->table(),
				array(
					'attempt_uuid'      => wp_generate_uuid4(),
					'origin'            => 'captured',
					'created_gmt'       => $gmt,
					'recipients'        => $content['recipients'],
					'subject'           => $content['subject'],
					'message'           => $content['message'],
					'headers'           => $content['headers'],
					'attachments'       => $content['attachments'],
					'embeds'            => $content['embeds'],
					'source_type'       => $source['type'],
					'source_slug'       => $source['slug'],
					'source_confidence' => $source['confidence'],
					'context'           => $context,
					'request_id'        => $request,
					'call_no'           => $call,
				),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
			);
		} finally {
			$this->db->suppress_errors( $suppress ); // Restored on every exit, including a throwing query filter.
		}

		return 1 === $inserted && $this->db->insert_id > 0 ? (int) $this->db->insert_id : null;
	}
}

<?php
/**
 * The rebuilt runtime under characterization (Phase 1B, store since 1C).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Fixture rows and DDL in the disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

use WPVibes\WPMailLog\Application\Capture\OmissionRecorder;
use WPVibes\WPMailLog\Application\Logs\StoredEmail;
use WPVibes\WPMailLog\Bootstrap\Plugin;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\OptionOmissionRecorder;
use WPVibes\WPMailLog\Infrastructure\WordPress\SiteUploads;
use WPVibes\WPMailLog\Infrastructure\WordPress\StoreProvisioner;
use WPVibes\WPMailLog\Rest\V1\V1Id;

/**
 * Builds the src/ runtime for one test. Uploads are copied instead of moved,
 * because move_uploaded_file() only accepts real HTTP uploads.
 *
 * Emails live in `wml_emails` (D34) and v1 IDs are offset (D37). A fixture
 * given as a v1.1.6 row is stored as capture would store the same email: the
 * recipients split on commas, the header lines, each attachment reference as
 * the absolute path under the uploads root, and `sent_date` (site time) as
 * `created_gmt`. Read back, rows take the v1.1.6 form again.
 */
final class CandidateRuntime implements Runtime {

	/**
	 * The plugin under test.
	 *
	 * @var Plugin
	 */
	public readonly Plugin $plugin;

	/**
	 * Creates the runtime.
	 *
	 * @param SiteUploads|null $uploads  Uploads service, injectable for tests.
	 * @param int              $int_size PHP_INT_SIZE as the routes see it.
	 */
	public function __construct( ?SiteUploads $uploads = null, int $int_size = PHP_INT_SIZE ) {
		global $wpdb;
		$this->plugin = new Plugin(
			$wpdb,
			dirname( __DIR__, 3 ),
			null,
			static fn( string $from, string $to ): bool => is_file( $from ) && copy( $from, $to ),
			$uploads,
			$int_size
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'candidate';
	}

	/**
	 * Omission counter of this runtime.
	 */
	public function omissions(): OmissionRecorder {
		return $this->plugin->store->omissions;
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot_capture(): void {
		$this->plugin->register_capture();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_REST_Server $server REST server for this test.
	 */
	public function boot_rest( \WP_REST_Server $server ): void {
		unset( $server );
		$this->plugin->register_rest_routes();
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot_admin(): void {
		$this->plugin->register_lifecycle();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @throws \RuntimeException When the store cannot be provisioned.
	 */
	public function prepare_storage(): void {
		$this->drop_storage();
		if ( ! $this->plugin->store->provisioner->provision( time() )->is_ready() ) {
			throw new \RuntimeException( 'The store could not be provisioned for the parity tests.' );
		}
		$this->plugin->store->provisioner->forget();
	}

	/**
	 * {@inheritDoc}
	 */
	public function drop_storage(): void {
		global $wpdb;
		foreach ( array( StoreSchema::EMAILS, StoreSchema::FAILURES, StoreSchema::REPLAYS ) as $suffix ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $suffix ) );
		}
		foreach ( array( StoreProvisioner::VERSION_OPTION, StoreProvisioner::RETRY_OPTION, OptionOmissionRecorder::OPTION ) as $option ) {
			delete_option( $option );
		}
		$this->plugin->store->provisioner->forget();
	}

	/**
	 * {@inheritDoc}
	 */
	public function table(): string {
		return $this->plugin->store->emails->table();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, string> $row Every legacy column except id.
	 */
	public function insert_row( array $row ): int {
		global $wpdb;
		$root        = self::uploads_root();
		$attachments = array();
		foreach ( '' === $row['attachments_file'] ? array() : explode( ',', $row['attachments_file'] ) as $reference ) {
			$attachments[] = array(
				'path' => str_starts_with( $reference, '/' ) ? $root . $reference : $reference,
				'name' => null,
			);
		}
		$headers = '' === $row['headers'] ? array() : explode( "\n", str_replace( "\r\n", "\n", $row['headers'] ) );

		$inserted = $wpdb->insert(
			$this->table(),
			array(
				'attempt_uuid'      => wp_generate_uuid4(),
				'origin'            => 'captured',
				'created_gmt'       => get_gmt_from_date( $row['sent_date'] ),
				'recipients'        => self::json( explode( ',', $row['to_email'] ) ),
				'subject'           => $row['subject'],
				'message'           => $row['message'],
				'headers'           => self::json( $headers ),
				'attachments'       => self::json( $attachments ),
				'embeds'            => '[]',
				'source_type'       => 'unknown',
				'source_slug'       => '',
				'source_confidence' => 'low',
				'context'           => 'cli',
				'request_id'        => str_repeat( '0', 32 ),
				'call_no'           => 0,
			)
		);

		return 1 === $inserted ? (int) $wpdb->insert_id + V1Id::OFFSET : 0;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return list<array<string, string|null>>
	 */
	public function rows(): array {
		global $wpdb;
		$uploads = new SiteUploads();
		$out     = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY email_id ASC', $this->table() ), ARRAY_A ) as $row ) {
			$email      = StoredEmail::from_row( (array) $row );
			$references = array();
			foreach ( $email->attachments as $attachment ) {
				$references[] = null === $attachment['path'] ? (string) $attachment['ref'] : ( $uploads->reference_for( $attachment['path'] ) ?? $attachment['path'] );
			}
			$out[] = array(
				'id'               => V1Id::of( $email->email_id ),
				'to_email'         => $email->to_email(),
				'subject'          => $email->subject,
				'message'          => $email->message,
				'headers'          => $email->header_text(),
				'attachments'      => array() === $references ? 'false' : 'true',
				'sent_date'        => get_date_from_gmt( $email->created_gmt ),
				'captured_gmt'     => $email->created_gmt,
				'attachments_file' => implode( ',', $references ),
			);
		}

		return $out;
	}

	/**
	 * The directory v1.1.6 references are relative to: uploads up to its first "/uploads".
	 */
	private static function uploads_root(): string {
		$basedir = wp_get_upload_dir()['basedir'];

		return substr( $basedir, 0, (int) strpos( $basedir . '/', '/uploads/' ) + strlen( '/uploads' ) );
	}

	/**
	 * JSON as capture writes it.
	 *
	 * @param array<mixed> $value Value.
	 */
	private static function json( array $value ): string {
		return (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Same encoding as capture.
	}
}

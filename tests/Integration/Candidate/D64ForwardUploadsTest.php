<?php
/**
 * Files uploaded with a forward, and opening attachments (D64).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Checks in the disposable test database.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Fixture files in the disposable uploads folder.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WP_REST_Request;
use WP_REST_Response;
use WPVibes\WPMailLog\Application\Logs\DeleteService;
use WPVibes\WPMailLog\Application\Retention\RetentionService;
use WPVibes\WPMailLog\Domain\Storage\StoreSchema;
use WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository;
use WPVibes\WPMailLog\Infrastructure\WordPress\ForwardUploads;
use WPVibes\WPMailLog\Infrastructure\WordPress\SettingsStore;

/**
 * A forward can add files from the administrator's computer, as 1.1.6 did.
 * Each is checked against the site's allowed types and kept in its own
 * folder under `uploads/wp-mail-log/forwarded/`, so the logged forward can
 * be resent with it. A file is kept only while an email names it: it goes at
 * once when the forward was not logged, and with the last email naming it.
 * Attachments open through an administrators-only route that sends only
 * files of that email inside the uploads folder. The fake transport records
 * what would be sent; no mail leaves the test.
 *
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\ForwardUploads
 * @covers \WPVibes\WPMailLog\Application\Replay\ReplayService
 * @covers \WPVibes\WPMailLog\Application\Logs\DeleteService
 * @covers \WPVibes\WPMailLog\Rest\V2\LogRoutes
 * @group candidate
 */
final class D64ForwardUploadsTest extends V2TestCase {

	/**
	 * Temporary upload files to remove.
	 *
	 * @var list<string>
	 */
	private array $temp = array();

	/**
	 * Boots capture so forwards are logged.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->runtime->boot_capture();
	}

	/**
	 * Removes the kept files and temporary uploads.
	 */
	public function tear_down(): void {
		$this->remove_tree( self::kept_root() );
		foreach ( $this->temp as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		$this->temp = array();
		parent::tear_down();
	}

	/**
	 * The plugin's folder under uploads.
	 */
	private static function kept_root(): string {
		return trailingslashit( wp_get_upload_dir()['basedir'] ) . ForwardUploads::ROOT;
	}

	/**
	 * The folders of kept files.
	 *
	 * @return list<string>
	 */
	private static function kept_folders(): array {
		$found = glob( self::kept_root() . '/' . ForwardUploads::FOLDER . '/*', GLOB_ONLYDIR );

		return is_array( $found ) ? array_values( $found ) : array();
	}

	/**
	 * Deletes a folder tree.
	 *
	 * @param string $path Folder.
	 */
	private function remove_tree( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}
		$items = scandir( $path );
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$child = $path . '/' . $item;
			if ( is_dir( $child ) ) {
				$this->remove_tree( $child );
			} else {
				unlink( $child );
			}
		}
		rmdir( $path );
	}

	/**
	 * A $_FILES entry for a temporary file with this name and content.
	 *
	 * @param string $name    Name as the browser sends it.
	 * @param string $content Content.
	 * @return array<string, mixed>
	 */
	private function upload( string $name, string $content = "Synthetic note.\n" ): array {
		$tmp = (string) tempnam( get_temp_dir(), 'wml' );
		file_put_contents( $tmp, $content );
		$this->temp[] = $tmp;

		return array(
			'name'     => $name,
			'type'     => 'application/octet-stream',
			'tmp_name' => $tmp,
			'error'    => 0,
			'size'     => strlen( $content ),
		);
	}

	/**
	 * Forwards an email with these uploads as `files[]`, as the admin sends them.
	 *
	 * @param int                        $id    Email ID.
	 * @param list<array<string, mixed>> $files Uploads.
	 * @param string                     $to    Address.
	 */
	private function forward( int $id, array $files, string $to = 'dave@example.test' ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', "/wml/v2/logs/{$id}/forward" );
		$request->set_body_params( array( 'to' => $to ) );
		$field = array();
		foreach ( array( 'name', 'type', 'tmp_name', 'error', 'size' ) as $key ) {
			$field[ $key ] = array_column( $files, $key );
		}
		$request->set_file_params( array( 'files' => $field ) );

		return rest_do_request( $request );
	}

	/**
	 * The newest email ID.
	 */
	private static function newest(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(email_id) FROM %i', $wpdb->prefix . StoreSchema::EMAILS ) );
	}

	/**
	 * The folders noted for a later check.
	 *
	 * @return list<string>
	 */
	private static function pending(): array {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s ORDER BY option_name', $wpdb->options, $wpdb->esc_like( ForwardUploads::PENDING ) . str_repeat( '_', 32 ) ) );

		return array_values( array_map( static fn( string $name ): string => substr( $name, strlen( ForwardUploads::PENDING ) ), $names ) );
	}

	/**
	 * Makes the next queries matching $needle fail while $run runs.
	 *
	 * @param string   $needle Part of the query to break.
	 * @param callable $run    Code to run.
	 * @return mixed What $run returned.
	 */
	private static function failing( string $needle, callable $run ): mixed {
		$break = static fn( string $query ): string => str_contains( $query, $needle ) ? 'SELECT broken FROM' : $query;
		add_filter( 'query', $break );
		try {
			return $run();
		} finally {
			remove_filter( 'query', $break );
		}
	}

	/**
	 * The service the plugin uses, for direct calls.
	 *
	 * @param int $recent_rows Most emails one check reads.
	 * @param int $sweep_batch Most notes one sweep takes.
	 */
	private static function forwarded( int $recent_rows = ForwardUploads::RECENT_ROWS, int $sweep_batch = ForwardUploads::SWEEP_BATCH ): ForwardUploads {
		global $wpdb;
		return new ForwardUploads( new EmailRepository( $wpdb ), static fn( string $from, string $to ): bool => copy( $from, $to ), $recent_rows, $sweep_batch );
	}

	/**
	 * An email to forward, with no attachments.
	 */
	private function plain_email(): int {
		return $this->insert_email(
			array(
				'recipients' => array( 'alice@example.test' ),
				'subject'    => 'Order received',
				'message'    => 'Thanks for your order.',
			)
		);
	}

	/**
	 * Uploaded files go with the forward, are kept in a protected folder, and
	 * the logged forward names them, so it can be resent with them.
	 */
	public function test_forward_keeps_uploaded_files_with_the_logged_email(): void {
		$original = $this->plain_email();
		$response = $this->forward( $original, array( $this->upload( 'note one.txt' ), $this->upload( 'list.csv', "a,b\n1,2\n" ) ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( array( 'note-one.txt', 'list.csv' ), array_keys( $this->sent[0]['attachments'] ) );
		$this->assertCount( 2, self::kept_folders() );
		$this->assertFileExists( self::kept_root() . '/.htaccess' );
		$this->assertFileExists( self::kept_root() . '/index.php' );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( self::kept_root() . '/.htaccess' ) );
		$this->assertFileExists( self::kept_root() . '/' . ForwardUploads::FOLDER . '/index.php', 'No folder listing.' );
		foreach ( self::kept_folders() as $folder ) {
			$this->assertFileExists( $folder . '/index.php' );
		}
		$this->assertCount( 2, self::pending(), 'One note per kept folder.' );

		$forward = self::newest();
		$this->assertNotSame( $original, $forward );
		$attachments = $this->data( "/wml/v2/logs/{$forward}" )['attachments'];
		$this->assertIsArray( $attachments );
		$this->assertSame( array( 'note-one.txt', 'list.csv' ), array_column( $attachments, 'name' ) );
		$this->assertSame( array( true, true ), array_column( $attachments, 'exists' ) );

		$resend = new WP_REST_Request( 'POST', "/wml/v2/logs/{$forward}/resend" );
		$resend->set_body_params( array( 'recipients' => array( 'dave@example.test' ) ) );
		$this->assertSame( 200, rest_do_request( $resend )->get_status() );
		$this->assertSame( array( 'note-one.txt', 'list.csv' ), array_keys( $this->sent[1]['attachments'] ) );
		$this->assertSame( array(), array_intersect( $this->sent[0]['attachments'], $this->sent[1]['attachments'] ), 'The resend sends its own copies.' );
		$this->assertCount( 4, self::kept_folders() );
		$this->assertCount( 4, self::pending() );
	}

	/**
	 * Forwarding an email and including its kept file sends a copy owned by
	 * the new email.
	 */
	public function test_forward_including_a_kept_file_sends_a_copy(): void {
		$this->forward( $this->plain_email(), array( $this->upload( 'note.txt' ) ) );
		$first     = self::newest();
		$reference = $this->data( "/wml/v2/logs/{$first}" )['attachments'][0]['reference'] ?? null;
		$this->assertIsString( $reference );

		$request = new WP_REST_Request( 'POST', "/wml/v2/logs/{$first}/forward" );
		$request->set_body_params(
			array(
				'to'          => 'erin@example.test',
				'attachments' => array( $reference ),
			)
		);
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( array( 'note.txt' ), array_keys( $this->sent[1]['attachments'] ) );
		$this->assertNotSame( $this->sent[0]['attachments']['note.txt'], $this->sent[1]['attachments']['note.txt'] );
		$this->assertCount( 2, self::kept_folders() );

		$this->assertSame( 200, $this->delete( "/wml/v2/logs/{$first}" )->get_status() );
		$this->assertCount( 1, self::kept_folders(), 'The second forward keeps its own copy.' );
		$this->assertFileExists( $this->sent[1]['attachments']['note.txt'] );
	}

	/**
	 * A file type the site does not allow, a name used twice, too many files
	 * or a file on a resend are refused; nothing is sent and nothing is kept.
	 */
	public function test_refusals_send_and_keep_nothing(): void {
		$id    = $this->plain_email();
		$cases = array(
			'wml_upload_type'    => array( $this->upload( 'note.txt' ), $this->upload( 'run.php', "<?php echo 1;\n" ) ),
			'wml_duplicate_file' => array( $this->upload( 'note.txt' ), $this->upload( 'note.txt' ) ),
			'wml_upload_failed'  => array( array_merge( $this->upload( 'note.txt' ), array( 'error' => UPLOAD_ERR_PARTIAL ) ) ),
			'wml_too_many_files' => array_map( fn( int $n ): array => $this->upload( "note{$n}.txt" ), range( 1, ForwardUploads::MAX_FILES + 1 ) ),
		);
		foreach ( $cases as $code => $files ) {
			$response = $this->forward( $id, $files );
			$this->assertSame( 400, $response->get_status(), $code );
			$data = $response->get_data();
			$this->assertIsArray( $data );
			$this->assertSame( $code, $data['code'] );
			$this->assertSame( array(), self::kept_folders(), "{$code}: nothing kept." );
			$this->assertSame( array(), self::pending(), "{$code}: nothing noted." );
		}
		$this->assertSame( array(), $this->sent );
		$this->assertSame( $id, self::newest(), 'Nothing logged.' );
	}

	/**
	 * When a privacy rule leaves the forward out of the log, its files are
	 * removed right after sending.
	 */
	public function test_files_of_an_unlogged_forward_are_removed(): void {
		$id    = $this->plain_email();
		$rules = new WP_REST_Request( 'POST', '/wml/v2/settings/privacy' );
		$rules->set_header( 'Content-Type', 'application/json' );
		$rules->set_body(
			(string) wp_json_encode(
				array(
					'log_content' => true,
					'rules'       => array(
						array(
							'field'  => 'recipient',
							'value'  => '@skip.example.test',
							'action' => 'skip',
						),
					),
				)
			)
		);
		$this->assertSame( 200, rest_do_request( $rules )->get_status() );
		$response = $this->forward( $id, array( $this->upload( 'note.txt' ) ), 'dave@skip.example.test' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $this->sent, 'Still sent.' );
		$this->assertSame( $id, self::newest(), 'Not logged.' );
		$this->assertSame( array(), self::kept_folders() );
	}

	/**
	 * Each email's files go with that email; a resend's copies stay until the
	 * resend is deleted.
	 */
	public function test_files_go_with_their_email(): void {
		$this->forward( $this->plain_email(), array( $this->upload( 'note.txt' ) ) );
		$forward = self::newest();
		$resend  = new WP_REST_Request( 'POST', "/wml/v2/logs/{$forward}/resend" );
		$resend->set_body_params( array( 'recipients' => array( 'dave@example.test' ) ) );
		$this->assertSame( 200, rest_do_request( $resend )->get_status() );
		$copy = self::newest();
		$this->assertNotSame( $forward, $copy );

		$this->assertCount( 2, self::kept_folders() );
		$this->assertSame( 200, $this->delete( "/wml/v2/logs/{$forward}" )->get_status() );
		$this->assertCount( 1, self::kept_folders(), 'The resend keeps its copy.' );

		$this->assertSame( 200, $this->delete( "/wml/v2/logs/{$copy}" )->get_status() );
		$this->assertSame( array(), self::kept_folders() );
	}

	/**
	 * Clean-up (retention) removes the files of the emails it deletes.
	 */
	public function test_clean_up_removes_the_files(): void {
		$this->forward( $this->plain_email(), array( $this->upload( 'note.txt' ) ) );
		$this->assertCount( 1, self::kept_folders() );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_gmt = %s', $wpdb->prefix . StoreSchema::EMAILS, '2020-01-01 00:00:00' ) );
		update_option( SettingsStore::OPTION, array_merge( (array) get_option( SettingsStore::OPTION, array() ), array( 'retention_days' => 30 ) ) );
		$emails = new EmailRepository( $wpdb );

		( new RetentionService( new SettingsStore(), $emails, new DeleteService( $emails, null, self::forwarded() ), $wpdb ) )->run();

		$this->assertSame( array(), self::kept_folders() );
	}

	/**
	 * Opening an attachment sends the file with safe headers: shown when the
	 * browser can show it safely, downloaded otherwise.
	 */
	public function test_attachment_route_sends_the_file(): void {
		$this->forward( $this->plain_email(), array( $this->upload( 'note.txt' ), $this->upload( 'list.csv', "a,b\n" ) ) );
		$forward = self::newest();

		$text = $this->get( "/wml/v2/logs/{$forward}/attachments/0" );
		$this->assertSame( 200, $text->get_status() );
		$headers = $text->get_headers();
		$this->assertSame( 'text/plain; charset=utf-8', $headers['Content-Type'] );
		$this->assertStringStartsWith( 'inline; filename="note.txt"', $headers['Content-Disposition'] );
		$this->assertSame( 'nosniff', $headers['X-Content-Type-Options'] );
		$this->assertStringContainsString( 'sandbox', $headers['Content-Security-Policy'] );
		$data = $text->get_data();
		$this->assertIsArray( $data );
		$this->assertSame( "Synthetic note.\n", file_get_contents( $data['wml_file'] ) );

		$csv = $this->get( "/wml/v2/logs/{$forward}/attachments/1" )->get_headers();
		$this->assertSame( 'application/octet-stream', $csv['Content-Type'] );
		$this->assertStringStartsWith( 'attachment;', $csv['Content-Disposition'] );

		$this->assertSame( 404, $this->get( "/wml/v2/logs/{$forward}/attachments/2" )->get_status() );
	}

	/**
	 * Only a file inside the uploads folder that still exists is sent; editors
	 * are refused.
	 */
	public function test_attachment_route_refusals(): void {
		$outside = $this->insert_email(
			array(
				'attachments' => array(
					array(
						'path' => ABSPATH . 'wp-config.php',
						'name' => 'wp-config.php',
					),
					array(
						'path' => trailingslashit( wp_get_upload_dir()['basedir'] ) . 'wml-gone/missing.txt',
						'name' => 'missing.txt',
					),
				),
			)
		);
		$this->assertSame( 404, $this->get( "/wml/v2/logs/{$outside}/attachments/0" )->get_status() );
		$this->assertSame( 404, $this->get( "/wml/v2/logs/{$outside}/attachments/1" )->get_status() );
		$this->assertSame( 404, $this->get( '/wml/v2/logs/999999/attachments/0' )->get_status() );

		$ref   = $this->upload_file( 'wml-d64/report.txt' );
		$email = $this->insert_email(
			array(
				'attachments' => array(
					array(
						'path' => trailingslashit( wp_get_upload_dir()['basedir'] ) . $ref,
						'name' => 'report.txt',
					),
				),
			)
		);
		$this->assertSame( 200, $this->get( "/wml/v2/logs/{$email}/attachments/0" )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get( "/wml/v2/logs/{$email}/attachments/0" )->get_status() );
	}

	/**
	 * Old-table attachments open the same way, by their stored reference.
	 */
	public function test_old_table_attachment(): void {
		$ref = $this->upload_file( 'wml-d64/old.txt' );
		$id  = $this->insert_legacy( array( 'attachments_file' => '/' . $ref ) );

		$response = $this->get( "/wml/v2/old-log/{$id}/attachments/0" );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertStringContainsString( 'filename="old.txt"', $response->get_headers()['Content-Disposition'] );
		$this->assertSame( 404, $this->get( "/wml/v2/old-log/{$id}/attachments/1" )->get_status() );
	}

	/**
	 * When the files of the emails cannot be read, nothing is deleted.
	 */
	public function test_delete_stops_when_the_files_cannot_be_read(): void {
		$this->forward( $this->plain_email(), array( $this->upload( 'note.txt' ) ) );
		$forward = self::newest();

		$response = self::failing( 'SELECT email_id, attachments FROM', fn(): WP_REST_Response => $this->delete( "/wml/v2/logs/{$forward}" ) );

		$this->assertNotSame( 200, $response->get_status() );
		$this->assertSame( $forward, self::newest(), 'Not deleted.' );
		$this->assertCount( 1, self::kept_folders() );
	}

	/**
	 * When the check after a delete fails, the folder stays noted and the
	 * hourly sweep removes it once the note is an hour old.
	 */
	public function test_failed_check_is_retried_by_the_hourly_sweep(): void {
		$this->forward( $this->plain_email(), array( $this->upload( 'note.txt' ) ) );
		$forward = self::newest();

		global $wpdb;
		$service = new DeleteService( new EmailRepository( $wpdb ), null, self::forwarded() );
		$deleted = self::failing( 'attempt_uuid FROM', static fn(): ?int => $service->delete( array( $forward ), PHP_INT_MAX ) );

		$this->assertSame( 1, $deleted );
		$this->assertCount( 1, self::kept_folders(), 'Kept while unchecked.' );
		$this->assertCount( 1, self::pending() );
		$this->assertSame( 0, self::forwarded()->sweep(), 'Not an hour old yet.' );
		$this->assertSame( 1, self::forwarded()->sweep( time() + HOUR_IN_SECONDS ) );
		$this->assertSame( array(), self::kept_folders() );
		$this->assertSame( array(), self::pending() );
	}

	/**
	 * A file kept by a request that ended before the forward was logged is
	 * removed by the sweep an hour later, never while it may still be sent.
	 */
	public function test_sweep_removes_files_of_an_interrupted_forward(): void {
		$file = self::forwarded()->keep( $this->upload( 'note.txt' ), self::newest() );
		$this->assertIsArray( $file );
		$this->assertSame( array( $file['token'] ), self::pending() );

		$this->assertSame( 0, self::forwarded()->sweep() );
		$this->assertFileExists( $file['path'] );
		$this->assertSame( 1, self::forwarded()->sweep( time() + HOUR_IN_SECONDS ) );
		$this->assertFileDoesNotExist( $file['path'] );
		$this->assertSame( array(), self::pending() );
	}

	/**
	 * Deleting many emails with many kept files never searches the log: the
	 * files are read by email ID and each folder belongs to one email.
	 */
	public function test_delete_does_not_search_the_log(): void {
		$ids = array();
		for ( $n = 0; $n < 5; $n++ ) {
			$this->forward( $this->plain_email(), array_map( fn( int $f ): array => $this->upload( "n{$n}-{$f}.txt" ), range( 1, 4 ) ) );
			$ids[] = self::newest();
		}
		$this->assertCount( 20, self::kept_folders() );
		$searches = 0;
		$count    = static function ( string $query ) use ( &$searches ): string {
			if ( str_contains( $query, 'attachments LIKE' ) ) {
				++$searches;
			}
			return $query;
		};
		add_filter( 'query', $count );
		global $wpdb;
		$deleted = ( new DeleteService( new EmailRepository( $wpdb ), null, self::forwarded() ) )->delete( $ids, PHP_INT_MAX );
		remove_filter( 'query', $count );

		$this->assertSame( 5, $deleted );
		$this->assertSame( 0, $searches );
		$this->assertSame( array(), self::kept_folders() );
		$this->assertSame( array(), self::pending() );
	}

	/**
	 * An email sent by any other wp_mail() call with a kept file is recorded
	 * as an owner too, so the file stays until both emails are deleted.
	 */
	public function test_any_email_naming_a_kept_file_keeps_it(): void {
		$this->forward( $this->plain_email(), array( $this->upload( 'note.txt' ) ) );
		$forward = self::newest();
		$path    = $this->sent[0]['attachments']['note.txt'];
		$this->assertTrue( wp_mail( 'frank@example.test', 'Same file', 'Body', '', array( $path ) ) );
		$other = self::newest();
		$this->assertNotSame( $forward, $other );

		$this->assertSame( 200, $this->delete( "/wml/v2/logs/{$forward}" )->get_status() );
		$this->assertFileExists( $path, 'The other email still names it.' );
		$this->assertSame( 200, $this->delete( "/wml/v2/logs/{$other}" )->get_status() );
		$this->assertFileDoesNotExist( $path );
		$this->assertSame( array(), self::pending() );
	}

	/**
	 * A folder with no owner row is removed only after every email logged
	 * since it was made has been read, a bounded batch at a time; an email
	 * found naming it becomes its owner.
	 */
	public function test_unowned_folder_is_checked_in_bounded_batches(): void {
		$service = self::forwarded( 3 );
		$kept    = $service->keep( $this->upload( 'note.txt' ), self::newest() );
		$this->assertIsArray( $kept );
		for ( $n = 0; $n < 4; $n++ ) {
			$this->plain_email();
		}
		// Logged without an owner row, as if writing the row had failed.
		$naming = $this->insert_email(
			array(
				'attachments' => array(
					array(
						'path' => $kept['path'],
						'name' => 'note.txt',
					),
				),
			)
		);

		$this->assertNull( $service->release( array( $kept['token'] ) ), 'Three of five emails read: not done.' );
		$this->assertFileExists( $kept['path'] );
		$this->assertSame( 0, $service->release( array( $kept['token'] ) ), 'Found the email naming it.' );
		$this->assertFileExists( $kept['path'] );

		global $wpdb;
		( new DeleteService( new EmailRepository( $wpdb ), null, $service ) )->delete( array( $naming ), PHP_INT_MAX );
		$this->assertFileDoesNotExist( $kept['path'] );
		$this->assertSame( array(), self::pending() );
	}

	/**
	 * Folders that cannot be removed do not stop the sweep from reaching the
	 * others: it moves on from where it stopped and starts over at the end.
	 */
	public function test_sweep_moves_past_folders_it_cannot_remove(): void {
		$service = self::forwarded( ForwardUploads::RECENT_ROWS, 2 );
		$kept    = array();
		for ( $n = 0; $n < 3; $n++ ) {
			$file = $service->keep( $this->upload( "n{$n}.txt" ), self::newest() );
			$this->assertIsArray( $file );
			$kept[] = $file;
		}
		// The first two cannot be removed: each holds a folder of its own.
		mkdir( dirname( $kept[0]['path'] ) . '/stuck' );
		mkdir( dirname( $kept[1]['path'] ) . '/stuck' );
		$later = time() + HOUR_IN_SECONDS;

		$this->assertNull( $service->sweep( $later ) );
		$this->assertFileExists( $kept[2]['path'], 'Not in the first batch.' );
		$this->assertSame( 1, $service->sweep( $later ) );
		$this->assertFileDoesNotExist( $kept[2]['path'] );
		$this->assertSame( array( $kept[0]['token'], $kept[1]['token'] ), array_values( array_intersect( self::pending(), array( $kept[0]['token'], $kept[1]['token'] ) ) ) );
		$this->assertCount( 2, self::pending(), 'The stuck ones stay noted for retries.' );
		$this->assertSame( 0, (int) get_option( ForwardUploads::CURSOR ), 'Starts over after the end.' );
	}
}

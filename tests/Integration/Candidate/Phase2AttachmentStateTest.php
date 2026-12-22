<?php
/**
 * Attachment states in the list (Phase 2, 2G, D55).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Infrastructure\WordPress\SiteUploads;
use WPVibes\WPMailLog\Tests\Integration\Parity\CandidateRuntime;

/**
 * Attachments are references to files on the site, never copies (D55 A).
 * The list counts, per email, the attachments that cannot be attached
 * again: deleted from the site or outside the uploads folder. Those emails
 * cannot be resent, and the detail says why for each file.
 *
 * @covers \WPVibes\WPMailLog\Rest\V2\LogRoutes
 * @group candidate
 */
final class Phase2AttachmentStateTest extends V2TestCase {

	/**
	 * Every listed item.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function items(): array {
		$items = $this->data( '/wml/v2/logs' )['items'];
		$this->assertIsArray( $items );

		return array_values( $items );
	}

	/**
	 * Present, deleted and outside-uploads files are told apart.
	 */
	public function test_the_list_counts_attachments_that_cannot_be_sent(): void {
		$base    = trailingslashit( wp_get_upload_dir()['basedir'] );
		$present = $this->upload_file( 'wml-2g/present.pdf' );
		$deleted = $this->upload_file( 'wml-2g/deleted.pdf' );
		wp_delete_file( $base . $deleted );

		$ok      = $this->insert_email(
			array(
				'subject'     => 'All present',
				'attachments' => array(
					array(
						'path' => $base . $present,
						'name' => null,
					),
				),
			)
		);
		$missing = $this->insert_email(
			array(
				'subject'     => 'Two unavailable',
				'attachments' => array(
					array(
						'path' => $base . $present,
						'name' => null,
					),
					array(
						'path' => $base . $deleted,
						'name' => null,
					),
					array(
						'path' => '/etc/hostname',
						'name' => 'outside.txt',
					),
				),
			)
		);
		$none    = $this->insert_email( array( 'subject' => 'No attachments' ) );

		$by_id = array();
		foreach ( $this->items() as $item ) {
			$by_id[ $item['id'] ] = $item;
		}
		$this->assertSame( array( 1, 0 ), array( $by_id[ $ok ]['attachment_count'], $by_id[ $ok ]['attachments_unavailable'] ) );
		$this->assertSame( array( 3, 2 ), array( $by_id[ $missing ]['attachment_count'], $by_id[ $missing ]['attachments_unavailable'] ) );
		$this->assertSame( array( 0, 0 ), array( $by_id[ $none ]['attachment_count'], $by_id[ $none ]['attachments_unavailable'] ) );

		$detail = $this->data( "/wml/v2/logs/{$missing}" );
		$this->assertSame(
			array(
				array( 'present.pdf', true, false ),
				array( 'deleted.pdf', false, false ),
				array( 'outside.txt', false, true ),
			),
			array_map( static fn( array $file ): array => array( $file['name'], $file['exists'], $file['outside_uploads'] ), $detail['attachments'] )
		);
		$this->assertSame( 2, $detail['attachments_unavailable'] );
	}

	/**
	 * A file that exists but cannot be read counts as unavailable too: it
	 * could not be attached again (PR #55 review F1). A fake readability
	 * check marks it unreadable, so the test does not depend on permissions.
	 */
	public function test_an_unreadable_file_counts_as_unavailable(): void {
		$base   = trailingslashit( wp_get_upload_dir()['basedir'] );
		$locked = $this->upload_file( 'wml-2g/locked.pdf' );
		remove_action( 'rest_api_init', array( $this->runtime, 'boot_rest' ) );
		$this->runtime = new CandidateRuntime( new SiteUploads( static fn( string $path ): bool => realpath( $base . $locked ) !== $path && is_readable( $path ) ) );
		$this->boot_rest();

		$id = $this->insert_email(
			array(
				'attachments' => array(
					array(
						'path' => $base . $locked,
						'name' => null,
					),
				),
			)
		);
		$this->assertFileExists( $base . $locked );
		$detail = $this->data( "/wml/v2/logs/{$id}" );
		$this->assertSame( 1, $detail['attachments_unavailable'] );
		$this->assertFalse( $detail['attachments'][0]['exists'] );
		$this->assertFalse( $detail['attachments'][0]['outside_uploads'] );
	}

	/**
	 * Old-table rows count their missing files the same way.
	 */
	public function test_old_rows_count_missing_files(): void {
		$present = $this->upload_file( 'wml-2g/old-present.pdf' );
		$id      = $this->insert_legacy( array( 'attachments_file' => '/' . $present . ',/wml-2g/old-gone.pdf' ) );

		$old = array_values( array_filter( $this->items(), static fn( array $item ): bool => 'old' === $item['type'] && $id === $item['id'] ) );
		$this->assertCount( 1, $old );
		$this->assertSame( 2, $old[0]['attachment_count'] );
		$this->assertSame( 1, $old[0]['attachments_unavailable'] );
	}
}

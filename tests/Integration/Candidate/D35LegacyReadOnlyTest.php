<?php
/**
 * D35: the old `wml_entries` table is read-only after the upgrade.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Legacy fixtures and DDL in a disposable database.

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Application\Logs\LogQuery;
use WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository;

/**
 * Replaces the parity-change-d35 case: v1.1.6 creates its table on
 * plugins_loaded; the rebuilt runtime never creates, writes or deletes it, and
 * v1 never exposes or acts on its rows.
 *
 * @coversNothing
 * @group candidate
 * @group decision-d35
 */
final class D35LegacyReadOnlyTest extends CandidateTestCase {

	/**
	 * Whether the current test ran real DDL and must restore the legacy table.
	 *
	 * @var bool
	 */
	private bool $ran_ddl = false;

	/**
	 * Restores the class-level legacy table after a DDL test.
	 */
	public function tear_down(): void {
		parent::tear_down();
		if ( $this->ran_ddl ) {
			self::drop_legacy_table();
			delete_option( 'wml_db_version' );
			\WML\Classes\DbTable::create_db_table();
			$this->ran_ddl = false;
		}
	}

	/**
	 * Inserts a row into the legacy table directly, as v1.1.6 would have.
	 *
	 * @param array<string, string> $row Column values; defaults fill the rest.
	 */
	private function insert_legacy( array $row = array() ): int {
		global $wpdb;
		$row = array_merge(
			array(
				'to_email'         => 'old@example.test',
				'subject'          => 'Old subject',
				'message'          => '<p>Old body</p>',
				'headers'          => '',
				'attachments'      => 'false',
				'sent_date'        => current_time( 'mysql' ),
				'captured_gmt'     => current_time( 'mysql', true ),
				'attachments_file' => '',
			),
			$row
		);
		$this->assertSame( 1, $wpdb->insert( self::table(), $row ) );

		return (int) $wpdb->insert_id;
	}

	/**
	 * With the version option missing and no table, the runtime's bootstrap and
	 * provisioning create only the store; the old table and its option stay absent.
	 */
	public function test_bootstrap_never_creates_the_old_table(): void {
		global $wpdb;
		$this->ran_ddl = true;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		self::drop_legacy_table();
		delete_option( 'wml_db_version' );

		$this->runtime->boot_admin();
		do_action( 'plugins_loaded' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$this->candidate()->plugin->store->maintenance->provision_if_needed();
		$this->candidate()->plugin->store->maintenance->run();

		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table() ) ) );
		$this->assertFalse( get_option( 'wml_db_version' ) );
		$this->assertTrue( $this->candidate()->plugin->store->provisioner->is_ready() );
	}

	/**
	 * Capture, list, delete, replay and settings never change the old table, and
	 * v1 never lists or acts on its rows.
	 */
	public function test_v1_never_touches_old_rows(): void {
		$this->runtime->boot_capture();
		$this->boot_rest();
		$old    = $this->insert_legacy();
		$before = $this->legacy_rows();

		$this->assertTrue( wp_mail( 'new@example.test', 'New subject', 'M' ) );
		$data = $this->post_json(
			'/wml/v1/wml_logs',
			array(
				'pageIndex' => 0,
				'pageSize'  => 100,
			)
		)->get_data();
		$this->assertSame( array( 'New subject' ), array_column( $data['data'], 'subject' ) );
		$this->assertSame( '1', $data['totalRows'] );

		$this->assertSame( '0 entries deleted', $this->post_json( '/wml/v1/wml_logs/delete', array( $old ) )->get_data()['message'] );
		$this->assert_error(
			$this->post_form(
				'/wml/v1/wml_logs/send_mail',
				array(
					'id'       => (string) $old,
					'type'     => 'resend',
					'to_email' => 'again@example.test',
				)
			),
			'not_found',
			404
		);
		$this->post_json(
			'/wml/v1/settings',
			array(
				'callback'   => 'wml_save_config',
				'deleteLogs' => '1',
				'deleteDays' => '1',
			)
		);
		$this->assertSame( '1 entry deleted', $this->post_json( '/wml/v1/wml_logs/delete', array( (int) $data['data'][0]['id'] ) )->get_data()['message'] );

		$this->assertSame( $before, $this->legacy_rows(), 'The old table is unchanged.' );
		$this->assertCount( 1, $this->sent, 'Only the new email was sent.' );
	}

	/**
	 * The legacy repository only reads: no write, delete or create methods remain,
	 * and its reads return old rows as v1.1.6 stored them.
	 */
	public function test_legacy_repository_is_read_only(): void {
		global $wpdb;
		foreach ( array( 'insert', 'delete', 'ensure_table', 'update' ) as $method ) {
			$this->assertFalse( method_exists( LegacyEntryRepository::class, $method ), $method );
		}

		$id         = $this->insert_legacy( array( 'sent_date' => '2026-03-10 09:05:07' ) );
		$repository = new LegacyEntryRepository( $wpdb );
		$this->assertTrue( $repository->exists() );
		$this->assertSame( 'Old subject', $repository->find_uncopied( $id, true )['subject'] ?? null );
		$this->assertSame( '2026-03-10 09:05:07', $repository->find_uncopied( $id, false )['sent_date'] ?? null );
		$query = LogQuery::from_v2(
			array(
				'start_date' => '2026-03-01',
				'end_date'   => '2026-03-31',
			)
		);
		$this->assertSame( array( (string) $id ), array_column( (array) $repository->uncopied( $query, 0, 10, true ), 'id' ) );
		$this->assertSame( 1, $repository->count_uncopied( $query, true ) );
		$this->assertSame( $id, $repository->max_id() );
	}
}

<?php
/**
 * Proof: observer + writer + reader together.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Data-layer proof against custom tables and real DDL; the object cache does not apply.

namespace WPVibes\WPMailLog\Tests\Integration\Proofs;

use WPVibes\WPMailLog\Tests\Proofs\Correlation\AttemptObserver;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\LegacyRowMapper;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\Outcome;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\SourceResolver;
use WPVibes\WPMailLog\Tests\Proofs\Storage\AttemptWriter;
use WPVibes\WPMailLog\Tests\Proofs\Storage\DetailsReader;
use WPVibes\WPMailLog\Tests\Proofs\Storage\Provisioner;

/**
 * The candidate Phase 1 data flow on real hooks and real tables: one legacy
 * row per observed attempt in v1.1.6 format, a details row keyed by that row's
 * identity, and the outcome written by attempt UUID.
 *
 * @coversNothing
 * @group proofs
 */
final class EndToEndTest extends ProofTestCase {

	/**
	 * Outcomes and statuses end up on the right rows, including nested mail.
	 */
	public function test_outcomes_land_on_the_right_rows(): void {
		global $wpdb;
		$provisioner = new Provisioner( $wpdb );
		$this->assertTrue( $provisioner->provision( time() )->is_ready() );
		$writer   = new AttemptWriter( $wpdb, $provisioner );
		$resolver = SourceResolver::for_wordpress( dirname( __DIR__, 3 ) );
		$ids      = array();

		$observer = new AttemptObserver(
			static function ( Outcome $outcome ) use ( $writer ): void {
				$writer->complete( $outcome->attempt_uuid, $outcome->status, $outcome->reason, $outcome->error_code, $outcome->error_message, gmdate( 'Y-m-d H:i:s' ), $outcome->duration_ms );
			},
			static function ( string $uuid, array $atts ) use ( $writer, $resolver, &$ids ): void {
				$source                           = $resolver->resolve_current();
				$result                           = $writer->record(
					LegacyRowMapper::map( $atts, current_time( 'mysql' ), current_time( 'mysql', true ) ),
					$uuid,
					current_time( 'mysql', true ),
					array(
						'source_type'       => $source['type'],
						'source_slug'       => $source['slug'],
						'source_confidence' => $source['confidence'],
						'context'           => SourceResolver::context(),
					)
				);
				$ids[ (string) $atts['subject'] ] = $result['legacy_id'];
			}
		);
		$observer->register();

		$mailer = $GLOBALS['phpmailer'];
		$this->assertInstanceOf( ScriptedMailer::class, $mailer );
		$mailer->script = array( true, false, true );
		$alert          = static function (): void {
			wp_mail( 'admin@example.test', 'Alert', 'A mail failed' );
		};
		add_action( 'wp_mail_failed', $alert );

		$this->assertTrue( wp_mail( 'one@example.test', 'First', 'Body' ) );
		$this->assertFalse( wp_mail( 'two@example.test', 'Second', 'Body' ) );
		$short = static fn (): bool => true;
		add_filter( 'pre_wp_mail', $short );
		$this->assertTrue( wp_mail( 'three@example.test', 'Third', 'Body' ) );
		remove_filter( 'pre_wp_mail', $short );

		remove_action( 'wp_mail_failed', $alert );
		$observer->finish();
		$observer->unregister();

		$reader   = new DetailsReader( $wpdb, $provisioner );
		$statuses = array_column( $reader->page( 10, 0 ), 'status', 'subject' );
		$this->assertSame(
			array(
				'Third'  => 'externally_handled',
				'Alert'  => 'sent',
				'Second' => 'failed',
				'First'  => 'sent',
			),
			$statuses
		);
		$this->assertSame( 'phpmailer_42', $reader->entry( $ids['Second'] )['error_code'] );

		$detail = $wpdb->get_row( $wpdb->prepare( 'SELECT source_type, source_slug, context, error_message FROM %i d JOIN %i e ON e.id = d.entry_id WHERE e.subject = %s', self::details_table(), self::legacy_table(), 'Second' ), ARRAY_A );
		$this->assertIsArray( $detail );
		$this->assertStringNotContainsString( '@', (string) $detail['error_message'] );
		$this->assertStringNotContainsString( '/', (string) $detail['source_slug'] );
		Evidence::record( 'end_to_end.statuses', $statuses );
		Evidence::record( 'end_to_end.source_of_test_call', array_intersect_key( $detail, array_flip( array( 'source_type', 'source_slug', 'context' ) ) ) );
	}
}

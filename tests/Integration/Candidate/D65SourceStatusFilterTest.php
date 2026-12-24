<?php
/**
 * D65: Source and Status conditions in wml/v2.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Application\Logs\LogQuery;
use WPVibes\WPMailLog\Infrastructure\WordPress\SourceResolver;

/**
 * The filter builder's Source and Status fields: Source compares the stored
 * source (`type:slug`, or `old` for old-table rows); Status compares the badge
 * the list shows (Logged, Failed, Failure in request, old table). Both take
 * only "is" and "is not", combine with AND or OR like the text fields, and are
 * never accepted by v1.
 *
 * @covers \WPVibes\WPMailLog\Application\Logs\LogList
 * @covers \WPVibes\WPMailLog\Application\Logs\LogQuery
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\EmailRepository
 * @covers \WPVibes\WPMailLog\Infrastructure\WordPress\LegacyEntryRepository
 * @covers \WPVibes\WPMailLog\Rest\V2\LogRoutes
 * @group candidate
 * @group decision-d65
 */
final class D65SourceStatusFilterTest extends V2TestCase {

	/**
	 * WordPress core's stored source.
	 */
	private const CORE = 'core:wordpress'; // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- The stored slug.

	private const R1 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
	private const R2 = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
	private const R3 = 'cccccccccccccccccccccccccccccccc';

	/**
	 * A condition.
	 *
	 * @param string $key      Field.
	 * @param string $operator Rule.
	 * @param string $value    Value.
	 * @return array{key: string, operator: string, value: string}
	 */
	private static function condition( string $key, string $operator, string $value ): array {
		return array(
			'key'      => $key,
			'operator' => $operator,
			'value'    => $value,
		);
	}

	/**
	 * List parameters for conditions.
	 *
	 * @param list<array{key: string, operator: string, value: string}> $conditions Conditions.
	 * @param string                                                    $relation   AND or OR.
	 * @return array<string, mixed>
	 */
	private static function where( array $conditions, string $relation = 'AND' ): array {
		return array(
			'filter'   => $conditions,
			'relation' => $relation,
		);
	}

	/**
	 * Each Status value lists exactly the rows that show that badge.
	 */
	public function test_status_matches_the_badges(): void {
		$in_request = $this->insert_email( array( 'call_no' => 1 ) );
		$failed     = $this->insert_email( array( 'call_no' => 2 ) );
		$marked     = $this->insert_email(
			array(
				'request_id' => self::R2,
				'call_no'    => 1,
			)
		);
		$logged     = $this->insert_email(
			array(
				'request_id' => self::R3,
				'call_no'    => 1,
			)
		);
		$old        = $this->insert_legacy();
		$this->insert_failure( self::R1, 2 );
		$this->insert_failure( self::R2, 0 ); // A request marker, not a label.

		$status = static fn( string $operator, string $value ): array => self::where( array( self::condition( 'status', $operator, $value ) ) );

		$this->assertSame( array( "email:{$failed}" ), $this->listed( $status( '=', 'failed' ) ) );
		$this->assertEqualsCanonicalizing( array( "email:{$in_request}", "email:{$marked}" ), $this->listed( $status( '=', 'request' ) ) );
		$this->assertSame( array( "email:{$logged}" ), $this->listed( $status( '=', 'logged' ) ) );
		$this->assertSame( array( "old:{$old}" ), $this->listed( $status( '=', 'old' ) ) );
		$this->assertEqualsCanonicalizing(
			array( "email:{$in_request}", "email:{$marked}", "email:{$logged}", "old:{$old}" ),
			$this->listed( $status( '!=', 'failed' ) )
		);
		$this->assertSame( 4, $this->data( '/wml/v2/logs', $status( '!=', 'failed' ) )['total'] );
		$this->assertCount( 4, $this->listed( $status( '!=', 'old' ) ) );
	}

	/**
	 * Without any failure, every new email is Logged and none Failed.
	 */
	public function test_status_without_failures(): void {
		$email = $this->insert_email();

		$this->assertSame( array(), $this->listed( self::where( array( self::condition( 'status', '=', 'failed' ) ) ) ) );
		$this->assertSame( array(), $this->listed( self::where( array( self::condition( 'status', '=', 'request' ) ) ) ) );
		$this->assertSame( array( "email:{$email}" ), $this->listed( self::where( array( self::condition( 'status', '=', 'logged' ) ) ) ) );
	}

	/**
	 * Source compares type and slug as stored; old rows match only `old`.
	 */
	public function test_source(): void {
		$plugin  = $this->insert_email();
		$core    = $this->insert_email(
			array(
				'source_type' => 'core',
				'source_slug' => 'wordpress',
			)
		);
		$theme   = $this->insert_email(
			array(
				'source_type' => 'theme',
				'source_slug' => 'synthetic-plugin',
			)
		);
		$unknown = $this->insert_email(
			array(
				'source_type' => 'unknown',
				'source_slug' => '',
			)
		);
		$old     = $this->insert_legacy();

		$source = static fn( string $operator, string $value ): array => self::where( array( self::condition( 'source', $operator, $value ) ) );

		$this->assertSame( array( "email:{$plugin}" ), $this->listed( $source( '=', 'plugin:synthetic-plugin' ) ) );
		$this->assertSame( array( "email:{$theme}" ), $this->listed( $source( '=', 'theme:synthetic-plugin' ) ) );
		$this->assertSame( array( "email:{$core}" ), $this->listed( $source( '=', self::CORE ) ) );
		$this->assertSame( array( "email:{$unknown}" ), $this->listed( $source( '=', 'unknown:' ) ) );
		$this->assertSame( array( "old:{$old}" ), $this->listed( $source( '=', 'old' ) ) );
		$this->assertSame( array(), $this->listed( $source( '=', 'plugin:other' ) ) );
		$this->assertEqualsCanonicalizing(
			array( "email:{$core}", "email:{$theme}", "email:{$unknown}", "old:{$old}" ),
			$this->listed( $source( '!=', 'plugin:synthetic-plugin' ) )
		);
		$this->assertSame( 4, $this->data( '/wml/v2/logs', $source( '!=', 'plugin:synthetic-plugin' ) )['total'] );
	}

	/**
	 * Source and Status combine with the text fields, with AND or OR, in both tables.
	 */
	public function test_combined_with_text_conditions(): void {
		$invoice = $this->insert_email( array( 'subject' => 'Invoice 1' ) );
		$core    = $this->insert_email(
			array(
				'subject'     => 'Hello',
				'source_type' => 'core',
				'source_slug' => 'wordpress',
			)
		);
		$failed  = $this->insert_email(
			array(
				'subject'    => 'Other',
				'request_id' => self::R2,
				'call_no'    => 1,
			)
		);
		$this->insert_email( array( 'subject' => 'Nothing' ) );
		$old = $this->insert_legacy( array( 'subject' => 'Old invoice' ) );
		$this->insert_legacy( array( 'subject' => 'Old other' ) );
		$this->insert_failure( self::R2, 1 );

		$any = self::where(
			array(
				self::condition( 'subject', 'LIKE', 'invoice' ),
				self::condition( 'source', '=', 'core:wordpress' ),
				self::condition( 'status', '=', 'failed' ),
			),
			'OR'
		);
		$this->assertEqualsCanonicalizing( array( "email:{$invoice}", "email:{$core}", "email:{$failed}", "old:{$old}" ), $this->listed( $any ) );
		$this->assertSame( 4, $this->data( '/wml/v2/logs', $any )['total'] );

		$all = self::where(
			array(
				self::condition( 'source', '=', 'plugin:synthetic-plugin' ),
				self::condition( 'status', '=', 'failed' ),
			)
		);
		$this->assertSame( array( "email:{$failed}" ), $this->listed( $all ) );
		$this->assertSame( 1, $this->data( '/wml/v2/logs', $all )['total'] );

		$old_only = self::where(
			array(
				self::condition( 'status', '=', 'old' ),
				self::condition( 'subject', 'LIKE', 'invoice' ),
			)
		);
		$this->assertSame( array( "old:{$old}" ), $this->listed( $old_only ) );
	}

	/**
	 * Text rules and unknown values are dropped; v1 never accepts the new fields.
	 */
	public function test_invalid_conditions(): void {
		$v2 = LogQuery::from_v2(
			array(
				'filter' => array(
					self::condition( 'status', 'LIKE', 'failed' ),
					self::condition( 'status', '=', 'bounced' ),
					self::condition( 'source', '=', 'plugin:Bad Slug' ),
					self::condition( 'source', '=', 'vendor:x' ),
					self::condition( 'source', '=', 'unknown:x' ),
					self::condition( 'source', '!=', 'unknown:' ),
				),
			)
		);
		$this->assertSame( array( self::condition( 'source', '!=', 'unknown:' ) ), $v2->filters );

		$v1 = LogQuery::from_v1( array( 'filter' => array( self::condition( 'status', '=', 'failed' ) ) ), time() );
		$this->assertSame( array(), $v1->filters );

		$response = $this->get( '/wml/v2/logs', self::where( array( self::condition( 'body', '=', 'x' ) ) ) );
		$this->assertSame( 400, $response->get_status() );
	}

	/**
	 * The query flags that decide which lookups run: the Failed IDs for any
	 * Status condition, and key lookups instead of the date index when every
	 * match must be Failed.
	 */
	public function test_query_flags(): void {
		$failed = LogQuery::from_v2( self::where( array( self::condition( 'status', '=', 'failed' ) ) ) );
		$this->assertTrue( $failed->uses_failures() );
		$this->assertTrue( $failed->selective_status() );
		$this->assertTrue( $failed->narrowed() );

		$logged = LogQuery::from_v2( self::where( array( self::condition( 'status', '=', 'logged' ) ) ) );
		$this->assertTrue( $logged->uses_failures() );
		$this->assertFalse( $logged->selective_status() );

		$either = LogQuery::from_v2( self::where( array( self::condition( 'status', '=', 'failed' ), self::condition( 'subject', 'LIKE', 'x' ) ), 'OR' ) );
		$this->assertFalse( $either->selective_status() );

		$source = LogQuery::from_v2( self::where( array( self::condition( 'source', '=', 'core:wordpress' ) ) ) );
		$this->assertFalse( $source->uses_failures() );
	}

	/**
	 * The Source choices: core first, installed plugins and themes, sources of
	 * recent emails (a removed plugin), and Unknown, sorted by type then slug.
	 */
	public function test_sources_route(): void {
		$this->insert_email();
		$this->insert_email(
			array(
				'source_type' => 'plugin',
				'source_slug' => 'removed-plugin',
			)
		);
		$data = $this->data( '/wml/v2/logs/sources' );
		$this->assertIsArray( $data['sources'] );
		$tokens = array_map( static fn( array $source ): string => $source['type'] . ':' . $source['slug'], $data['sources'] );

		$this->assertSame( self::CORE, $tokens[0] );
		$this->assertSame( 'unknown:', $tokens[ count( $tokens ) - 1 ] );
		$this->assertContains( 'plugin:removed-plugin', $tokens );
		$this->assertContains( 'plugin:synthetic-plugin', $tokens );
		$this->assertContains( 'theme:' . sanitize_key( get_stylesheet() ), $tokens );
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( get_plugins() ) as $file ) {
			$this->assertContains( 'plugin:' . SourceResolver::slug( (string) $file ), $tokens );
		}
		$this->assertSame( array_values( array_unique( $tokens ) ), $tokens );
		$types  = array_map( static fn( array $source ): string => $source['type'], $data['sources'] );
		$order  = array_flip( LogQuery::SOURCE_TYPES );
		$ranks  = array_map( static fn( string $type ): int => $order[ $type ], $types );
		$sorted = $ranks;
		sort( $sorted );
		$this->assertSame( $sorted, $ranks );
	}

	/**
	 * Only administrators get the Source choices.
	 */
	public function test_sources_route_needs_manage_options(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->get( '/wml/v2/logs/sources' )->get_status() );
	}
}

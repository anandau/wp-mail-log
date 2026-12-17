<?php
/**
 * Tests for platform requirement checks.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Unit\Bootstrap;

use PHPUnit\Framework\TestCase;
use WPVibes\WPMailLog\Bootstrap\Requirements;

/**
 * Checks PHP and WordPress floor comparisons.
 *
 * @covers \WPVibes\WPMailLog\Bootstrap\Requirements
 */
final class RequirementsTest extends TestCase {

	/**
	 * Supported floors and newer versions pass.
	 *
	 * @dataProvider supported_versions
	 *
	 * @param string $php       PHP version.
	 * @param string $wordpress WordPress version.
	 */
	public function test_supported_versions_meet_requirements( string $php, string $wordpress ): void {
		$requirements = new Requirements();

		$this->assertSame( array(), $requirements->unmet( $php, $wordpress ) );
		$this->assertTrue( $requirements->are_met( $php, $wordpress ) );
	}

	/**
	 * Supported version pairs.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function supported_versions(): array {
		return array(
			'exact floors'       => array( '8.1.0', '6.9' ),
			'floor patch'        => array( '8.1.0', '6.9.1' ),
			'newer'              => array( '8.4.10', '7.0' ),
			'php with extra tag' => array( '8.3.1-1ubuntu1', '6.9.4' ),
			'php build suffix'   => array( '8.2.27+deb12u1', '6.9.4' ),
			'wp beta of newer'   => array( '8.1.0', '7.0-beta2-61234-src' ),
		);
	}

	/**
	 * Versions below a floor are reported with the required and actual value.
	 */
	public function test_reports_each_unmet_requirement(): void {
		$unmet = ( new Requirements() )->unmet( '8.0.30', '6.8.3' );

		$this->assertSame(
			array(
				'php' => array(
					'required' => '8.1',
					'actual'   => '8.0.30',
				),
				'wp'  => array(
					'required' => '6.9',
					'actual'   => '6.8.3',
				),
			),
			$unmet
		);
	}

	/**
	 * A pre-release of the minimum WordPress version is below the floor.
	 */
	public function test_wordpress_prerelease_of_floor_is_unmet(): void {
		$unmet = ( new Requirements() )->unmet( '8.1.0', '6.9-RC1' );

		$this->assertSame( array( 'wp' ), array_keys( $unmet ) );
	}

	/**
	 * Empty or non-numeric versions are never treated as supported.
	 *
	 * @dataProvider unparsable_versions
	 *
	 * @param string $version Unparsable version string.
	 */
	public function test_unparsable_versions_are_unmet( string $version ): void {
		$requirements = new Requirements();

		$this->assertArrayHasKey( 'php', $requirements->unmet( $version, '6.9' ) );
		$this->assertArrayHasKey( 'wp', $requirements->unmet( '8.1.0', $version ) );
	}

	/**
	 * Unparsable version strings.
	 *
	 * @return array<string, array{string}>
	 */
	public static function unparsable_versions(): array {
		return array(
			'empty'                => array( '' ),
			'word'                 => array( 'trunk' ),
			'leading v'            => array( 'v9.0' ),
			'garbage after number' => array( '9garbage' ),
			'garbage after minor'  => array( '9.1garbage' ),
			'trailing dot'         => array( '9.' ),
			'too many parts'       => array( '9.1.2.3.4' ),
			'whitespace'           => array( ' 9.0' ),
			'trailing newline'     => array( "9.0\n" ),
		);
	}

	/**
	 * PHP's attached pre-release format parses and compares below the release.
	 */
	public function test_php_attached_prerelease(): void {
		$requirements = new Requirements( '8.5' );

		$this->assertArrayHasKey( 'php', $requirements->unmet( '8.5.0RC1', '6.9' ) );
		$this->assertArrayHasKey( 'php', $requirements->unmet( '8.5.0-dev', '6.9' ) );
		$this->assertArrayHasKey( 'php', $requirements->unmet( '8.5RC1', '6.9' ) );
		$this->assertTrue( $requirements->are_met( '8.5.1RC1', '6.9' ) );
	}

	/**
	 * Floors compare equal regardless of how many numeric parts are given.
	 */
	public function test_part_count_does_not_change_result(): void {
		$requirements = new Requirements( '8.1', '6.9.0' );

		$this->assertTrue( $requirements->are_met( '8.1', '6.9' ) );
		$this->assertTrue( $requirements->are_met( '8.1.0.0', '6.9.0' ) );
		$this->assertArrayHasKey( 'wp', $requirements->unmet( '8.1.0', '6.9.0-RC1' ) );
		$this->assertArrayHasKey( 'wp', $requirements->unmet( '8.1.0', '6.8.9' ) );
	}

	/**
	 * Custom floors are honoured.
	 */
	public function test_custom_floors(): void {
		$requirements = new Requirements( '8.2', '7.0' );

		$this->assertSame( array( 'php', 'wp' ), array_keys( $requirements->unmet( '8.1.30', '6.9.4' ) ) );
	}
}

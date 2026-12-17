<?php
/**
 * Tests for the generated admin asset manifest.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Unit\Admin;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use WPVibes\WPMailLog\Admin\AssetManifest;

/**
 * Validates loading of generated admin asset manifests.
 *
 * @covers \WPVibes\WPMailLog\Admin\AssetManifest
 */
final class AssetManifestTest extends TestCase {

	/**
	 * Temporary files created by a test.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	/**
	 * Removes temporary files.
	 */
	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
			}
		}
		parent::tearDown();
	}

	/**
	 * A manifest in the format @wordpress/scripts generates is accepted.
	 */
	public function test_loads_generated_manifest_file(): void {
		$path = $this->write_fixture(
			"<?php return array('dependencies' => array('react-jsx-runtime', 'wp-components', 'wp-element', 'wp-i18n'), 'version' => 'c93df5ece2b4966f07af');"
		);

		$manifest = AssetManifest::from_file( $path );

		$this->assertSame( array( 'react-jsx-runtime', 'wp-components', 'wp-element', 'wp-i18n' ), $manifest->dependencies );
		$this->assertSame( 'c93df5ece2b4966f07af', $manifest->version );
	}

	/**
	 * A missing manifest fails with a message that contains no filesystem path.
	 */
	public function test_missing_file_is_rejected_without_exposing_path(): void {
		$path = sys_get_temp_dir() . '/wml-missing-' . bin2hex( random_bytes( 6 ) ) . '.asset.php';

		try {
			AssetManifest::from_file( $path );
			$this->fail( 'Expected an exception for a missing manifest.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertStringNotContainsString( sys_get_temp_dir(), $e->getMessage() );
		}
	}

	/**
	 * Malformed manifest data is rejected.
	 *
	 * @dataProvider malformed_manifests
	 *
	 * @param mixed $data Manifest data.
	 */
	public function test_rejects_malformed_data( mixed $data ): void {
		$this->expectException( InvalidArgumentException::class );

		AssetManifest::from_array( $data );
	}

	/**
	 * Malformed manifest values.
	 *
	 * @return array<string, array{mixed}>
	 */
	public static function malformed_manifests(): array {
		return array(
			'not an array'         => array( 'index.js' ),
			'missing dependencies' => array( array( 'version' => 'abc' ) ),
			'dependencies map'     => array(
				array(
					'dependencies' => array( 'element' => 'wp-element' ),
					'version'      => 'abc',
				),
			),
			'non-string handle'    => array(
				array(
					'dependencies' => array( 1 ),
					'version'      => 'abc',
				),
			),
			'unsafe handle'        => array(
				array(
					'dependencies' => array( '../wp-element' ),
					'version'      => 'abc',
				),
			),
			'missing version'      => array( array( 'dependencies' => array() ) ),
			'empty version'        => array(
				array(
					'dependencies' => array(),
					'version'      => '',
				),
			),
			'numeric version'      => array(
				array(
					'dependencies' => array(),
					'version'      => 1,
				),
			),
		);
	}

	/**
	 * Writes a temporary manifest file.
	 *
	 * @param string $contents File contents.
	 */
	private function write_fixture( string $contents ): string {
		$path = tempnam( sys_get_temp_dir(), 'wml-asset-' );
		$this->assertIsString( $path );
		file_put_contents( $path, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->files[] = $path;

		return $path;
	}
}

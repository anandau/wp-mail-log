<?php
/**
 * Integration tests: admin bundle against the running WordPress.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration;

use WP_UnitTestCase;
use WPVibes\WPMailLog\Admin\AssetManifest;
use WPVibes\WPMailLog\Bootstrap\Requirements;

/**
 * Checks the admin bundle against the WordPress version under test.
 *
 * @coversNothing
 */
final class AdminAssetDependenciesTest extends WP_UnitTestCase {

	/**
	 * The WordPress under test meets the plugin's own floor.
	 */
	public function test_running_wordpress_meets_requirements(): void {
		$this->assertSame(
			array(),
			( new Requirements() )->unmet( PHP_VERSION, (string) get_bloginfo( 'version' ) )
		);
	}

	/**
	 * Every script handle the built admin bundle depends on is provided by core.
	 *
	 * This proves the bundle uses WordPress-provided React and packages on the
	 * WordPress version under test. Requires `npm run build` beforehand.
	 */
	public function test_admin_bundle_dependencies_are_registered_core_scripts(): void {
		$manifest = AssetManifest::from_file( dirname( __DIR__, 2 ) . '/admin/build/index.asset.php' );

		$this->assertNotEmpty( $manifest->dependencies );

		$scripts = wp_scripts();
		foreach ( $manifest->dependencies as $handle ) {
			$this->assertTrue(
				$scripts->query( $handle, 'registered' ) instanceof \_WP_Dependency,
				sprintf( 'Script handle "%s" is not registered by WordPress.', $handle )
			);
		}
	}
}

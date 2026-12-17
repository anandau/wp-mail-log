<?php
/**
 * Proofs: source attribution from synthetic backtraces.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Unit\Proofs;

use PHPUnit\Framework\TestCase;
use WPVibes\WPMailLog\Tests\Proofs\Correlation\SourceResolver;

/**
 * Attribution uses only file locations, returns no paths, and falls back to
 * "core"/"unknown" with low confidence.
 *
 * @covers \WPVibes\WPMailLog\Tests\Proofs\Correlation\SourceResolver
 */
final class SourceResolverTest extends TestCase {

	/**
	 * Loads the WordPress helper functions the resolver uses.
	 */
	public static function setUpBeforeClass(): void {
		if ( ! function_exists( 'wp_normalize_path' ) ) {
			require_once __DIR__ . '/wp-path-functions.php';
		}
	}

	/**
	 * Origin cases.
	 *
	 * @dataProvider traces
	 *
	 * @param string[]                                              $files    Frame files, innermost first.
	 * @param array{type: string, slug: string, confidence: string} $expected Expected origin.
	 */
	public function test_resolves_origin( array $files, array $expected ): void {
		$resolver = new SourceResolver(
			array(
				'mu-plugin' => '/srv/site/wp-content/mu-plugins',
				'plugin'    => '/srv/site/wp-content/plugins',
				'theme'     => '/srv/site/wp-content/themes',
				'core'      => '/srv/site',
			),
			'/srv/site/wp-content/plugins/wp-mail-log'
		);
		$frames   = array_map( static fn ( string $file ): array => array( 'file' => $file ), $files );

		$this->assertSame( $expected, $resolver->resolve( $frames ) );
	}

	/**
	 * Synthetic traces.
	 *
	 * @return array<string, array{list<string>, array{type: string, slug: string, confidence: string}}>
	 */
	public static function traces(): array {
		$core = array( '/srv/site/wp-includes/pluggable.php', '/srv/site/wp-includes/class-wp-hook.php' );

		return array(
			'plugin directory'              => array(
				array_merge( $core, array( '/srv/site/wp-content/plugins/woocommerce/includes/emails/class-wc-email.php' ) ),
				array(
					'type'       => 'plugin',
					'slug'       => 'woocommerce',
					'confidence' => 'medium',
				),
			),
			'single-file mu-plugin'         => array(
				array_merge( $core, array( '/srv/site/wp-content/mu-plugins/site-alerts.php' ) ),
				array(
					'type'       => 'mu-plugin',
					'slug'       => 'site-alerts',
					'confidence' => 'medium',
				),
			),
			'theme'                         => array(
				array_merge( $core, array( '/srv/site/wp-content/themes/storefront/functions.php' ) ),
				array(
					'type'       => 'theme',
					'slug'       => 'storefront',
					'confidence' => 'medium',
				),
			),
			'own plugin frames are skipped' => array(
				array( '/srv/site/wp-content/plugins/wp-mail-log/classes/api.php', '/srv/site/wp-content/plugins/forms/send.php' ),
				array(
					'type'       => 'plugin',
					'slug'       => 'forms',
					'confidence' => 'medium',
				),
			),
			'core only (password reset)'    => array(
				array_merge( $core, array( '/srv/site/wp-login.php' ) ),
				array(
					'type'       => 'core',
					'slug'       => 'wordpress',
					'confidence' => 'low',
				),
			),
			'outside WordPress'             => array(
				array( '/opt/other/script.php' ),
				array(
					'type'       => 'unknown',
					'slug'       => '',
					'confidence' => 'low',
				),
			),
			'windows paths'                 => array(
				array( 'C:\\srv\\site\\wp-content\\plugins\\forms\\send.php' ),
				array(
					'type'       => 'unknown',
					'slug'       => '',
					'confidence' => 'low',
				),
			),
		);
	}

	/**
	 * Only the first MAX_FRAMES frames are inspected.
	 */
	public function test_frames_are_bounded(): void {
		$resolver = new SourceResolver(
			array(
				'plugin' => '/srv/site/wp-content/plugins',
				'core'   => '/srv/site',
			),
			''
		);
		$frames   = array_fill( 0, SourceResolver::MAX_FRAMES, array( 'file' => '/srv/site/wp-includes/plugin.php' ) );
		$frames[] = array( 'file' => '/srv/site/wp-content/plugins/deep/deep.php' );

		$this->assertSame( 'core', $resolver->resolve( $frames )['type'] );
	}
}

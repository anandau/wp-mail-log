<?php
/**
 * Tests for the integration-test safety guard.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Proves the destructive integration bootstrap refuses unsafe environments
 * before loading any external file or opening a database connection.
 *
 * Each case runs the bootstrap in a separate PHP process with an explicit,
 * minimal environment, so the developer's own shell variables cannot leak in.
 * Sentinel files write a marker if they are ever loaded.
 *
 * @coversNothing
 */
final class IntegrationBootstrapGuardTest extends TestCase {

	/**
	 * Temporary sandbox directory.
	 *
	 * @var string
	 */
	private string $sandbox;

	/**
	 * Marker written by any sentinel file that gets loaded.
	 *
	 * @var string
	 */
	private string $marker;

	/**
	 * Creates sentinel files.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->sandbox = sys_get_temp_dir() . '/wml-guard-' . bin2hex( random_bytes( 6 ) );
		$this->marker  = $this->sandbox . '/loaded.marker';

		$sentinel = '<?php file_put_contents( ' . var_export( $this->marker, true ) . ', __FILE__ );'; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Builds a PHP string literal for the sentinel file.

		mkdir( $this->sandbox . '/library/includes', 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test fixture.
		mkdir( $this->sandbox . '/core', 0777, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Test fixture.
		file_put_contents( $this->sandbox . '/foreign-config.php', $sentinel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		file_put_contents( $this->sandbox . '/library/includes/bootstrap.php', $sentinel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		file_put_contents( $this->sandbox . '/core/wp-settings.php', $sentinel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
	}

	/**
	 * Removes the sandbox.
	 */
	protected function tearDown(): void {
		foreach ( array( 'foreign-config.php', 'library/includes/bootstrap.php', 'core/wp-settings.php', 'loaded.marker' ) as $file ) {
			if ( is_file( $this->sandbox . '/' . $file ) ) {
				unlink( $this->sandbox . '/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test fixture cleanup.
			}
		}
		foreach ( array( 'library/includes', 'library', 'core', '' ) as $dir ) {
			if ( is_dir( $this->sandbox . '/' . $dir ) ) {
				rmdir( $this->sandbox . '/' . $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture cleanup.
			}
		}
		parent::tearDown();
	}

	/**
	 * Unsafe environments are refused with a clear reason and nothing is loaded.
	 *
	 * @dataProvider unsafe_environments
	 *
	 * @param array<string, string> $env             Environment for the bootstrap process.
	 * @param string                $expected_reason Text expected in the refusal message.
	 */
	public function test_refuses_unsafe_environment( array $env, string $expected_reason ): void {
		$env = array_map(
			fn ( string $value ): string => str_replace( '{sandbox}', $this->sandbox, $value ),
			$env
		);

		[ $exit_code, $stderr ] = $this->run_bootstrap( $env );

		$this->assertSame( 1, $exit_code );
		$this->assertStringContainsString( 'Refusing to run integration tests', $stderr );
		$this->assertStringContainsString( $expected_reason, $stderr );
		$this->assertFileDoesNotExist( $this->marker, 'A sentinel file was loaded before the guard refused.' );
	}

	/**
	 * Unsafe environment cases. `{sandbox}` is replaced with the fixture directory.
	 *
	 * @return array<string, array{array<string, string>, string}>
	 */
	public static function unsafe_environments(): array {
		$valid = array(
			'WML_DISPOSABLE_TEST' => '1',
			'WP_CORE_DIR'         => '{sandbox}/core',
			'WP_TESTS_DB_NAME'    => 'synthetic',
			'WP_TESTS_DB_USER'    => 'synthetic',
			'WP_TESTS_DB_HOST'    => '127.0.0.1:1',
		);

		return array(
			'disposable flag missing'   => array(
				array_diff_key( $valid, array( 'WML_DISPOSABLE_TEST' => true ) ),
				'WML_DISPOSABLE_TEST=1',
			),
			'disposable flag not 1'     => array(
				array_merge( $valid, array( 'WML_DISPOSABLE_TEST' => 'yes' ) ),
				'WML_DISPOSABLE_TEST=1',
			),
			'foreign tests config'      => array(
				array_merge( $valid, array( 'WP_PHPUNIT__TESTS_CONFIG' => '{sandbox}/foreign-config.php' ) ),
				'WP_PHPUNIT__TESTS_CONFIG',
			),
			'foreign test library'      => array(
				array_merge( $valid, array( 'WP_TESTS_DIR' => '{sandbox}/library' ) ),
				'WP_TESTS_DIR',
			),
			'table prefix override'     => array(
				array_merge( $valid, array( 'WP_PHPUNIT__TABLE_PREFIX' => 'wp_' ) ),
				'WP_PHPUNIT__TABLE_PREFIX',
			),
			'core dir missing'          => array(
				array_diff_key( $valid, array( 'WP_CORE_DIR' => true ) ),
				'WP_CORE_DIR',
			),
			'database name missing'     => array(
				array_diff_key( $valid, array( 'WP_TESTS_DB_NAME' => true ) ),
				'WP_TESTS_DB_NAME',
			),
			'database user missing'     => array(
				array_diff_key( $valid, array( 'WP_TESTS_DB_USER' => true ) ),
				'WP_TESTS_DB_USER',
			),
			'database host empty'       => array(
				array_merge( $valid, array( 'WP_TESTS_DB_HOST' => '' ) ),
				'WP_TESTS_DB_HOST',
			),
			'core dir is not WordPress' => array(
				array_merge( $valid, array( 'WP_CORE_DIR' => '{sandbox}/library' ) ),
				'not a WordPress core directory',
			),
		);
	}

	/**
	 * Runs the integration bootstrap in a separate PHP process.
	 *
	 * @param array<string, string> $env Complete environment for the process.
	 * @return array{int, string} Exit code and standard error output.
	 */
	private function run_bootstrap( array $env ): array {
		$bootstrap = dirname( __DIR__ ) . '/Integration/bootstrap.php';
		$process   = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Runs the guard in an isolated process.
			array( PHP_BINARY, '-n', $bootstrap ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			null,
			$env
		);
		$this->assertIsResource( $process );

		stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Process pipe.
		fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Process pipe.

		return array( proc_close( $process ), $stderr );
	}
}

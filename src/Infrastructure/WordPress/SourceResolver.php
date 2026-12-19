<?php
/**
 * Source attribution (ported from the Phase 0B-2 proof, report §4).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Infrastructure\WordPress;

/**
 * Best-effort origin of a wp_mail() call from a bounded, argument-free backtrace.
 *
 * Returns only a type, a slug and a confidence: never file paths, line
 * numbers or arguments. The first frame outside WordPress core and outside
 * WP Mail Log itself decides the origin.
 */
final class SourceResolver {

	public const MAX_FRAMES = 40;

	/**
	 * Creates a resolver.
	 *
	 * @param array<string, string> $roots   Normalized directories: plugins, mu-plugins, themes, core (ABSPATH).
	 * @param string                $own_dir This plugin's directory, always skipped.
	 */
	public function __construct(
		private readonly array $roots,
		private readonly string $own_dir,
	) {}

	/**
	 * Resolver for the running WordPress installation.
	 *
	 * @param string $own_dir This plugin's directory.
	 */
	public static function for_wordpress( string $own_dir ): self {
		return new self(
			array(
				'mu-plugin' => wp_normalize_path( WPMU_PLUGIN_DIR ),
				'plugin'    => wp_normalize_path( WP_PLUGIN_DIR ),
				'theme'     => wp_normalize_path( get_theme_root() ),
				'core'      => wp_normalize_path( ABSPATH ),
			),
			wp_normalize_path( $own_dir )
		);
	}

	/**
	 * Captures and resolves the current call stack.
	 *
	 * @return array{type: string, slug: string, confidence: string}
	 */
	public function resolve_current(): array {
		return $this->resolve( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, self::MAX_FRAMES ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Bounded, argument-free origin detection.
	}

	/**
	 * Resolves frames (innermost first) to an origin.
	 *
	 * @param array<array<string, mixed>> $frames Backtrace frames, innermost first.
	 * @return array{type: string, slug: string, confidence: string}
	 */
	public function resolve( array $frames ): array {
		$saw_core = false;
		foreach ( array_slice( $frames, 0, self::MAX_FRAMES ) as $frame ) {
			if ( ! isset( $frame['file'] ) || ! is_string( $frame['file'] ) ) {
				continue;
			}
			$file = wp_normalize_path( $frame['file'] );
			if ( '' !== $this->own_dir && str_starts_with( $file, trailingslashit( $this->own_dir ) ) ) {
				continue;
			}
			// Check the most specific roots first (mu-plugins/plugins/themes live under ABSPATH).
			foreach ( array( 'mu-plugin', 'plugin', 'theme' ) as $type ) {
				$root = trailingslashit( $this->roots[ $type ] ?? '' );
				if ( '/' !== $root && str_starts_with( $file, $root ) ) {
					$slug = self::slug( substr( $file, strlen( $root ) ) );
					// The column holds 100 characters; a longer slug is not shortened (D34).
					return strlen( $slug ) <= 100 && '' !== $slug
						? array(
							'type'       => $type,
							'slug'       => $slug,
							'confidence' => 'medium',
						)
						: array(
							'type'       => 'unknown',
							'slug'       => '',
							'confidence' => 'low',
						);
				}
			}
			$core = trailingslashit( $this->roots['core'] ?? '' );
			if ( '/' !== $core && str_starts_with( $file, $core ) ) {
				$saw_core = true;
			}
		}

		return array(
			'type'       => $saw_core ? 'core' : 'unknown',
			'slug'       => $saw_core ? 'wordpress' : '',
			'confidence' => 'low',
		);
	}

	/**
	 * Execution context of the current request.
	 */
	public static function context(): string {
		return match ( true ) {
			defined( 'WP_CLI' ) && WP_CLI                => 'cli',
			wp_doing_cron()                              => 'cron',
			defined( 'REST_REQUEST' ) && REST_REQUEST    => 'rest',
			wp_doing_ajax()                              => 'ajax',
			is_admin()                                   => 'admin',
			default                                      => 'frontend',
		};
	}

	/**
	 * Directory or file slug of a path relative to a root.
	 *
	 * @param string $relative Path below the root.
	 */
	private static function slug( string $relative ): string {
		$first = explode( '/', ltrim( $relative, '/' ) )[0];

		return sanitize_key( (string) preg_replace( '/\.php$/', '', $first ) );
	}
}

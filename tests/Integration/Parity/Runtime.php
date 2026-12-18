<?php
/**
 * Runtime under characterization (Phase 1A parity harness).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Parity;

/**
 * A runtime the parity suite can run against.
 *
 * 1A ships only LegacyRuntime (v1.1.6). Checkpoint 1B adds the candidate
 * runtime; the same tests then run against both (docs/PHASE_1_PLAN.md).
 * Every hook a runtime registers is registered inside the current test, so
 * WP_UnitTestCase restores the hook table afterwards.
 */
interface Runtime {

	/**
	 * Short runtime name for messages.
	 */
	public function name(): string;

	/**
	 * Registers the capture filter on wp_mail.
	 */
	public function boot_capture(): void;

	/**
	 * Registers the wml/v1 REST routes on the given server.
	 *
	 * @param \WP_REST_Server $server REST server for this test.
	 */
	public function boot_rest( \WP_REST_Server $server ): void;

	/**
	 * Registers admin and lifecycle hooks (menu, assets, table check).
	 */
	public function boot_admin(): void;
}

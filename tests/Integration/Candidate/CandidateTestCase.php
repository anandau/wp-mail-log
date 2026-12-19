<?php
/**
 * Base class for decision tests on the rebuilt runtime.
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Integration\Candidate;

use WPVibes\WPMailLog\Rest\V1\V1Id;
use WPVibes\WPMailLog\Tests\Integration\Parity\CandidateRuntime;
use WPVibes\WPMailLog\Tests\Integration\Parity\ParityTestCase;
use WPVibes\WPMailLog\Tests\Integration\Parity\Runtime;

/**
 * Same harness as the parity suite, always on the candidate runtime.
 */
abstract class CandidateTestCase extends ParityTestCase {

	/**
	 * The rebuilt runtime.
	 */
	protected static function make_runtime(): Runtime {
		return new CandidateRuntime();
	}

	/**
	 * The candidate runtime of the current test.
	 */
	protected function candidate(): CandidateRuntime {
		$this->assertInstanceOf( CandidateRuntime::class, $this->runtime );

		return $this->runtime;
	}

	/**
	 * Omission totals by reason, counts only.
	 *
	 * @return array<string, int>
	 */
	protected function omission_counts(): array {
		return array_map( static fn( array $total ): int => $total['count'], $this->candidate()->omissions()->totals() );
	}

	/**
	 * Overwrites columns of a stored email, for states a fixture row cannot express.
	 *
	 * @param int                  $id      v1 ID from insert_row().
	 * @param array<string, mixed> $columns Column values; arrays are stored as JSON.
	 */
	protected function update_email( int $id, array $columns ): void {
		global $wpdb;
		foreach ( $columns as $column => $value ) {
			if ( is_array( $value ) ) {
				$columns[ $column ] = (string) json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Same encoding as capture.
			}
		}
		$this->assertSame( 1, $wpdb->update( $this->runtime->table(), $columns, array( 'email_id' => $id - V1Id::OFFSET ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Fixture in the disposable database.
	}

	/**
	 * Stores an email whose attachments are the given absolute paths, as capture stores them.
	 *
	 * @param string[] $paths Absolute paths.
	 *
	 * @phpstan-param list<string> $paths
	 */
	protected function insert_with_paths( array $paths ): int {
		$id = $this->insert_row();
		$this->update_email(
			$id,
			array(
				'attachments' => array_map(
					static fn( string $path ): array => array(
						'path' => $path,
						'name' => null,
					),
					$paths
				),
			)
		);

		return $id;
	}

	/**
	 * Raw rows of the email table, oldest first.
	 *
	 * @return list<array<string, string|null>>
	 */
	protected function stored(): array {
		global $wpdb;

		return array_values( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY email_id ASC', $this->runtime->table() ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the disposable database.
	}

	/**
	 * Every legacy table row, oldest first: the old table must never change (D35).
	 *
	 * @return list<array<string, string|null>>
	 */
	protected function legacy_rows(): array {
		global $wpdb;

		return array_values( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC', self::table() ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Reads the disposable database.
	}
}

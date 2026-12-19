<?php
/**
 * Request ID, call numbers and the open call (D38).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Application\Capture;

/**
 * Request-local state that links observed failures to the emails of the same
 * PHP request, without timestamps (docs/PHASE_1C_STORAGE.md, D38):
 * - one random request ID per request;
 * - every wp_mail call gets the next number 1..65,535, counting calls whose
 *   logging fails; later calls get 0, so a number is never reused (round 7, F12);
 * - the open call is the number of the call still in progress, 0 when none is.
 */
final class RequestContext {

	/**
	 * Highest call number; the columns are SMALLINT UNSIGNED.
	 */
	public const MAX_CALL = 65535;

	/**
	 * Request ID, created on first use.
	 *
	 * @var string
	 */
	private string $request_id = '';

	/**
	 * Calls seen in this request, uncapped.
	 *
	 * @var int
	 */
	private int $calls = 0;

	/**
	 * Number of the call in progress, or 0.
	 *
	 * @var int
	 */
	private int $open = 0;

	/**
	 * Creates the context.
	 *
	 * @param (callable(): string)|null $id_source Test-only request ID source.
	 */
	public function __construct( private readonly mixed $id_source = null ) {}

	/**
	 * This request's random ID: 32 lowercase hex characters.
	 */
	public function request_id(): string {
		if ( '' === $this->request_id ) {
			$id               = is_callable( $this->id_source ) ? ( $this->id_source )() : bin2hex( random_bytes( 16 ) );
			$this->request_id = is_string( $id ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $id ) ? $id : bin2hex( random_bytes( 16 ) );
		}

		return $this->request_id;
	}

	/**
	 * Starts a wp_mail call: numbers it and marks it open.
	 *
	 * @return int The call number, or 0 beyond MAX_CALL.
	 */
	public function begin_call(): int {
		++$this->calls;
		$this->open = $this->calls <= self::MAX_CALL ? $this->calls : 0;

		return $this->open;
	}

	/**
	 * Number of the call in progress, or 0.
	 */
	public function open_call(): int {
		return $this->open;
	}

	/**
	 * Ends the call in progress (success, failure or another plugin took over).
	 */
	public function close(): void {
		$this->open = 0;
	}
}

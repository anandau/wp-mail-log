<?php
/**
 * Request ID, call numbers and the open call (D38).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Unit\Capture;

use PHPUnit\Framework\TestCase;
use WPVibes\WPMailLog\Application\Capture\RequestContext;

/**
 * Request-local call tracking.
 *
 * @covers \WPVibes\WPMailLog\Application\Capture\RequestContext
 */
final class RequestContextTest extends TestCase {

	/**
	 * The request ID is 32 lowercase hex characters and stable within a request.
	 */
	public function test_request_id_is_random_hex_and_stable(): void {
		$context = new RequestContext();
		$id      = $context->request_id();

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $id );
		$this->assertSame( $id, $context->request_id() );
		$this->assertNotSame( $id, ( new RequestContext() )->request_id() );
	}

	/**
	 * A malformed injected ID is replaced by a random one.
	 */
	public function test_malformed_injected_id_is_replaced(): void {
		$context = new RequestContext( static fn(): string => 'not-hex' );

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $context->request_id() );
	}

	/**
	 * Calls are numbered from 1 and the open call follows begin and close.
	 */
	public function test_calls_are_numbered_and_closed(): void {
		$context = new RequestContext();
		$this->assertSame( 0, $context->open_call() );

		$this->assertSame( 1, $context->begin_call() );
		$this->assertSame( 1, $context->open_call() );
		$context->close();
		$this->assertSame( 0, $context->open_call() );

		$this->assertSame( 2, $context->begin_call() );
		$this->assertSame( 3, $context->begin_call(), 'A nested call replaces the open call.' );
		$this->assertSame( 3, $context->open_call() );
	}

	/**
	 * Calls after 65,535 get 0, so no positive number is ever reused (round 7, F12).
	 */
	public function test_calls_beyond_the_range_get_zero(): void {
		$context = new RequestContext();
		for ( $i = 1; $i <= 65533; $i++ ) {
			$context->begin_call();
		}

		$numbers = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$numbers[] = $context->begin_call();
			$context->close();
		}

		$this->assertSame( array( 65534, 65535, 0, 0 ), $numbers );
		$context->begin_call();
		$this->assertSame( 0, $context->open_call(), 'An unnumbered call never leaves a number open.' );
	}

	/**
	 * A nested call closing clears the open call while the outer call is still
	 * running, so 0 means "no tracked call open", not "no email being sent"
	 * (PR #25 round 0, F2).
	 */
	public function test_nested_close_leaves_no_open_call(): void {
		$context = new RequestContext();
		$this->assertSame( 1, $context->begin_call() );
		$this->assertSame( 2, $context->begin_call() );
		$context->close();
		$this->assertSame( 0, $context->open_call(), 'Call 1 is still running but no call is marked open.' );
	}
}

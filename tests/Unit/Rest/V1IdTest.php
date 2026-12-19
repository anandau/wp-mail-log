<?php
/**
 * IDs in the wml/v1 API (D37).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Unit\Rest;

use PHPUnit\Framework\TestCase;
use WPVibes\WPMailLog\Rest\V1\V1Id;

/**
 * Offset, exact range and lossless parsing.
 *
 * @covers \WPVibes\WPMailLog\Rest\V1\V1Id
 */
final class V1IdTest extends TestCase {

	/**
	 * Email 1 is v1 ID 2147483649; the largest email with a v1 ID maps to 2^53 − 1.
	 */
	public function test_offset_and_range(): void {
		$this->assertSame( 2147483648, V1Id::OFFSET );
		$this->assertSame( 9007199254740991, V1Id::MAX );
		$this->assertSame( 2 ** 53 - 1, V1Id::MAX );
		$this->assertSame( 9007197107257343, V1Id::MAX_EMAIL_ID );
		$this->assertSame( '2147483649', V1Id::of( 1 ) );
		$this->assertSame( '9007199254740991', V1Id::of( V1Id::MAX_EMAIL_ID ) );
		$this->assertGreaterThan( 2147483647, V1Id::OFFSET, 'Above every signed INT legacy ID.' );
	}

	/**
	 * Accepted forms map back to the email ID.
	 *
	 * @return array<string, array{0: mixed, 1: int}>
	 */
	public static function valid(): array {
		return array(
			'integer'               => array( 2147483649, 1 ),
			'digit string'          => array( '2147483649', 1 ),
			'lowest, no email'      => array( 2147483648, 0 ),
			'upper boundary int'    => array( 9007199254740991, V1Id::MAX_EMAIL_ID ),
			'upper boundary string' => array( '9007199254740991', V1Id::MAX_EMAIL_ID ),
			'leading zeros, 16'     => array( '0000002147483650', 2 ),
		);
	}

	/**
	 * Valid IDs.
	 *
	 * @dataProvider valid
	 *
	 * @param mixed $value    Request value.
	 * @param int   $email_id Expected email ID.
	 */
	public function test_valid( mixed $value, int $email_id ): void {
		$this->assertSame( $email_id, V1Id::email_id( $value ) );
	}

	/**
	 * Values that name no email: never rounded, clamped or truncated.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function invalid(): array {
		return array(
			'legacy max'         => array( 2147483647 ),
			'legacy max string'  => array( '2147483647' ),
			'legacy id'          => array( 1 ),
			'zero'               => array( 0 ),
			'one past upper'     => array( 9007199254740992 ),
			'one past upper str' => array( '9007199254740992' ),
			'17 digits'          => array( '10000000000000000' ),
			'20 digits'          => array( '99999999999999999999' ),
			'negative'           => array( -2147483649 ),
			'negative string'    => array( '-2147483649' ),
			'plus sign'          => array( '+2147483649' ),
			'float'              => array( 2147483649.0 ),
			'float string'       => array( '2147483649.0' ),
			'exponent'           => array( '2.147483649e9' ),
			'hex'                => array( sprintf( '0x%x', 2147483649 ) ),
			'leading space'      => array( ' 2147483649' ),
			'trailing space'     => array( '2147483649 ' ),
			'trailing newline'   => array( "2147483649\n" ),
			'non-ASCII digits'   => array( '２１４７４８３６４９' ),
			'empty'              => array( '' ),
			'bool'               => array( true ),
			'null'               => array( null ),
			'array'              => array( array( 2147483649 ) ),
			'PHP_INT_MAX'        => array( PHP_INT_MAX ),
			'PHP_INT_MAX string' => array( (string) PHP_INT_MAX ),
		);
	}

	/**
	 * Invalid IDs.
	 *
	 * @dataProvider invalid
	 *
	 * @param mixed $value Request value.
	 */
	public function test_invalid( mixed $value ): void {
		$this->assertNull( V1Id::email_id( $value ) );
	}

	/**
	 * The v1 API needs 64-bit integers.
	 */
	public function test_platform(): void {
		$this->assertTrue( V1Id::supported( 8 ) );
		$this->assertFalse( V1Id::supported( 4 ) );
	}
}

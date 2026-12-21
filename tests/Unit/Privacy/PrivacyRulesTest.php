<?php
/**
 * Privacy rules (Phase 2, 2E, D53).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Tests\Unit\Privacy;

use PHPUnit\Framework\TestCase;
use WPVibes\WPMailLog\Domain\Privacy\PrivacyRules;

/**
 * Matching, precedence and validation.
 *
 * @covers \WPVibes\WPMailLog\Domain\Privacy\PrivacyRules
 */
final class PrivacyRulesTest extends TestCase {

	/**
	 * Rules as stored.
	 *
	 * @param bool                        $log_content Switch.
	 * @param list<array<string, string>> $rules       Rules.
	 */
	private static function rules( bool $log_content, array $rules ): PrivacyRules {
		return PrivacyRules::from_settings(
			array(
				'log_content'   => $log_content,
				'privacy_rules' => $rules,
			)
		);
	}

	/**
	 * With no settings, every email is logged in full.
	 */
	public function test_defaults_log_everything(): void {
		$this->assertSame(
			array(
				'action' => PrivacyRules::LOG,
				'rule'   => null,
			),
			PrivacyRules::from_settings( false )->decide( array( 'a@example.test' ), 'Hello', 'shop' )
		);
	}

	/**
	 * The switch off logs every email without content.
	 */
	public function test_switch_off_logs_without_content(): void {
		$this->assertSame( PrivacyRules::NO_CONTENT, self::rules( false, array() )->decide( array( 'a@example.test' ), 'Hello', 'shop' )['action'] );
	}

	/**
	 * Each condition matches ignoring case; source matches the whole slug only.
	 */
	public function test_conditions(): void {
		$rules = self::rules(
			true,
			array(
				array(
					'id'     => 'src',
					'field'  => 'source',
					'value'  => 'Shop',
					'action' => 'skip',
				),
				array(
					'id'     => 'rcp',
					'field'  => 'recipient',
					'value'  => '@PRIVATE.test',
					'action' => 'skip',
				),
				array(
					'id'     => 'sub',
					'field'  => 'subject',
					'value'  => 'password',
					'action' => 'skip',
				),
			)
		);

		$this->assertSame( 'src', $rules->decide( array( 'a@example.test' ), 'Hi', 'shop' )['rule'] );
		$this->assertSame( PrivacyRules::LOG, $rules->decide( array( 'a@example.test' ), 'Hi', 'shopping' )['action'] );
		$this->assertSame( 'rcp', $rules->decide( array( 'a@example.test', 'b@private.test' ), 'Hi', 'core' )['rule'] );
		$this->assertSame( 'sub', $rules->decide( array( 'a@example.test' ), 'Reset your Password', 'core' )['rule'] );
		$this->assertSame( PrivacyRules::LOG, $rules->decide( array( 'a@example.test' ), 'Hi', 'core' )['action'] );
	}

	/**
	 * "Don't log" wins over "Log without content", whatever the order.
	 */
	public function test_skip_wins(): void {
		$rules = self::rules(
			true,
			array(
				array(
					'id'     => 'nc',
					'field'  => 'subject',
					'value'  => 'order',
					'action' => 'no_content',
				),
				array(
					'id'     => 'sk',
					'field'  => 'recipient',
					'value'  => 'example',
					'action' => 'skip',
				),
			)
		);

		$this->assertSame(
			array(
				'action' => PrivacyRules::SKIP,
				'rule'   => 'sk',
			),
			$rules->decide( array( 'a@example.test' ), 'Your order', 'shop' )
		);
		$this->assertSame( PrivacyRules::NO_CONTENT, $rules->decide( array( 'a@other.test' ), 'Your order', 'shop' )['action'] );
	}

	/**
	 * Submitted rules are validated; IDs are kept when valid and unique, assigned otherwise.
	 */
	public function test_input_validation(): void {
		$next  = 0;
		$ids   = static function () use ( &$next ): string {
			return 'new' . ( ++$next );
		};
		$valid = PrivacyRules::from_input(
			false,
			array(
				array(
					'id'     => 'keep1',
					'field'  => 'subject',
					'value'  => '  Invoice ',
					'action' => 'no_content',
				),
				array(
					'id'     => 'keep1',
					'field'  => 'source',
					'value'  => 'shop',
					'action' => 'skip',
				),
				array(
					'field'  => 'recipient',
					'value'  => 'x',
					'action' => 'skip',
				),
			),
			$ids
		);
		$this->assertInstanceOf( PrivacyRules::class, $valid );
		$this->assertFalse( $valid->log_content );
		$this->assertSame( array( 'keep1', 'new1', 'new2' ), array_column( $valid->rules, 'id' ) );
		$this->assertSame( 'Invoice', $valid->rules[0]['value'] );

		$bad = array(
			array( 'field' => 'body', 'value' => 'x', 'action' => 'skip' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact cases.
			array( 'field' => 'subject', 'value' => '  ', 'action' => 'skip' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact cases.
			array( 'field' => 'subject', 'value' => 'x', 'action' => 'delete' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact cases.
			array( 'field' => 'subject', 'value' => str_repeat( 'x', 201 ), 'action' => 'skip' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact cases.
			array( 'field' => 'subject', 'value' => "\xFF", 'action' => 'skip' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact cases.
			'not a rule',
		);
		foreach ( $bad as $rule ) {
			$this->assertIsString( PrivacyRules::from_input( true, array( $rule ), $ids ) );
		}
		$this->assertIsString( PrivacyRules::from_input( true, array( 'a' => array() ), $ids ) );
		$many = array_fill(
			0,
			PrivacyRules::MAX_RULES + 1,
			array(
				'field'  => 'subject',
				'value'  => 'x',
				'action' => 'skip',
			)
		);
		$this->assertSame( 'too_many', PrivacyRules::from_input( true, $many, $ids ) );
	}

	/**
	 * Stored values that are invalid are ignored; a missing switch logs content.
	 */
	public function test_invalid_stored_rules_are_ignored(): void {
		$rules = PrivacyRules::from_settings(
			array(
				'privacy_rules' => array(
					array(
						'id'     => 'ok',
						'field'  => 'subject',
						'value'  => 'x',
						'action' => 'skip',
					),
					array(
						'id'     => 'Bad ID!',
						'field'  => 'subject',
						'value'  => 'x',
						'action' => 'skip',
					),
					array(
						'field'  => 'subject',
						'value'  => 'x',
						'action' => 'skip',
					),
				),
			)
		);

		$this->assertTrue( $rules->log_content );
		$this->assertSame( array( 'ok' ), array_column( $rules->rules, 'id' ) );
	}
}

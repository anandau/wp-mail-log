<?php
/**
 * Privacy rules for future emails (Phase 2, 2E, D53).
 *
 * @package WPVibes\WPMailLog
 */

declare(strict_types=1);

namespace WPVibes\WPMailLog\Domain\Privacy;

/**
 * The "Log message content" switch and the rules that decide how each new
 * email is logged. Pure: no WordPress calls, so capture can evaluate it
 * cheaply and safely.
 *
 * A rule has a condition (sending plugin or theme, recipient contains,
 * subject contains) and an action: SKIP (sent, not logged, counted by rule)
 * or NO_CONTENT (logged without message, headers or attachments). Matching
 * ignores case. SKIP wins over NO_CONTENT; with no matching rule, the switch
 * decides between LOG and NO_CONTENT.
 */
final class PrivacyRules {

	public const LOG        = 'log';
	public const NO_CONTENT = 'no_content';
	public const SKIP       = 'skip';

	public const FIELD_SOURCE    = 'source';
	public const FIELD_RECIPIENT = 'recipient';
	public const FIELD_SUBJECT   = 'subject';

	public const FIELDS  = array( self::FIELD_SOURCE, self::FIELD_RECIPIENT, self::FIELD_SUBJECT );
	public const ACTIONS = array( self::SKIP, self::NO_CONTENT );

	/**
	 * Most rules a site can have.
	 */
	public const MAX_RULES = 50;

	/**
	 * Longest rule value, in characters.
	 */
	public const MAX_VALUE = 200;

	/**
	 * What a content-less email stores in `headers`, `attachments` and
	 * `embeds` instead of a JSON list: no header, path, file name or CID.
	 */
	public const MARKER = '{"wml_not_logged":"privacy"}';

	/**
	 * Creates the rules.
	 *
	 * @param bool                                                                  $log_content Whether emails no rule matches keep their content.
	 * @param list<array{id: string, field: string, value: string, action: string}> $rules       Valid rules.
	 */
	private function __construct(
		public readonly bool $log_content,
		public readonly array $rules,
	) {}

	/**
	 * The defaults: content logged, no rules.
	 */
	public static function defaults(): self {
		return new self( true, array() );
	}

	/**
	 * Rules as stored in the settings option; anything invalid is dropped,
	 * and a missing switch means content is logged.
	 *
	 * @param mixed $settings The `wml_settings` value.
	 */
	public static function from_settings( mixed $settings ): self {
		if ( ! is_array( $settings ) ) {
			return self::defaults();
		}
		$rules = array();
		foreach ( is_array( $settings['privacy_rules'] ?? null ) ? $settings['privacy_rules'] : array() as $rule ) {
			$valid = self::rule( $rule );
			if ( is_array( $valid ) && is_array( $rule ) && is_string( $rule['id'] ?? null ) && 1 === preg_match( '/^[a-z0-9]{1,32}$/', $rule['id'] ) ) {
				$rules[] = array( 'id' => $rule['id'] ) + $valid;
			}
		}

		return new self( false !== ( $settings['log_content'] ?? true ), array_slice( $rules, 0, self::MAX_RULES ) );
	}

	/**
	 * Validates rules submitted from the Settings screen. A rule without a
	 * valid ID gets one from $new_id.
	 *
	 * @param bool     $log_content The switch.
	 * @param mixed    $rules       Submitted rules.
	 * @param callable $new_id      Returns a fresh ID.
	 * @return self|string The rules, or a message saying what is wrong.
	 *
	 * @phpstan-param callable(): string $new_id
	 */
	public static function from_input( bool $log_content, mixed $rules, callable $new_id ): self|string {
		if ( ! is_array( $rules ) || ! array_is_list( $rules ) ) {
			return 'rules';
		}
		if ( count( $rules ) > self::MAX_RULES ) {
			return 'too_many';
		}
		$out  = array();
		$seen = array();
		foreach ( $rules as $rule ) {
			$valid = self::rule( $rule );
			if ( null === $valid ) {
				return 'invalid_rule';
			}
			$id          = is_array( $rule ) && is_string( $rule['id'] ?? null ) && 1 === preg_match( '/^[a-z0-9]{1,32}$/', $rule['id'] ) && ! isset( $seen[ $rule['id'] ] ) ? $rule['id'] : $new_id();
			$seen[ $id ] = true;
			$out[]       = array( 'id' => $id ) + $valid;
		}

		return new self( $log_content, $out );
	}

	/**
	 * The stored form, merged into the settings option.
	 *
	 * @return array{log_content: bool, privacy_rules: list<array{id: string, field: string, value: string, action: string}>}
	 */
	public function to_settings(): array {
		return array(
			'log_content'   => $this->log_content,
			'privacy_rules' => $this->rules,
		);
	}

	/**
	 * How one email is logged.
	 *
	 * @param string[] $recipients Recipients.
	 * @param string   $subject    Subject.
	 * @param string   $source     Sending plugin or theme slug.
	 * @return array{action: string, rule: string|null} The action, and the ID of the rule that skipped it.
	 *
	 * @phpstan-param list<string> $recipients
	 */
	public function decide( array $recipients, string $subject, string $source ): array {
		$action = $this->log_content ? self::LOG : self::NO_CONTENT;
		foreach ( $this->rules as $rule ) {
			if ( ! self::matches( $rule, $recipients, $subject, $source ) ) {
				continue;
			}
			if ( self::SKIP === $rule['action'] ) {
				return array(
					'action' => self::SKIP,
					'rule'   => $rule['id'],
				);
			}
			$action = self::NO_CONTENT;
		}

		return array(
			'action' => $action,
			'rule'   => null,
		);
	}

	/**
	 * Whether a rule matches.
	 *
	 * @param array{field: string, value: string} $rule       Rule.
	 * @param string[]                            $recipients Recipients.
	 * @param string                              $subject    Subject.
	 * @param string                              $source     Source slug.
	 *
	 * @phpstan-param list<string> $recipients
	 */
	private static function matches( array $rule, array $recipients, string $subject, string $source ): bool {
		$value = mb_strtolower( $rule['value'] );
		switch ( $rule['field'] ) {
			case self::FIELD_SOURCE:
				return mb_strtolower( $source ) === $value;
			case self::FIELD_SUBJECT:
				return str_contains( mb_strtolower( $subject ), $value );
			default:
				foreach ( $recipients as $recipient ) {
					if ( str_contains( mb_strtolower( $recipient ), $value ) ) {
						return true;
					}
				}

				return false;
		}
	}

	/**
	 * A rule's field, trimmed value and action, or null when invalid.
	 *
	 * @param mixed $rule Rule.
	 * @return array{field: string, value: string, action: string}|null
	 */
	private static function rule( mixed $rule ): ?array {
		if ( ! is_array( $rule ) ) {
			return null;
		}
		$field  = $rule['field'] ?? null;
		$value  = is_string( $rule['value'] ?? null ) ? trim( $rule['value'] ) : null;
		$action = $rule['action'] ?? null;
		if ( ! in_array( $field, self::FIELDS, true ) || ! in_array( $action, self::ACTIONS, true ) || null === $value || '' === $value || mb_strlen( $value ) > self::MAX_VALUE || 1 !== preg_match( '//u', $value ) ) {
			return null;
		}

		return array(
			'field'  => $field,
			'value'  => $value,
			'action' => $action,
		);
	}
}

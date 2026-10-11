<?php
/**
 * Policy decision value object.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Policy;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable result of a policy evaluation.
 */
final class Decision {

	public const ALLOW    = 'allow';
	public const DENY     = 'deny';
	public const APPROVAL = 'require_approval';

	/**
	 * Constructor.
	 *
	 * @param string   $decision allow | deny | require_approval.
	 * @param string   $reason   Human readable reason.
	 * @param int|null $rule_id  Matched rule id (Pro rules).
	 * @param string   $source   What decided: kill_switch, agent_paused, rule, matrix, agent_default, unknown_default, approval, engine_error.
	 */
	public function __construct(
		public readonly string $decision,
		public readonly string $reason = '',
		public readonly ?int $rule_id = null,
		public readonly string $source = ''
	) {}

	/**
	 * Allow.
	 *
	 * @param string $reason Reason.
	 * @param string $source Source.
	 */
	public static function allow( string $reason = '', string $source = '' ): self {
		return new self( self::ALLOW, $reason, null, $source );
	}

	/**
	 * Deny.
	 *
	 * @param string   $reason  Reason.
	 * @param string   $source  Source.
	 * @param int|null $rule_id Rule id.
	 */
	public static function deny( string $reason, string $source = '', ?int $rule_id = null ): self {
		return new self( self::DENY, $reason, $rule_id, $source );
	}

	/**
	 * Require approval.
	 *
	 * @param string   $reason  Reason.
	 * @param string   $source  Source.
	 * @param int|null $rule_id Rule id.
	 */
	public static function approval( string $reason, string $source = '', ?int $rule_id = null ): self {
		return new self( self::APPROVAL, $reason, $rule_id, $source );
	}

	/**
	 * Build from a stored mode string.
	 *
	 * @param string   $mode    allow | deny | require_approval.
	 * @param string   $reason  Reason.
	 * @param string   $source  Source.
	 * @param int|null $rule_id Rule id.
	 */
	public static function from_mode( string $mode, string $reason, string $source, ?int $rule_id = null ): self {
		$mode = in_array( $mode, array( self::ALLOW, self::DENY, self::APPROVAL ), true ) ? $mode : self::DENY;
		return new self( $mode, $reason, $rule_id, $source );
	}

	/**
	 * Whether the decision allows execution.
	 */
	public function is_allow(): bool {
		return self::ALLOW === $this->decision;
	}
}

<?php
/**
 * Policy evaluation.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Policy;

use Raqvio\AgentGuardrails\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Evaluation order:
 *   1. paused agent → deny
 *   2. `raqvio_ag_policy_evaluate` (Pro rules, first match wins)
 *   3. per-agent matrix
 *   4. agent default mode for unlisted abilities
 *   5. global unknown-agent defaults by risk
 */
final class Engine {

	/**
	 * Evaluate the policy for a context.
	 *
	 * @param ExecutionContext $ctx   Context (risk already set).
	 * @param mixed            $input Raw input.
	 */
	public static function evaluate( ExecutionContext $ctx, $input ): Decision {
		$compiled = PolicyCache::get();
		$agent    = $ctx->agent;

		if ( $agent && 'active' !== $agent['status'] ) {
			return Decision::deny( __( 'This agent is paused.', 'raqvio-agent-guardrails' ), 'agent_paused' );
		}

		/**
		 * Short-circuit evaluation (Pro policy rules hook here).
		 *
		 * @param Decision|null        $decision Null to continue.
		 * @param ExecutionContext     $ctx      Context.
		 * @param mixed                $input    Raw input.
		 * @param array<string, mixed> $compiled Compiled policy.
		 */
		$filtered = apply_filters( 'raqvio_ag_policy_evaluate', null, $ctx, $input, $compiled );
		if ( $filtered instanceof Decision ) {
			return self::downgrade_approval( $filtered );
		}

		if ( $agent ) {
			$mode = $compiled['matrix'][ (int) $agent['id'] ][ $ctx->ability ] ?? null;
			if ( null !== $mode ) {
				return self::downgrade_approval(
					Decision::from_mode(
						$mode,
						/* translators: %s: allow / deny / require_approval */
						sprintf( __( 'Agent permission for this ability: %s.', 'raqvio-agent-guardrails' ), $mode ),
						'matrix'
					)
				);
			}

			$default = (string) $agent['default_mode'];
			if ( 'allow' === $default || 'deny' === $default ) {
				return Decision::from_mode( $default, __( 'Agent default for unlisted abilities.', 'raqvio-agent-guardrails' ), 'agent_default' );
			}
			// 'risk' → fall through to the risk-based defaults.
		}

		return self::risk_default( $ctx->risk );
	}

	/**
	 * Global default by risk (used for unknown agents and agents in `risk` mode).
	 *
	 * @param string $risk Risk level.
	 */
	public static function risk_default( string $risk ): Decision {
		$defaults = (array) Settings::get( 'unknown_agent_defaults', array() );
		$mode     = $defaults[ $risk ] ?? ( 'read' === $risk ? 'allow' : 'deny' );

		return Decision::from_mode(
			'allow' === $mode ? 'allow' : 'deny',
			/* translators: %s: risk level */
			sprintf( __( 'Default policy for %s abilities.', 'raqvio-agent-guardrails' ), $risk ),
			'risk_default'
		);
	}

	/**
	 * Without the Pro approval queue, "require approval" can't be honoured: deny instead.
	 *
	 * @param Decision $decision Decision.
	 */
	private static function downgrade_approval( Decision $decision ): Decision {
		if ( Decision::APPROVAL === $decision->decision && ! apply_filters( 'raqvio_ag_approvals_available', false ) ) {
			return Decision::deny(
				__( 'This action requires human approval, which is not available on this site.', 'raqvio-agent-guardrails' ),
				$decision->source,
				$decision->rule_id
			);
		}
		return $decision;
	}
}

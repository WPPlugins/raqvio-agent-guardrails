<?php
/**
 * Raqvio Agent Guardrails's own abilities.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Abilities;

use Raqvio\AgentGuardrails\Agents\AgentResolver;
use Raqvio\AgentGuardrails\Core\AbilitiesBridge;
use Raqvio\AgentGuardrails\Core\Capabilities;
use Raqvio\AgentGuardrails\Core\Settings;
use Raqvio\AgentGuardrails\Policy\Governor;
use Raqvio\AgentGuardrails\Readiness\ReadinessRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `raqvio-ag` category and abilities. Called from AbilitiesBridge hooks only.
 */
final class Registrar {

	/**
	 * `wp_abilities_api_categories_init`.
	 */
	public static function register_categories(): void {
		wp_register_ability_category(
			'raqvio-ag',
			array(
				'label'       => __( 'Raqvio Agent Guardrails', 'raqvio-agent-guardrails' ),
				'description' => __( 'Guardrail information for AI agents: permissions and approval status.', 'raqvio-agent-guardrails' ),
			)
		);
	}

	/**
	 * `wp_abilities_api_init`.
	 */
	public static function register_abilities(): void {
		$readonly = array(
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
		);

		wp_register_ability(
			'raqvio-ag/get-my-permissions',
			array(
				'label'               => __( 'Get my permissions', 'raqvio-agent-guardrails' ),
				'description'         => __( 'Returns which abilities the calling AI agent may run (allow, deny or require_approval) so the agent can limit itself before trying.', 'raqvio-agent-guardrails' ),
				'category'            => 'raqvio-ag',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'ability' => array(
							'type'        => 'string',
							'description' => __( 'Optional: only check this ability.', 'raqvio-agent-guardrails' ),
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'governed'    => array( 'type' => 'boolean' ),
						'agent'       => array( 'type' => array( 'object', 'null' ) ),
						'kill_switch' => array( 'type' => 'boolean' ),
						'enforced'    => array( 'type' => 'boolean' ),
						'abilities'   => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( self::class, 'get_my_permissions' ),
				'permission_callback' => static fn() => is_user_logged_in(),
				'meta'                => array(
					'annotations'  => $readonly,
					'show_in_rest' => true,
					'public'       => true,
					'mcp'          => array(
						'public' => true,
						'type'   => 'tool',
					),
				),
			)
		);

		wp_register_ability(
			'raqvio-ag/get-approval-status',
			array(
				'label'               => __( 'Get approval status', 'raqvio-agent-guardrails' ),
				'description'         => __( 'Poll the status of an action that required human approval. Returns the result once the approved action has executed.', 'raqvio-agent-guardrails' ),
				'category'            => 'raqvio-ag',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'approval_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
					'required'             => array( 'approval_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'approval_id' => array( 'type' => 'integer' ),
						'status'      => array( 'type' => 'string' ),
						'note'        => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( self::class, 'get_approval_status' ),
				'permission_callback' => static fn() => is_user_logged_in(),
				'meta'                => array(
					'annotations'  => $readonly,
					'show_in_rest' => true,
					'public'       => true,
					'mcp'          => array(
						'public' => true,
						'type'   => 'tool',
					),
				),
			)
		);

		wp_register_ability(
			'raqvio-ag/get-readiness-summary',
			array(
				'label'               => __( 'Get catalog readiness summary', 'raqvio-agent-guardrails' ),
				'description'         => __( 'Store-wide AI-shopper readiness score and top catalog issues.', 'raqvio-agent-guardrails' ),
				'category'            => 'raqvio-ag',
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( self::class, 'get_readiness_summary' ),
				'permission_callback' => static fn() => current_user_can( Capabilities::MANAGE ),
				'meta'                => array(
					'annotations'  => $readonly,
					'show_in_rest' => true,
				),
			)
		);

		do_action( 'raqvio_ag_register_abilities' );
	}

	/**
	 * `woocommerce_ability_definition_classes`: WooCommerce registers these on `wp_abilities_api_init`.
	 *
	 * @param mixed $classes Definition class names.
	 * @return array<int, string>
	 */
	public static function woocommerce_definitions( $classes ): array {
		$classes = is_array( $classes ) ? $classes : array();
		if (
			interface_exists( \Automattic\WooCommerce\Abilities\AbilityDefinition::class )
			/**
			 * Whether to offer the `raqvio-ag/order-create-refund` ability to agents.
			 * It is always governed by Raqvio Agent Guardrails policies; this switch removes it entirely.
			 *
			 * @param bool $enabled Enabled.
			 */
			&& apply_filters( 'raqvio_ag_register_refund_ability', true )
		) {
			$classes[] = WooCommerce\OrderCreateRefund::class;
		}
		return $classes;
	}

	/**
	 * `raqvio-ag/get-my-permissions`.
	 *
	 * @param array<string, mixed>|null $input Input.
	 * @return array<string, mixed>
	 */
	public static function get_my_permissions( $input = null ): array {
		$identity = AgentResolver::resolve();
		$only     = is_array( $input ) && ! empty( $input['ability'] ) ? (string) $input['ability'] : null;

		$abilities = array();
		if ( $identity['governed'] ) {
			foreach ( AbilitiesBridge::get_abilities() as $name => $ability ) {
				if ( ( $only && $only !== $name ) || Governor::is_exempt( $name ) || ! $ability->get_meta_item( 'show_in_rest', false ) ) {
					continue;
				}
				$preview = Governor::instance()->preview( $name );
				if ( $preview ) {
					$abilities[] = array_merge( array( 'ability' => $name ), $preview );
				}
			}
		}

		return array(
			'governed'    => $identity['governed'],
			'agent'       => $identity['agent'] ? array(
				'id'   => (int) $identity['agent']['id'],
				'name' => (string) $identity['agent']['name'],
			) : null,
			'kill_switch' => Settings::kill_switch_active(),
			'enforced'    => AbilitiesBridge::supports_enforcement(),
			'abilities'   => $abilities,
		);
	}

	/**
	 * `raqvio-ag/get-approval-status`. Answered by Pro; the free build has no approvals.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function get_approval_status( $input ) {
		$approval_id = (int) ( $input['approval_id'] ?? 0 );

		/**
		 * Approval status for the calling agent.
		 *
		 * @param array<string, mixed>|\WP_Error $status      Status.
		 * @param int                            $approval_id Approval id.
		 */
		return apply_filters(
			'raqvio_ag_approval_status',
			new \WP_Error( 'raqvio_ag_approval_not_found', __( 'Approval not found.', 'raqvio-agent-guardrails' ), array( 'status' => 404 ) ),
			$approval_id
		);
	}

	/**
	 * `raqvio-ag/get-readiness-summary`.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_readiness_summary(): array {
		return ReadinessRepository::summary();
	}
}

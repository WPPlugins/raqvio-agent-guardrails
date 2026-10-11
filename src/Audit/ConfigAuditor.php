<?php
/**
 * Audit trail for configuration changes.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * Logs who changed the guardrails and when: kill switch, agents, permissions, rules,
 * ability overrides, settings, approval decisions. Values that are secrets are never logged.
 */
final class ConfigAuditor {

	/**
	 * Settings keys whose values are never written to the log.
	 */
	private const SECRET_SETTINGS = array( 'slack_webhook' );

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'raqvio_ag_kill_switch_toggled', array( self::class, 'kill_switch' ), 10, 1 );
		add_action( 'raqvio_ag_agent_saved', array( self::class, 'agent_saved' ) );
		add_action( 'raqvio_ag_agent_deleted', array( self::class, 'agent_deleted' ) );
		add_action( 'raqvio_ag_agent_matrix_saved', array( self::class, 'matrix_saved' ), 10, 2 );
		add_action( 'raqvio_ag_ability_meta_saved', array( self::class, 'ability_meta_saved' ), 10, 2 );
		add_action( 'raqvio_ag_settings_updated', array( self::class, 'settings_updated' ), 10, 2 );
		add_action( 'raqvio_ag_rule_saved', array( self::class, 'rule_saved' ), 10, 2 );
		add_action( 'raqvio_ag_rule_deleted', array( self::class, 'rule_deleted' ) );
		add_action( 'raqvio_ag_approval_decided', array( self::class, 'approval_decided' ), 10, 2 );
	}

	/**
	 * Kill switch.
	 *
	 * @param bool $enabled Enabled.
	 */
	public static function kill_switch( $enabled ): void {
		Logger::log_event( 'raqvio-ag-admin/kill-switch', array( 'enabled' => (bool) $enabled ), $enabled ? 'kill switch ON' : 'kill switch OFF', 'success', 'destructive' );
	}

	/**
	 * Agent saved.
	 *
	 * @param int $id Agent.
	 */
	public static function agent_saved( $id ): void {
		$agent = \Raqvio\AgentGuardrails\Agents\AgentRepository::find( (int) $id );
		if ( $agent ) {
			Logger::log_event(
				'raqvio-ag-admin/agent-save',
				array_intersect_key( $agent, array_flip( array( 'id', 'name', 'binding_type', 'wp_user_id', 'status', 'default_mode' ) ) ),
				sprintf( 'agent=%d; status=%s; default=%s', (int) $id, $agent['status'], $agent['default_mode'] )
			);
		}
	}

	/**
	 * Agent deleted.
	 *
	 * @param int $id Agent.
	 */
	public static function agent_deleted( $id ): void {
		Logger::log_event( 'raqvio-ag-admin/agent-delete', array( 'id' => (int) $id ), sprintf( 'agent=%d', (int) $id ) );
	}

	/**
	 * Matrix changes.
	 *
	 * @param int                   $agent_id Agent.
	 * @param array<string, string> $changes  ability => mode.
	 */
	public static function matrix_saved( $agent_id, $changes ): void {
		Logger::log_event(
			'raqvio-ag-admin/agent-permissions',
			array(
				'agent_id' => (int) $agent_id,
				'changes'  => (array) $changes,
			),
			sprintf( 'agent=%d; %d change(s)', (int) $agent_id, count( (array) $changes ) )
		);
	}

	/**
	 * Ability override.
	 *
	 * @param string               $ability Ability.
	 * @param array<string, mixed> $data    Data.
	 */
	public static function ability_meta_saved( $ability, $data ): void {
		Logger::log_event( 'raqvio-ag-admin/ability-override', array_merge( array( 'ability' => (string) $ability ), (array) $data ), (string) $ability );
	}

	/**
	 * Settings (changed keys only; secrets masked).
	 *
	 * @param array<string, mixed> $settings Settings.
	 * @param array<string, mixed> $previous Previous.
	 */
	public static function settings_updated( $settings, $previous = array() ): void {
		$changed = array();
		foreach ( (array) $settings as $key => $value ) {
			if ( in_array( $key, array( 'kill_switch', 'kill_switch_until' ), true ) ) {
				continue; // Logged by the kill switch event.
			}
			if ( array_key_exists( $key, (array) $previous ) && ( (array) $previous )[ $key ] === $value ) {
				continue;
			}
			$changed[ $key ] = in_array( $key, self::SECRET_SETTINGS, true ) ? ( $value ? '[changed]' : '[cleared]' ) : $value;
		}
		if ( $changed ) {
			Logger::log_event( 'raqvio-ag-admin/settings', $changed, 'changed: ' . implode( ',', array_keys( $changed ) ) );
		}
	}

	/**
	 * Rule saved.
	 *
	 * @param int                  $id   Rule.
	 * @param array<string, mixed> $rule Rule.
	 */
	public static function rule_saved( $id, $rule ): void {
		Logger::log_event( 'raqvio-ag-admin/rule-save', array_merge( array( 'id' => (int) $id ), (array) $rule ), sprintf( 'rule=%d; decision=%s', (int) $id, (string) ( $rule['decision'] ?? '' ) ) );
	}

	/**
	 * Rule deleted.
	 *
	 * @param int $id Rule.
	 */
	public static function rule_deleted( $id ): void {
		Logger::log_event( 'raqvio-ag-admin/rule-delete', array( 'id' => (int) $id ), sprintf( 'rule=%d', (int) $id ) );
	}

	/**
	 * Approval decision.
	 *
	 * @param int    $id     Approval.
	 * @param string $status New status.
	 */
	public static function approval_decided( $id, $status ): void {
		Logger::log_event(
			'raqvio-ag-admin/approval-decision',
			array(
				'approval_id' => (int) $id,
				'status'      => (string) $status,
			),
			sprintf( 'approval=%d; %s', (int) $id, (string) $status ),
			'success',
			'financial'
		);
	}
}

<?php
/**
 * Capabilities and the dedicated agent role.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Registers `raqvio_ag_manage` / `raqvio_ag_approve` and the `raqvio_ag_ai_agent` role.
 */
final class Capabilities {

	public const MANAGE     = 'raqvio_ag_manage';
	public const APPROVE    = 'raqvio_ag_approve';
	public const AGENT_ROLE = 'raqvio_ag_ai_agent';

	/**
	 * Hook runtime capability handling.
	 */
	public static function init(): void {
		add_action( 'raqvio_ag_settings_updated', array( self::class, 'sync_shop_manager' ) );
	}

	/**
	 * Grant caps to administrators and create the agent role. Runs on activation.
	 */
	public static function install(): void {
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( self::MANAGE );
			$admin->add_cap( self::APPROVE );
		}

		if ( ! get_role( self::AGENT_ROLE ) ) {
			/*
			 * Minimal role: agents get store capabilities by being granted them explicitly
			 * (e.g. via a role editor) — Raqvio Agent Guardrails then narrows what they can do per ability.
			 */
			add_role(
				self::AGENT_ROLE,
				__( 'AI Agent (Raqvio Agent Guardrails)', 'raqvio-agent-guardrails' ),
				array( 'read' => true )
			);
		}

		self::sync_shop_manager( Settings::all() );
	}

	/**
	 * Give or remove `raqvio_ag_manage` on shop_manager according to the setting.
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	public static function sync_shop_manager( array $settings ): void {
		$role = get_role( 'shop_manager' );
		if ( ! $role ) {
			return;
		}
		if ( ! empty( $settings['shop_manager_access'] ) ) {
			$role->add_cap( self::MANAGE );
		} else {
			$role->remove_cap( self::MANAGE );
		}
	}

	/**
	 * Remove all caps and the agent role. Runs on uninstall (when data deletion is enabled).
	 */
	public static function uninstall(): void {
		foreach ( array( 'administrator', 'shop_manager' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role ) {
				$role->remove_cap( self::MANAGE );
				$role->remove_cap( self::APPROVE );
			}
		}
		remove_role( self::AGENT_ROLE );
	}
}

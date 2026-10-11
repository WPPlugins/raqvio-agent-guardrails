<?php
/**
 * Admin bar indicator and kill-switch toggle.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Admin;

use Raqvio\AgentGuardrails\Core\Capabilities;
use Raqvio\AgentGuardrails\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Shows kill-switch state and pending approvals; toggles the kill switch via a nonce-protected admin-post action.
 */
final class AdminBar {

	public const ACTION = 'raqvio_ag_toggle_kill_switch';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'admin_bar_menu', array( self::class, 'node' ), 90 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'toggle' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_style' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_style' ) );
	}

	/**
	 * Add nodes.
	 *
	 * @param \WP_Admin_Bar $bar Admin bar.
	 */
	public static function node( \WP_Admin_Bar $bar ): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		$on      = Settings::kill_switch_active();
		$pending = (int) apply_filters( 'raqvio_ag_pending_approvals_count', 0 );

		$title = $on ? __( 'Agents blocked', 'raqvio-agent-guardrails' ) : __( 'Agents', 'raqvio-agent-guardrails' );
		if ( $pending ) {
			$title .= sprintf( ' <span class="raqvio-ag-ab-count">%d</span>', $pending );
		}

		$bar->add_node(
			array(
				'id'    => 'raqvio-ag',
				'title' => '<span class="ab-icon raqvio-ag-ab-logo" aria-hidden="true"></span><span class="ab-label">' . $title . '</span>',
				'href'  => admin_url( 'admin.php?page=' . Menu::SLUG ),
				'meta'  => array(
					'class' => $on ? 'raqvio-ag-kill-on' : '',
					/* translators: %d: pending approvals */
					'title' => $pending ? sprintf( _n( '%d approval pending', '%d approvals pending', $pending, 'raqvio-agent-guardrails' ), $pending ) : __( 'Raqvio Agent Guardrails', 'raqvio-agent-guardrails' ),
				),
			)
		);

		$bar->add_node(
			array(
				'parent' => 'raqvio-ag',
				'id'     => 'raqvio-ag-kill',
				'title'  => $on ? esc_html__( 'Turn kill switch off (allow agents)', 'raqvio-agent-guardrails' ) : esc_html__( 'Turn kill switch on (block all agents)', 'raqvio-agent-guardrails' ),
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION ),
			)
		);

		if ( $pending && current_user_can( Capabilities::APPROVE ) ) {
			$bar->add_node(
				array(
					'parent' => 'raqvio-ag',
					'id'     => 'raqvio-ag-approvals',
					/* translators: %d: count */
					'title'  => esc_html( sprintf( _n( 'Review %d pending approval', 'Review %d pending approvals', $pending, 'raqvio-agent-guardrails' ), $pending ) ),
					'href'   => admin_url( 'admin.php?page=' . Menu::SLUG . '-approvals' ),
				)
			);
		}
	}

	/**
	 * Toggle handler.
	 */
	public static function toggle(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'raqvio-agent-guardrails' ), 403 );
		}
		check_admin_referer( self::ACTION );

		$enable = ! Settings::kill_switch_active();
		Settings::update(
			array(
				'kill_switch'       => $enable,
				'kill_switch_until' => 0,
			)
		);
		do_action( 'raqvio_ag_kill_switch_toggled', $enable, get_current_user_id() );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=' . Menu::SLUG ) );
		exit;
	}

	/**
	 * Minimal admin-bar styling (logical properties for RTL), attached to the core admin-bar stylesheet.
	 */
	public static function enqueue_style(): void {
		if ( ! is_admin_bar_showing() || ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		$icon = esc_url( Menu::icon(), array( 'data' ) );
		wp_register_style( 'raqvio-ag-admin-bar', false, array( 'admin-bar' ), RAQVIO_AG_VERSION );
		wp_enqueue_style( 'raqvio-ag-admin-bar' );
		wp_add_inline_style( 'raqvio-ag-admin-bar', '#wpadminbar .raqvio-ag-kill-on > .ab-item{background:#b32d2e;color:#fff}#wpadminbar #wp-admin-bar-raqvio-ag .raqvio-ag-ab-logo:before{content:"";display:block;top:6px;width:20px;height:20px;background-color:currentColor;-webkit-mask:url(' . $icon . ') center/20px 20px no-repeat;mask:url(' . $icon . ') center/20px 20px no-repeat}#wpadminbar .raqvio-ag-ab-count{display:inline-block;min-width:18px;padding:0 5px;margin-inline-start:4px;border-radius:9px;background:#d63638;color:#fff;font-size:11px;line-height:18px;text-align:center}' );
	}
}

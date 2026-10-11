<?php
/**
 * Admin notices.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Admin;

use Raqvio\AgentGuardrails\Core\AbilitiesBridge;
use Raqvio\AgentGuardrails\Core\Capabilities;
use Raqvio\AgentGuardrails\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Environment notices (audit-only mode, missing API, kill switch).
 */
final class Notices {

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'register_script' ) );
		add_action( 'admin_notices', array( self::class, 'render' ) );
		add_action( 'wp_ajax_raqvio_ag_dismiss_notice', array( self::class, 'dismiss' ) );
	}

	/**
	 * Register the small dismissal handler. It is enqueued only when a dismissible notice is printed.
	 */
	public static function register_script(): void {
		wp_register_script( 'raqvio-ag-notices', false, array(), RAQVIO_AG_VERSION, true );
		wp_add_inline_script(
			'raqvio-ag-notices',
			"document.addEventListener('click',function(e){var b=e.target.closest('[data-raqvio-ag-notice] .notice-dismiss');if(!b)return;var n=b.closest('[data-raqvio-ag-notice]');var d=new FormData();d.append('action','raqvio_ag_dismiss_notice');d.append('id',n.dataset.raqvioAgNotice);d.append('_ajax_nonce',n.dataset.raqvioAgNonce);fetch(ajaxurl,{method:'POST',body:d,credentials:'same-origin'});});"
		);
	}

	/**
	 * Render notices for managers.
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			return;
		}
		$screen    = get_current_screen();
		$ours      = $screen && str_contains( (string) $screen->id, Menu::SLUG );
		$dismissed = (array) get_user_meta( get_current_user_id(), 'raqvio_ag_dismissed_notices', true );

		if ( ! AbilitiesBridge::api_available() ) {
			self::notice( 'error', __( 'Raqvio Agent Guardrails needs the WordPress Abilities API (WordPress 6.9 or newer). Nothing is being governed.', 'raqvio-agent-guardrails' ) );
			return;
		}

		if ( ! AbilitiesBridge::supports_enforcement() && ( $ours || ! in_array( 'audit_only', $dismissed, true ) ) ) {
			self::notice(
				'warning',
				__( 'Raqvio Agent Guardrails is in audit-only mode: this WordPress version lets us log AI agent actions but not block them. Update to WordPress 7.1 or newer to enforce agent permissions, the kill switch and approvals.', 'raqvio-agent-guardrails' ),
				$ours ? '' : 'audit_only'
			);
		}

		if ( Settings::kill_switch_active() && ! $ours ) {
			self::notice( 'error', __( 'Raqvio Agent Guardrails kill switch is on: all AI agent actions are blocked.', 'raqvio-agent-guardrails' ) );
		}
	}

	/**
	 * Print one notice.
	 *
	 * @param string $type        Type.
	 * @param string $message     Message.
	 * @param string $dismiss_id  Dismissible id.
	 */
	private static function notice( string $type, string $message, string $dismiss_id = '' ): void {
		printf(
			'<div class="notice notice-%1$s%2$s" data-raqvio-ag-notice="%3$s" data-raqvio-ag-nonce="%4$s"><p><strong>Raqvio Agent Guardrails:</strong> %5$s</p></div>',
			esc_attr( $type ),
			$dismiss_id ? ' is-dismissible' : '',
			esc_attr( $dismiss_id ),
			esc_attr( $dismiss_id ? wp_create_nonce( 'raqvio_ag_dismiss_notice' ) : '' ),
			esc_html( $message )
		);
		if ( $dismiss_id ) {
			wp_enqueue_script( 'raqvio-ag-notices' );
		}
	}

	/**
	 * AJAX: remember a dismissed notice for the current user.
	 */
	public static function dismiss(): void {
		check_ajax_referer( 'raqvio_ag_dismiss_notice' );
		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			wp_send_json_error( null, 403 );
		}
		$id = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		self::remember( $id );
		wp_send_json_success();
	}

	/**
	 * Store a dismissal.
	 *
	 * @param string $id Notice id.
	 */
	public static function remember( string $id ): void {
		if ( '' === $id ) {
			return;
		}
		$user_id   = get_current_user_id();
		$dismissed = (array) get_user_meta( $user_id, 'raqvio_ag_dismissed_notices', true );
		if ( ! in_array( $id, $dismissed, true ) ) {
			$dismissed[] = $id;
			update_user_meta( $user_id, 'raqvio_ag_dismissed_notices', array_values( array_filter( $dismissed ) ) );
		}
	}
}

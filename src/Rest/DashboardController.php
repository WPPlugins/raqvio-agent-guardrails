<?php
/**
 * Dashboard endpoint.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Rest;

use Raqvio\AgentGuardrails\Agents\AgentRepository;
use Raqvio\AgentGuardrails\Audit\AuditRepository;
use Raqvio\AgentGuardrails\Core\AbilitiesBridge;
use Raqvio\AgentGuardrails\Core\Plugin;
use Raqvio\AgentGuardrails\Core\Settings;
use Raqvio\AgentGuardrails\Hardening\Checker;
use Raqvio\AgentGuardrails\Readiness\ReadinessRepository;
use Raqvio\AgentGuardrails\Risk\Inventory;

defined( 'ABSPATH' ) || exit;

/**
 * GET /dashboard.
 */
final class DashboardController extends BaseController {

	/** {@inheritDoc} */
	public function register_routes(): void {
		$this->route(
			'/dashboard',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * Dashboard data.
	 */
	public function get(): \WP_REST_Response {
		$recent = AuditRepository::query(
			array(
				'page'        => 1,
				'per_page'    => 10,
				'count'       => false,
				'agents_only' => true,
			)
		);

		$data = array(
			'enforced'            => AbilitiesBridge::supports_enforcement(),
			'kill_switch'         => Settings::kill_switch_active(),
			'kill_switch_until'   => (int) Settings::get( 'kill_switch_until', 0 ),
			'agents'              => AgentRepository::count_custom(),
			'abilities'           => Inventory::risk_counts(),
			'decisions_24h'       => AuditRepository::decision_counts( 24 ),
			'recent'              => $recent['items'],
			'hardening'           => Checker::summary(),
			'readiness'           => Plugin::has_woocommerce() ? ReadinessRepository::summary() : null,
			'pending_approvals'   => (int) apply_filters( 'raqvio_ag_pending_approvals_count', 0 ),
			'latest_risky_denial' => AuditRepository::latest_risky_denial(),
		);

		/**
		 * Filter dashboard data.
		 *
		 * @param array<string, mixed> $data Data.
		 */
		return rest_ensure_response( apply_filters( 'raqvio_ag_dashboard_data', $data ) );
	}
}

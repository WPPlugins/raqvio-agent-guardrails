<?php
/**
 * Hardening endpoint.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Rest;

use Raqvio\AgentGuardrails\Hardening\Checker;

defined( 'ABSPATH' ) || exit;

/**
 * GET /hardening.
 */
final class HardeningController extends BaseController {

	/** {@inheritDoc} */
	public function register_routes(): void {
		$this->route(
			'/hardening',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( Checker::run() ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}
}

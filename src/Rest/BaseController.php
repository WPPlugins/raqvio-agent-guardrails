<?php
/**
 * Shared REST helpers.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Rest;

use Raqvio\AgentGuardrails\Agents\AgentResolver;
use Raqvio\AgentGuardrails\Core\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Base controller.
 *
 * The management API is for humans in wp-admin only. Core only demands the `wp_rest`
 * nonce for cookie auth, so a request authenticated another way (application password,
 * API key, JWT…) would otherwise pass a plain capability check — letting an AI agent on
 * an admin's credentials switch off its own guardrails. Every route therefore requires
 * a valid `wp_rest` nonce and refuses application-password authentication outright.
 */
abstract class BaseController {

	/**
	 * Register routes.
	 */
	abstract public function register_routes(): void;

	/**
	 * `raqvio_ag_manage` permission (admin session only).
	 *
	 * @param \WP_REST_Request|null $request Request.
	 * @return true|\WP_Error
	 */
	public function can_manage( $request = null ) {
		return self::admin_session( $request, Capabilities::MANAGE );
	}

	/**
	 * `raqvio_ag_approve` permission (admin session only).
	 *
	 * @param \WP_REST_Request|null $request Request.
	 * @return true|\WP_Error
	 */
	public function can_approve( $request = null ) {
		return self::admin_session( $request, Capabilities::APPROVE );
	}

	/**
	 * Capability + interactive admin session (nonce-verified, never an application password).
	 *
	 * @param \WP_REST_Request|null $request    Request.
	 * @param string                $capability Capability.
	 * @return true|\WP_Error
	 */
	public static function admin_session( $request, string $capability ) {
		if ( null !== AgentResolver::app_password_uuid() ) {
			return new \WP_Error( 'raqvio_ag_forbidden', __( 'Raqvio Agent Guardrails settings cannot be changed with an application password.', 'raqvio-agent-guardrails' ), array( 'status' => 403 ) );
		}
		$nonce = '';
		if ( $request instanceof \WP_REST_Request ) {
			$nonce = (string) ( $request->get_header( 'X-WP-Nonce' ) ?? $request->get_param( '_wpnonce' ) ?? '' );
		}
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new \WP_Error( 'raqvio_ag_nonce', __( 'Raqvio Agent Guardrails can only be managed from an administrator’s wp-admin session.', 'raqvio-agent-guardrails' ), array( 'status' => 401 ) );
		}
		if ( ! current_user_can( $capability ) ) {
			return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'raqvio-agent-guardrails' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	/**
	 * Register a route with the namespace.
	 *
	 * @param non-falsy-string         $route Route.
	 * @param array<int|string, mixed> $args  Args.
	 */
	protected function route( string $route, array $args ): void {
		register_rest_route( Routes::NS, $route, $args );
	}

	/**
	 * Paging args.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function paging_args(): array {
		return array(
			'page'     => array(
				'type'    => 'integer',
				'default' => 1,
				'minimum' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'default' => 25,
				'minimum' => 1,
				'maximum' => 100,
			),
		);
	}

	/**
	 * Response with pagination headers.
	 *
	 * @param array{items: array<int, mixed>, total: int} $result   Result.
	 * @param int                                         $per_page Per page.
	 */
	protected function paged( array $result, int $per_page ): \WP_REST_Response {
		$response = rest_ensure_response( $result['items'] );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) max( 1, (int) ceil( $result['total'] / max( 1, $per_page ) ) ) );
		return $response;
	}
}

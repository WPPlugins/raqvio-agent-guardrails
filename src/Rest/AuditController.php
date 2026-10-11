<?php
/**
 * Audit log endpoints.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Rest;

use Raqvio\AgentGuardrails\Audit\AuditRepository;

defined( 'ABSPATH' ) || exit;

/**
 * GET /audit, GET /audit/{id}. Pro enables filters via `raqvio_ag_audit_query_args`.
 */
final class AuditController extends BaseController {

	/** {@inheritDoc} */
	public function register_routes(): void {
		$this->route(
			'/audit',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => $this->paging_args(),
			)
		);
		$this->route(
			'/audit/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'show' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * List.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function index( \WP_REST_Request $request ): \WP_REST_Response {
		$args = array(
			'page'     => (int) $request['page'],
			'per_page' => (int) $request['per_page'],
		);

		/**
		 * Extra query args from the request (Pro filters).
		 *
		 * @param array<string, mixed> $args    Args.
		 * @param \WP_REST_Request     $request Request.
		 */
		$args = (array) apply_filters( 'raqvio_ag_audit_query_args', $args, $request );

		return $this->paged( AuditRepository::query( $args ), (int) $args['per_page'] );
	}

	/**
	 * One entry.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show( \WP_REST_Request $request ) {
		$entry = AuditRepository::find( (int) $request['id'] );
		if ( ! $entry ) {
			return new \WP_Error( 'raqvio_ag_not_found', __( 'Entry not found.', 'raqvio-agent-guardrails' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( $entry );
	}
}

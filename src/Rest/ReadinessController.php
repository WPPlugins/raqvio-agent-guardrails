<?php
/**
 * Readiness endpoints.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Rest;

use Raqvio\AgentGuardrails\Readiness\ReadinessRepository;
use Raqvio\AgentGuardrails\Readiness\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * GET /readiness, GET /readiness/products, POST /readiness/scan.
 */
final class ReadinessController extends BaseController {

	/** {@inheritDoc} */
	public function register_routes(): void {
		$this->route(
			'/readiness',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static fn() => rest_ensure_response( ReadinessRepository::summary() ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
		$this->route(
			'/readiness/products',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'products' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array_merge(
					$this->paging_args(),
					array(
						'issue' => array(
							'type'    => 'string',
							'default' => '',
						),
					)
				),
			)
		);
		$this->route(
			'/readiness/scan',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'scan' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);
	}

	/**
	 * Products.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function products( \WP_REST_Request $request ): \WP_REST_Response {
		return $this->paged(
			ReadinessRepository::products( (int) $request['page'], (int) $request['per_page'], sanitize_key( (string) $request['issue'] ) ),
			(int) $request['per_page']
		);
	}

	/**
	 * Start a scan.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function scan() {
		$state = Scanner::start();
		return is_wp_error( $state ) ? $state : rest_ensure_response( $state );
	}
}

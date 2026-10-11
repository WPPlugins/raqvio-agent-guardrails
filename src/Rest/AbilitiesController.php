<?php
/**
 * Ability inventory endpoints.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Rest;

use Raqvio\AgentGuardrails\Risk\AbilityMetaRepository;
use Raqvio\AgentGuardrails\Risk\Classifier;
use Raqvio\AgentGuardrails\Risk\Inventory;

defined( 'ABSPATH' ) || exit;

/**
 * GET /abilities, POST /abilities/meta.
 */
final class AbilitiesController extends BaseController {

	/** {@inheritDoc} */
	public function register_routes(): void {
		$this->route(
			'/abilities',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'refresh' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		$this->route(
			'/abilities/meta',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'save_meta' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'ability'       => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[a-z0-9-]+/[a-z0-9-/]+$',
					),
					'risk_override' => array(
						'type' => array( 'string', 'null' ),
						'enum' => array_merge( Classifier::LEVELS, array( '', null ) ),
					),
					'sensitive'     => array( 'type' => 'boolean' ),
					'notes'         => array( 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * Inventory.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function index( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( Inventory::all( (bool) $request['refresh'] ) );
	}

	/**
	 * Save overrides.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function save_meta( \WP_REST_Request $request ): \WP_REST_Response {
		$data = array();
		foreach ( array( 'risk_override', 'sensitive', 'notes' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$data[ $key ] = $request[ $key ];
			}
		}
		AbilityMetaRepository::save( (string) $request['ability'], $data );
		return rest_ensure_response( Inventory::all() );
	}
}

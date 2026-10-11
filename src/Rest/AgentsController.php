<?php
/**
 * Agents endpoints.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Rest;

use Raqvio\AgentGuardrails\Agents\AgentRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Agents CRUD, matrix, and identity pickers (users, application passwords).
 */
final class AgentsController extends BaseController {

	/** {@inheritDoc} */
	public function register_routes(): void {
		$agent_args = array(
			'name'         => array( 'type' => 'string' ),
			'description'  => array( 'type' => 'string' ),
			'binding_type' => array(
				'type' => 'string',
				'enum' => array( 'app_password', 'user' ),
			),
			'binding_ref'  => array( 'type' => 'string' ),
			'wp_user_id'   => array( 'type' => 'integer' ),
			'status'       => array(
				'type' => 'string',
				'enum' => AgentRepository::STATUSES,
			),
			'default_mode' => array(
				'type' => 'string',
				'enum' => AgentRepository::DEFAULT_MODES,
			),
		);

		$this->route(
			'/agents',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $agent_args,
				),
			)
		);

		$this->route(
			'/agents/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => $agent_args,
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);

		$this->route(
			'/agents/(?P<id>\d+)/matrix',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_matrix' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'set_matrix' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'matrix' => array(
							'type'                 => 'object',
							'required'             => true,
							'additionalProperties' => array(
								'type' => 'string',
								'enum' => array_merge( AgentRepository::MATRIX_MODES, array( 'inherit' ) ),
							),
						),
					),
				),
			)
		);

		$this->route(
			'/identities/users',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'users' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'search' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		$this->route(
			'/identities/app-passwords',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'app_passwords' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'user_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * List agents.
	 */
	public function index(): \WP_REST_Response {
		return rest_ensure_response(
			array(
				'agents' => array_map( array( AgentRepository::class, 'to_api' ), AgentRepository::all() ),
				'count'  => AgentRepository::count_custom(),
			)
		);
	}

	/**
	 * One agent.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function show( \WP_REST_Request $request ) {
		$row = AgentRepository::find( (int) $request['id'] );
		if ( ! $row ) {
			return new \WP_Error( 'raqvio_ag_not_found', __( 'Agent not found.', 'raqvio-agent-guardrails' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( AgentRepository::to_api( $row ) );
	}

	/**
	 * Create.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( \WP_REST_Request $request ) {
		$id = AgentRepository::create( $this->payload( $request ) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$response = rest_ensure_response( AgentRepository::to_api( (array) AgentRepository::find( $id ) ) );
		$response->set_status( 201 );
		return $response;
	}

	/**
	 * Update.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ) {
		$result = AgentRepository::update( (int) $request['id'], $this->payload( $request ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( AgentRepository::to_api( (array) AgentRepository::find( (int) $request['id'] ) ) );
	}

	/**
	 * Delete.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( \WP_REST_Request $request ) {
		$result = AgentRepository::delete( (int) $request['id'] );
		return is_wp_error( $result ) ? $result : rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * Matrix.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_matrix( \WP_REST_Request $request ): \WP_REST_Response {
		return rest_ensure_response( (object) AgentRepository::get_matrix( (int) $request['id'] ) );
	}

	/**
	 * Save matrix.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_matrix( \WP_REST_Request $request ) {
		$result = AgentRepository::set_matrix( (int) $request['id'], (array) $request['matrix'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( (object) AgentRepository::get_matrix( (int) $request['id'] ) );
	}

	/**
	 * User search for binding.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function users( \WP_REST_Request $request ): \WP_REST_Response {
		$search = sanitize_text_field( (string) $request['search'] );
		$users  = get_users(
			array(
				'number'  => 20,
				'search'  => '' !== $search ? '*' . $search . '*' : '',
				'orderby' => 'login',
				'fields'  => array( 'ID', 'user_login', 'display_name' ),
			)
		);
		$out    = array();
		foreach ( $users as $user ) {
			$data  = get_userdata( (int) $user->ID );
			$out[] = array(
				'id'           => (int) $user->ID,
				'login'        => $user->user_login,
				'display_name' => $user->display_name,
				'roles'        => $data ? array_values( (array) $data->roles ) : array(),
			);
		}
		return rest_ensure_response( $out );
	}

	/**
	 * Application passwords of a user: name + UUID only, never the hash.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function app_passwords( \WP_REST_Request $request ): \WP_REST_Response {
		$items = \WP_Application_Passwords::get_user_application_passwords( (int) $request['user_id'] );
		$out   = array();
		foreach ( $items as $item ) {
			$out[] = array(
				'uuid'      => $item['uuid'],
				'name'      => $item['name'],
				'created'   => $item['created'] ? gmdate( 'c', (int) $item['created'] ) : null,
				'last_used' => $item['last_used'] ? gmdate( 'c', (int) $item['last_used'] ) : null,
			);
		}
		return rest_ensure_response( $out );
	}

	/**
	 * Extract payload fields present in the request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	private function payload( \WP_REST_Request $request ): array {
		$out = array();
		foreach ( array( 'name', 'description', 'binding_type', 'binding_ref', 'wp_user_id', 'status', 'default_mode' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$out[ $key ] = $request[ $key ];
			}
		}
		return $out;
	}
}

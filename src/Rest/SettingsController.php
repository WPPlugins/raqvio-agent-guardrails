<?php
/**
 * Settings endpoints.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Rest;

use Raqvio\AgentGuardrails\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * GET/POST /settings, POST /kill-switch.
 */
final class SettingsController extends BaseController {

	/** {@inheritDoc} */
	public function register_routes(): void {
		$this->route(
			'/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);

		$this->route(
			'/kill-switch',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'kill_switch' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'enabled'       => array(
						'type'     => 'boolean',
						'required' => true,
					),
					'duration_mins' => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
				),
			)
		);

		$this->route(
			'/notices/dismiss',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => static function ( \WP_REST_Request $request ) {
					\Raqvio\AgentGuardrails\Admin\Notices::remember( sanitize_key( (string) $request['id'] ) );
					return rest_ensure_response( array( 'dismissed' => true ) );
				},
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'id' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Settings (secrets such as the Slack webhook are returned masked).
	 */
	public function get(): \WP_REST_Response {
		$settings = Settings::all();
		if ( ! empty( $settings['slack_webhook'] ) ) {
			$settings['slack_webhook']     = '';
			$settings['slack_webhook_set'] = true;
		}
		$settings['kill_switch_active'] = Settings::kill_switch_active();
		return rest_ensure_response( $settings );
	}

	/**
	 * Save.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function save( \WP_REST_Request $request ): \WP_REST_Response {
		$input = (array) $request->get_json_params();
		// An empty webhook field in the form means "unchanged" unless explicitly cleared.
		if ( array_key_exists( 'slack_webhook', $input ) && '' === $input['slack_webhook'] && empty( $input['slack_webhook_clear'] ) ) {
			unset( $input['slack_webhook'] );
		}
		$was_on = Settings::kill_switch_active();
		Settings::update( Settings::sanitize( $input ) );
		$is_on = Settings::kill_switch_active();
		if ( $was_on !== $is_on ) {
			do_action( 'raqvio_ag_kill_switch_toggled', $is_on, get_current_user_id() );
		}
		return $this->get();
	}

	/**
	 * Toggle the kill switch.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function kill_switch( \WP_REST_Request $request ): \WP_REST_Response {
		$enabled = (bool) $request['enabled'];
		$minutes = (int) $request['duration_mins'];
		Settings::update(
			array(
				'kill_switch'       => $enabled,
				'kill_switch_until' => $enabled && $minutes > 0 ? time() + $minutes * MINUTE_IN_SECONDS : 0,
			)
		);
		do_action( 'raqvio_ag_kill_switch_toggled', $enabled, get_current_user_id() );
		return $this->get();
	}
}

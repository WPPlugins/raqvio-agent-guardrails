<?php
/**
 * REST route registration.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `raqvio-ag/v1` namespace.
 */
final class Routes {

	public const NS = 'raqvio-ag/v1';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'register' ) );
	}

	/**
	 * Register all controllers. Pro adds its own via `raqvio_ag_rest_controllers`.
	 */
	public static function register(): void {
		$controllers = array(
			new DashboardController(),
			new AbilitiesController(),
			new AgentsController(),
			new SettingsController(),
			new AuditController(),
			new HardeningController(),
			new ReadinessController(),
		);

		/**
		 * Additional controllers (objects with a register_routes() method).
		 *
		 * @param object[] $controllers Controllers.
		 */
		foreach ( (array) apply_filters( 'raqvio_ag_rest_controllers', $controllers ) as $controller ) {
			if ( is_object( $controller ) && method_exists( $controller, 'register_routes' ) ) {
				$controller->register_routes();
			}
		}
	}
}

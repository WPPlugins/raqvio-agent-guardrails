<?php
/**
 * Channel detection: mcp | rest | internal.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Agents;

defined( 'ABSPATH' ) || exit;

/**
 * Detects how an ability execution reached WordPress.
 */
final class Channel {

	public const MCP      = 'mcp';
	public const REST     = 'rest';
	public const INTERNAL = 'internal';

	/**
	 * Route of the REST request currently being dispatched.
	 *
	 * @var string|null
	 */
	private static ?string $route = null;

	/**
	 * Cached MCP server route prefixes.
	 *
	 * @var string[]|null
	 */
	private static ?array $mcp_routes = null;

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_filter( 'rest_pre_dispatch', array( self::class, 'capture_route' ), 0, 3 );
	}

	/**
	 * Remember the matched REST route. Returns `$result` untouched.
	 *
	 * @param mixed            $result  Pre-dispatch result.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function capture_route( $result, $server, $request ) {
		if ( $request instanceof \WP_REST_Request ) {
			self::$route = (string) $request->get_route();
		}
		return $result;
	}

	/**
	 * Current channel.
	 */
	public static function current(): string {
		if ( defined( 'WP_CLI' ) && WP_CLI && self::is_cli_mcp() ) {
			return self::MCP;
		}
		if ( null === self::$route ) {
			return ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ? self::REST : self::INTERNAL;
		}
		return self::classify_route( self::$route );
	}

	/**
	 * Classify a REST route.
	 *
	 * @param string $route Route, e.g. `/wp-abilities/v1/abilities/foo/bar/run`.
	 */
	public static function classify_route( string $route ): string {
		if ( 0 === strpos( $route, '/wp-abilities/' ) ) {
			return self::REST;
		}
		foreach ( self::mcp_routes() as $prefix ) {
			if ( 0 === strpos( $route, $prefix ) ) {
				return self::MCP;
			}
		}
		if ( preg_match( '#/mcp(?:/|$|-)#', $route ) ) {
			return self::MCP;
		}
		return self::REST;
	}

	/**
	 * Route prefixes of MCP Adapter servers (standalone plugin or WooCommerce-bundled).
	 *
	 * @return string[]
	 */
	private static function mcp_routes(): array {
		if ( null !== self::$mcp_routes ) {
			return self::$mcp_routes;
		}
		$routes = array();
		if ( class_exists( '\WP\MCP\Core\McpAdapter' ) && did_action( 'mcp_adapter_init' ) ) {
			try {
				foreach ( \WP\MCP\Core\McpAdapter::instance()->get_servers() as $server ) {
					$routes[] = '/' . trim( $server->get_server_route_namespace(), '/' ) . '/' . trim( $server->get_server_route(), '/' );
				}
			} catch ( \Throwable $e ) {
				$routes = array();
			}
		}

		/**
		 * Extra REST route prefixes to treat as MCP.
		 *
		 * @param string[] $routes Prefixes.
		 */
		self::$mcp_routes = (array) apply_filters( 'raqvio_ag_mcp_routes', $routes );
		return self::$mcp_routes;
	}

	/**
	 * `wp mcp-adapter serve` (STDIO transport).
	 */
	private static function is_cli_mcp(): bool {
		$argv = isset( $GLOBALS['argv'] ) && is_array( $GLOBALS['argv'] ) ? $GLOBALS['argv'] : array();
		return in_array( 'mcp-adapter', $argv, true );
	}

	/**
	 * Whether the current internal call comes from the core AI Client's ability resolver.
	 * The AI Client has no hook for this, so we inspect a bounded backtrace (internal calls only).
	 */
	public static function is_site_ai(): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- bounded, args ignored; no hook exists.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 25 ) as $frame ) {
			if ( isset( $frame['class'] ) && in_array( $frame['class'], array( 'WP_AI_Client_Ability_Function_Resolver' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reset (tests).
	 *
	 * @param string|null $route Route to force.
	 */
	public static function reset( ?string $route = null ): void {
		self::$route      = $route;
		self::$mcp_routes = null;
	}
}

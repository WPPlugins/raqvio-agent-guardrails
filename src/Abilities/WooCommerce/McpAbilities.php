<?php
/**
 * WooCommerce's MCP endpoint abilities.
 *
 * WooCommerce's own MCP server (`/wp-json/woocommerce/mcp`) exposes REST-derived abilities
 * (`woocommerce/products-list`, `woocommerce/orders-update`, …) that WooCommerce registers only while
 * serving an MCP request. Raqvio Agent Guardrails governs them when they run, but they are never registered on
 * admin screens, so this class describes them for the inventory, the permission matrix and rules.
 *
 * WooCommerce 11.3 removed this endpoint and its REST-derived abilities. On 11.3 and later the endpoint
 * counts as disabled, and MCP clients reach WooCommerce's own abilities through the MCP Adapter plugin.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Abilities\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Definitions and name equivalences for the WooCommerce MCP endpoint abilities.
 */
final class McpAbilities {

	/**
	 * Abilities WooCommerce registers for its MCP endpoint (see WooCommerce's AbilitiesRestBridge).
	 * Labels and descriptions are WooCommerce's own.
	 *
	 * @var array<string, array{operation: string, label: string, description: string, readonly?: bool, destructive?: bool}>
	 */
	private const DEFINITIONS = array(
		'woocommerce/products-list'   => array(
			'operation'   => 'list',
			'label'       => 'List Products',
			'description' => 'Retrieve a paginated list of products with optional filters for status, category, price range, and other attributes.',
			'readonly'    => true,
		),
		'woocommerce/products-get'    => array(
			'operation'   => 'get',
			'label'       => 'Get Product',
			'description' => 'Retrieve detailed information about a single product by ID, including price, description, images, and metadata.',
			'readonly'    => true,
		),
		'woocommerce/products-create' => array(
			'operation'   => 'create',
			'label'       => 'Create Product',
			'description' => 'Create a new product with name, price, description, and other product attributes.',
		),
		'woocommerce/products-update' => array(
			'operation'   => 'update',
			'label'       => 'Update Product',
			'description' => 'Update an existing product by modifying its attributes such as price, stock, description, or metadata.',
		),
		'woocommerce/products-delete' => array(
			'operation'   => 'delete',
			'label'       => 'Delete Product',
			'description' => 'Permanently delete a product from the store. This action cannot be undone.',
			'destructive' => true,
		),
		'woocommerce/orders-list'     => array(
			'operation'   => 'list',
			'label'       => 'List Orders',
			'description' => 'Retrieve a paginated list of orders with optional filters for status, customer, date range, and other criteria.',
			'readonly'    => true,
		),
		'woocommerce/orders-get'      => array(
			'operation'   => 'get',
			'label'       => 'Get Order',
			'description' => 'Retrieve detailed information about a single order by ID, including line items, customer details, and payment information.',
			'readonly'    => true,
		),
		'woocommerce/orders-create'   => array(
			'operation'   => 'create',
			'label'       => 'Create Order',
			'description' => 'Create a new order with customer information, line items, shipping details, and payment information.',
		),
		'woocommerce/orders-update'   => array(
			'operation'   => 'update',
			'label'       => 'Update Order',
			'description' => 'Update an existing order by modifying status, customer information, line items, or other order details.',
		),
	);

	/**
	 * WooCommerce REST controllers behind each group of abilities.
	 */
	private const CONTROLLERS = array(
		'woocommerce/products-' => array( 'WC_REST_Products_Controller', '/wc/v3/products' ),
		'woocommerce/orders-'   => array( 'WC_REST_Orders_Controller', '/wc/v3/orders' ),
	);

	/**
	 * HTTP method per operation (as WooCommerce maps them).
	 */
	private const METHODS = array(
		'list'   => 'GET',
		'get'    => 'GET',
		'create' => 'POST',
		'update' => 'PUT',
		'delete' => 'DELETE',
	);

	/**
	 * WooCommerce's factory for its REST-derived abilities (internal API: used only if present).
	 */
	private const FACTORY = 'Automattic\\WooCommerce\\Internal\\Abilities\\REST\\RestAbilityFactory';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'wp_abilities_api_init', array( self::class, 'register_for_approval' ), 20 );
		add_filter( 'raqvio_ag_approval_precheck', array( self::class, 'approval_precheck' ), 10, 2 );
		add_filter( 'woocommerce_mcp_include_ability', array( self::class, 'include_agent_tools' ), 10, 2 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
	}

	/**
	 * Raqvio Agent Guardrails's read-only agent tools, offered on WooCommerce's MCP endpoint too, so agents there can
	 * check their permissions and poll approvals. (The refund ability is not added: WooCommerce limits that
	 * endpoint by API key scope, which only applies to its own REST-derived abilities.)
	 */
	public const AGENT_TOOLS = array( 'raqvio-ag/get-my-permissions', 'raqvio-ag/get-approval-status' );

	/**
	 * `woocommerce_mcp_include_ability`.
	 *
	 * @param bool   $included   Current decision.
	 * @param string $ability_id Ability.
	 */
	public static function include_agent_tools( $included, $ability_id ): bool {
		return in_array( $ability_id, self::AGENT_TOOLS, true ) ? true : (bool) $included;
	}

	/**
	 * `raqvio_ag_approval_precheck`: WooCommerce's MCP endpoint limits each call by the API key's
	 * scope (read / write / read_write), a check that runs after Raqvio Agent Guardrails queues an approval.
	 * Only queue calls the key is allowed to make, so approving can never widen the key's scope.
	 *
	 * @param true|\WP_Error                                  $allowed Current verdict.
	 * @param \Raqvio\AgentGuardrails\Policy\ExecutionContext $ctx     Context.
	 * @return true|\WP_Error
	 */
	public static function approval_precheck( $allowed, $ctx ) {
		$name = (string) $ctx->ability;
		if ( true !== $allowed || ! self::is_mcp_ability( $name ) ) {
			return $allowed;
		}
		$controller = self::controller_for( $name );
		if ( ! $controller || ! class_exists( $controller[0] ) ) {
			return $allowed;
		}
		$method = self::METHODS[ self::DEFINITIONS[ $name ]['operation'] ];
		if ( ! apply_filters( 'woocommerce_check_rest_ability_permissions_for_method', false, $method, new $controller[0]() ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
			return new \WP_Error( 'raqvio_ag_key_scope', __( 'The WooCommerce API key this agent uses does not allow this operation, so it was not sent for approval.', 'raqvio-agent-guardrails' ) );
		}
		return true;
	}

	/**
	 * REST controller class and route for an MCP endpoint ability.
	 *
	 * @param string $name Ability.
	 * @return array{0: string, 1: string}|null
	 */
	private static function controller_for( string $name ): ?array {
		foreach ( self::CONTROLLERS as $prefix => $controller ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				return $controller;
			}
		}
		return null;
	}

	/**
	 * WooCommerce registers its MCP endpoint abilities only while serving an MCP request, so an approved
	 * request for one of them could not run when an administrator approves it in wp-admin. For
	 * Raqvio Agent Guardrails's "Approve and run" request only, register them the same way WooCommerce does.
	 */
	public static function register_for_approval(): void {
		$register = array( self::FACTORY, 'register_controller_abilities' );
		if ( ! self::is_approval_request() || ! self::endpoint_enabled() || ! is_callable( $register ) ) {
			return;
		}
		// The approved call already passed the API key scope check when it was queued (approval_precheck),
		// and still runs as the agent's user, so WooCommerce's REST capability checks apply as usual.
		add_filter( 'woocommerce_check_rest_ability_permissions_for_method', '__return_true' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.

		foreach ( self::CONTROLLERS as $prefix => $controller ) {
			$abilities = array();
			foreach ( self::DEFINITIONS as $name => $definition ) {
				if ( 0 === strpos( $name, $prefix ) && ! wp_has_ability( $name ) ) {
					$abilities[] = array(
						'id'          => $name,
						'operation'   => $definition['operation'],
						'label'       => $definition['label'],
						'description' => $definition['description'],
					);
				}
			}
			if ( $abilities ) {
				call_user_func(
					$register,
					array(
						'controller' => $controller[0],
						'route'      => $controller[1],
						'abilities'  => $abilities,
					)
				);
			}
		}
	}

	/**
	 * Whether this is a REST request to approve (and run) a Raqvio Agent Guardrails approval.
	 */
	private static function is_approval_request(): bool {
		if ( ! function_exists( 'wp_is_serving_rest_request' ) || ! wp_is_serving_rest_request() ) {
			return false;
		}
		// Decode first: sanitize_text_field() strips percent-encoded octets (plain permalinks use ?rest_route=%2F…).
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized after decoding.
		return (bool) preg_match( '#/raqvio-ag/v1/approvals/\d+/approve(?:[/?&]|$)#', $uri );
	}

	/**
	 * Abilities that take the same input for the same operation (WooCommerce ability ↔ MCP endpoint ability).
	 */
	public const PRODUCT_UPDATE = array( 'woocommerce/product-update', 'woocommerce/products-update' );
	public const PRODUCT_CREATE = array( 'woocommerce/product-create', 'woocommerce/products-create' );
	public const PRODUCT_DELETE = array( 'woocommerce/product-delete', 'woocommerce/products-delete' );
	public const ORDER_STATUS   = array( 'woocommerce/order-update-status', 'woocommerce/orders-update' );

	/**
	 * Definitions.
	 *
	 * @return array<string, array{operation: string, label: string, description: string, readonly?: bool, destructive?: bool}>
	 */
	public static function definitions(): array {
		return self::DEFINITIONS;
	}

	/**
	 * WooCommerce version that removed its MCP endpoint.
	 */
	public const REMOVED_IN = '11.3.0';

	/**
	 * Whether WooCommerce's MCP endpoint is enabled on this site.
	 */
	public static function endpoint_enabled(): bool {
		// Checked first: on WooCommerce 11.3 and later the feature check is deprecated and logs a notice.
		if ( self::endpoint_removed() || ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			return false;
		}
		return (bool) \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'mcp_integration' );
	}

	/**
	 * Whether the active WooCommerce version no longer has the MCP endpoint (WooCommerce 11.3 and later).
	 */
	public static function endpoint_removed(): bool {
		return defined( 'WC_VERSION' ) && version_compare( (string) WC_VERSION, self::REMOVED_IN, '>=' );
	}

	/**
	 * Whether an ability is one of WooCommerce's MCP endpoint abilities.
	 *
	 * @param string $name Ability name.
	 */
	public static function is_mcp_ability( string $name ): bool {
		return isset( self::DEFINITIONS[ $name ] );
	}
}

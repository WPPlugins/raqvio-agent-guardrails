<?php
/**
 * Ability inventory.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Risk;

use Raqvio\AgentGuardrails\Abilities\WooCommerce\McpAbilities;

use Raqvio\AgentGuardrails\Core\AbilitiesBridge;

defined( 'ABSPATH' ) || exit;

/**
 * Enumerates registered abilities with risk, exposure and source. Cached in a transient,
 * invalidated whenever plugins change.
 */
final class Inventory {

	public const TRANSIENT = 'raqvio_ag_inventory';

	/**
	 * Bump when the row shape changes, so caches written by older code are ignored.
	 */
	private const CACHE_VERSION = 3;

	/**
	 * Input property names that suggest the ability changes data.
	 */
	private const WRITE_FIELDS = array( 'price', 'regular_price', 'sale_price', 'amount', 'stock', 'stock_quantity', 'quantity', 'force', 'delete', 'content', 'description', 'short_description', 'title', 'name', 'note', 'meta', 'role', 'password', 'email', 'status', 'refund', 'value', 'data' );

	/**
	 * Hooks.
	 */
	public static function init(): void {
		// Toggling WooCommerce's MCP feature adds or removes its endpoint abilities.
		foreach ( array( 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'switch_theme', 'add_option_woocommerce_feature_mcp_integration_enabled', 'update_option_woocommerce_feature_mcp_integration_enabled' ) as $hook ) {
			add_action( $hook, array( self::class, 'invalidate' ) );
		}
	}

	/**
	 * Drop the cache.
	 */
	public static function invalidate(): void {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * Inventory rows.
	 *
	 * @param bool $fresh Bypass the cache.
	 * @return array<int, array<string, mixed>>
	 */
	public static function all( bool $fresh = false ): array {
		if ( ! $fresh ) {
			$cached = get_transient( self::TRANSIENT );
			if ( is_array( $cached ) && self::CACHE_VERSION === ( $cached['v'] ?? null ) && is_array( $cached['rows'] ?? null ) ) {
				return $cached['rows'];
			}
		}

		$meta = AbilityMetaRepository::all();
		$rows = array();
		foreach ( AbilitiesBridge::get_abilities() as $name => $ability ) {
			$annotations    = (array) $ability->get_meta_item( 'annotations', array() );
			$classification = Classifier::classify( $name, $ability->get_description(), $annotations );
			$override       = $meta[ $name ]['risk_override'] ?? null;

			$rows[] = array(
				'name'           => $name,
				'label'          => $ability->get_label(),
				'description'    => $ability->get_description(),
				'category'       => $ability->get_category(),
				'source'         => self::source( $ability ),
				'public'         => AbilitiesBridge::is_public( $ability ),
				'show_in_rest'   => (bool) $ability->get_meta_item( 'show_in_rest', false ),
				'annotations'    => $annotations,
				'write_fields'   => self::write_fields( $ability->get_input_schema(), $annotations ),
				'detected_risk'  => $classification['risk'],
				'risk_source'    => $override ? 'override' : $classification['source'],
				'risk'           => $override ? $override : $classification['risk'],
				'risk_override'  => $override,
				'sensitive'      => ! empty( $meta[ $name ]['is_sensitive'] ),
				'notes'          => (string) ( $meta[ $name ]['notes'] ?? '' ),
				'non_reversible' => self::is_non_reversible( $name, $classification['risk'] ),
				'governed'       => ! \Raqvio\AgentGuardrails\Policy\Governor::is_exempt( $name ),
			);
		}

		if ( McpAbilities::endpoint_enabled() ) {
			$registered = array_column( $rows, 'name' );
			foreach ( McpAbilities::definitions() as $name => $definition ) {
				if ( in_array( $name, $registered, true ) ) {
					continue;
				}
				$annotations    = array_filter(
					array(
						'readonly'    => ! empty( $definition['readonly'] ),
						'destructive' => ! empty( $definition['destructive'] ),
					)
				);
				$classification = Classifier::classify( $name, $definition['description'], $annotations );
				$override       = $meta[ $name ]['risk_override'] ?? null;
				$rows[]         = array(
					'name'           => $name,
					'label'          => $definition['label'],
					'description'    => $definition['description'],
					'category'       => 'woocommerce',
					'source'         => 'WooCommerce',
					'public'         => true,
					'show_in_rest'   => false,
					'mcp_only'       => true,
					'annotations'    => $annotations,
					'write_fields'   => array(),
					'detected_risk'  => $classification['risk'],
					'risk_source'    => $override ? 'override' : $classification['source'],
					'risk'           => $override ? $override : $classification['risk'],
					'risk_override'  => $override,
					'sensitive'      => ! empty( $meta[ $name ]['is_sensitive'] ),
					'notes'          => (string) ( $meta[ $name ]['notes'] ?? '' ),
					'non_reversible' => self::is_non_reversible( $name, $classification['risk'] ),
					'governed'       => true,
				);
			}
		}

		usort( $rows, static fn( $a, $b ) => strcmp( $a['name'], $b['name'] ) );

		set_transient(
			self::TRANSIENT,
			array(
				'v'    => self::CACHE_VERSION,
				'rows' => $rows,
			),
			12 * HOUR_IN_SECONDS
		);
		return $rows;
	}

	/**
	 * Counts per risk level.
	 *
	 * @return array<string, int>
	 */
	public static function risk_counts(): array {
		$counts = array_fill_keys( Classifier::LEVELS, 0 );
		foreach ( self::all() as $row ) {
			++$counts[ $row['risk'] ];
		}
		return $counts;
	}

	/**
	 * Refund / payment actions cannot be rolled back.
	 *
	 * @param string $name Ability.
	 * @param string $risk Risk.
	 */
	public static function is_non_reversible( string $name, string $risk ): bool {
		return 'financial' === $risk && (bool) preg_match( '/refund|payment|charge|payout|capture/', $name );
	}

	/**
	 * Write-like property names found in the input schema.
	 *
	 * @param array<string, mixed> $schema      Input schema.
	 * @param array<string, mixed> $annotations Annotations.
	 * @return string[]
	 */
	private static function write_fields( array $schema, array $annotations ): array {
		if ( ! empty( $annotations['readonly'] ) ) {
			return array();
		}
		$found = array();
		$walk  = static function ( array $node ) use ( &$walk, &$found ): void {
			foreach ( (array) ( $node['properties'] ?? array() ) as $key => $child ) {
				if ( in_array( strtolower( (string) $key ), self::WRITE_FIELDS, true ) ) {
					$found[ $key ] = true;
				}
				if ( is_array( $child ) ) {
					$walk( $child );
				}
			}
			foreach ( array( 'oneOf', 'anyOf', 'allOf' ) as $combinator ) {
				foreach ( (array) ( $node[ $combinator ] ?? array() ) as $branch ) {
					if ( is_array( $branch ) ) {
						$walk( $branch );
					}
				}
			}
		};
		$walk( $schema );
		return array_keys( $found );
	}

	/**
	 * Best-effort source plugin.
	 *
	 * @param \WP_Ability $ability Ability.
	 */
	private static function source( \WP_Ability $ability ): string {
		$namespace = strtok( $ability->get_name(), '/' );
		$known     = array(
			'core'        => 'WordPress',
			'woocommerce' => 'WooCommerce',
			'mcp-adapter' => 'MCP Adapter',
			'raqvio-ag'   => 'Raqvio Agent Guardrails',
		);
		if ( isset( $known[ $namespace ] ) ) {
			return $known[ $namespace ];
		}

		try {
			$property = new \ReflectionProperty( \WP_Ability::class, 'execute_callback' );
			$callback = $property->getValue( $ability );
			$file     = null;
			if ( $callback instanceof \Closure || ( is_string( $callback ) && function_exists( $callback ) ) ) {
				$file = ( new \ReflectionFunction( $callback ) )->getFileName();
			} elseif ( is_array( $callback ) && 2 === count( $callback ) ) {
				$file = ( new \ReflectionMethod( $callback[0], (string) $callback[1] ) )->getFileName();
			} elseif ( ! $callback ) {
				$file = ( new \ReflectionClass( $ability ) )->getFileName();
			}
			if ( $file ) {
				$plugin = self::plugin_for_file( (string) $file );
				if ( $plugin ) {
					return $plugin;
				}
			}
		} catch ( \Throwable $e ) {
			// Best effort only.
			unset( $e );
		}

		return (string) $namespace;
	}

	/**
	 * Plugin name owning a file.
	 *
	 * @param string $file Absolute path.
	 */
	private static function plugin_for_file( string $file ): ?string {
		$file = wp_normalize_path( $file );
		$base = wp_normalize_path( WP_PLUGIN_DIR ) . '/';
		if ( 0 !== strpos( $file, $base ) ) {
			return 0 === strpos( $file, wp_normalize_path( get_theme_root() ) ) ? __( 'Theme', 'raqvio-agent-guardrails' ) : null;
		}
		$dir = strtok( substr( $file, strlen( $base ) ), '/' );
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( get_plugins() as $plugin_file => $data ) {
			if ( 0 === strpos( $plugin_file, $dir . '/' ) || $plugin_file === $dir ) {
				return (string) $data['Name'];
			}
		}
		return (string) $dir;
	}
}

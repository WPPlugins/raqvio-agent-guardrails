<?php
/**
 * Credential & exposure hardening checks.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Hardening;

use Raqvio\AgentGuardrails\Core\AbilitiesBridge;
use Raqvio\AgentGuardrails\Core\Capabilities;
use Raqvio\AgentGuardrails\Core\Settings;
use Raqvio\AgentGuardrails\Risk\Inventory;

defined( 'ABSPATH' ) || exit;

/**
 * Presence-only checks. Key values are never read into PHP, displayed, transmitted or stored.
 */
final class Checker {

	/**
	 * Run all checks.
	 *
	 * @return array<int, array{id: string, label: string, status: string, message: string, fix: string}>
	 */
	public static function run(): array {
		$checks = array_merge(
			array( self::enforcement() ),
			self::connector_keys(),
			array(
				self::mcp_adapter(),
				self::public_abilities(),
				self::admin_app_passwords(),
				self::agent_users(),
				self::kill_switch(),
			)
		);

		/**
		 * Filter hardening checks.
		 *
		 * @param array<int, array<string, string>> $checks Checks.
		 */
		$filtered = (array) apply_filters( 'raqvio_ag_hardening_checks', $checks );

		// Extensions may add rows: normalize them so the UI and summary can rely on the shape.
		$out = array();
		foreach ( $filtered as $check ) {
			if ( ! is_array( $check ) ) {
				continue;
			}
			$status = in_array( $check['status'] ?? '', array( 'pass', 'warn', 'fail', 'info' ), true ) ? (string) $check['status'] : 'info';
			$out[]  = self::row( (string) ( $check['id'] ?? '' ), (string) ( $check['label'] ?? '' ), $status, (string) ( $check['message'] ?? '' ), (string) ( $check['fix'] ?? '' ) );
		}
		return $out;
	}

	/**
	 * Summary counts.
	 *
	 * @return array{pass: int, warn: int, fail: int, info: int}
	 */
	public static function summary(): array {
		$out = array(
			'pass' => 0,
			'warn' => 0,
			'fail' => 0,
			'info' => 0,
		);
		foreach ( self::run() as $check ) {
			switch ( $check['status'] ) {
				case 'pass':
					++$out['pass'];
					break;
				case 'warn':
					++$out['warn'];
					break;
				case 'fail':
					++$out['fail'];
					break;
				default:
					++$out['info'];
			}
		}
		return $out;
	}

	/**
	 * Build a check row.
	 *
	 * @param string $id      Id.
	 * @param string $label   Label.
	 * @param string $status  pass | warn | fail | info.
	 * @param string $message Message.
	 * @param string $fix     Fix instructions.
	 * @return array{id: string, label: string, status: string, message: string, fix: string}
	 */
	private static function row( string $id, string $label, string $status, string $message, string $fix = '' ): array {
		return array(
			'id'      => $id,
			'label'   => $label,
			'status'  => $status,
			'message' => $message,
			'fix'     => $fix,
		);
	}

	/**
	 * WordPress 7.1 enforcement availability.
	 *
	 * @return array{id: string, label: string, status: string, message: string, fix: string}
	 */
	private static function enforcement(): array {
		$label = __( 'Enforcement available', 'raqvio-agent-guardrails' );
		if ( ! AbilitiesBridge::api_available() ) {
			return self::row( 'enforcement', $label, 'fail', __( 'The Abilities API is not available. Raqvio Agent Guardrails needs WordPress 6.9 or newer.', 'raqvio-agent-guardrails' ), __( 'Update WordPress.', 'raqvio-agent-guardrails' ) );
		}
		if ( ! AbilitiesBridge::supports_enforcement() ) {
			return self::row( 'enforcement', $label, 'warn', __( 'Audit-only mode: this WordPress version can log agent actions but cannot block them.', 'raqvio-agent-guardrails' ), __( 'Update to WordPress 7.1 or newer to enforce policies.', 'raqvio-agent-guardrails' ) );
		}
		return self::row( 'enforcement', $label, 'pass', __( 'Policies are enforced on every ability execution.', 'raqvio-agent-guardrails' ) );
	}

	/**
	 * AI provider keys stored via the Connectors screen.
	 *
	 * @return array<int, array<string, string>>
	 */
	private static function connector_keys(): array {
		if ( ! function_exists( 'wp_get_connectors' ) ) {
			return array();
		}
		$rows = array();
		foreach ( wp_get_connectors() as $id => $connector ) {
			$auth = $connector['authentication'] ?? array();
			if ( 'ai_provider' !== ( $connector['type'] ?? '' ) || 'api_key' !== ( $auth['method'] ?? '' ) || empty( $auth['setting_name'] ) ) {
				continue;
			}
			$source = self::key_source( (string) $auth['setting_name'], (string) ( $auth['env_var_name'] ?? '' ), (string) ( $auth['constant_name'] ?? '' ) );
			/* translators: %s: provider name, e.g. Anthropic */
			$label    = sprintf( __( '%s API key storage', 'raqvio-agent-guardrails' ), (string) $connector['name'] );
			$constant = (string) ( $auth['constant_name'] ?? '' );

			switch ( $source ) {
				case 'database':
					$rows[] = self::row(
						'connector_' . $id,
						$label,
						'warn',
						__( 'The key is stored in the database, where database backups, exports and SQL access can expose it.', 'raqvio-agent-guardrails' ),
						$constant
							/* translators: %s: constant name */
							? sprintf( __( 'Define %s in wp-config.php or as an environment variable, then remove the key from Settings → Connectors.', 'raqvio-agent-guardrails' ), $constant )
							: __( 'Move the key to wp-config.php or an environment variable.', 'raqvio-agent-guardrails' )
					);
					break;
				case 'constant':
				case 'env':
					$rows[] = self::row(
						'connector_' . $id,
						$label,
						'pass',
						'env' === $source ? __( 'The key is provided by an environment variable.', 'raqvio-agent-guardrails' ) : __( 'The key is defined in wp-config.php.', 'raqvio-agent-guardrails' )
					);
					break;
				default:
					$rows[] = self::row( 'connector_' . $id, $label, 'info', __( 'Not configured.', 'raqvio-agent-guardrails' ) );
			}
		}
		return $rows;
	}

	/**
	 * Where a connector key lives, without reading its value (mirrors core's env → constant → DB order).
	 *
	 * @param string $setting_name  Option name.
	 * @param string $env_var_name  Env var.
	 * @param string $constant_name Constant.
	 * @return string env | constant | database | none
	 */
	public static function key_source( string $setting_name, string $env_var_name, string $constant_name ): string {
		if ( '' !== $env_var_name ) {
			$env = getenv( $env_var_name );
			if ( false !== $env && '' !== $env ) {
				return 'env';
			}
		}
		if ( '' !== $constant_name && defined( $constant_name ) ) {
			$const = constant( $constant_name );
			if ( is_string( $const ) && '' !== $const ) {
				return 'constant';
			}
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- presence check only; the value never leaves MySQL.
		$length = (int) $wpdb->get_var( $wpdb->prepare( "SELECT LENGTH(option_value) FROM {$wpdb->options} WHERE option_name = %s", $setting_name ) );
		return $length > 0 ? 'database' : 'none';
	}

	/**
	 * MCP Adapter presence.
	 *
	 * @return array{id: string, label: string, status: string, message: string, fix: string}
	 */
	private static function mcp_adapter(): array {
		$label  = __( 'MCP Adapter', 'raqvio-agent-guardrails' );
		$active = class_exists( '\WP\MCP\Core\McpAdapter' );
		$woo    = \Raqvio\AgentGuardrails\Abilities\WooCommerce\McpAbilities::endpoint_enabled();

		if ( ! $active && ! $woo ) {
			$message = \Raqvio\AgentGuardrails\Abilities\WooCommerce\McpAbilities::endpoint_removed()
				? __( 'No MCP server is active. Since WooCommerce 11.3, MCP clients reach WooCommerce through the MCP Adapter plugin. Agents can still use the REST Abilities endpoint with application passwords.', 'raqvio-agent-guardrails' )
				: __( 'No MCP server is active. Agents can still use the REST Abilities endpoint with application passwords.', 'raqvio-agent-guardrails' );
			return self::row( 'mcp', $label, 'info', $message );
		}
		$message = $woo
			? __( 'WooCommerce MCP is enabled (/wp-json/woocommerce/mcp). It authenticates with WooCommerce REST API keys; bind those keys’ users as agents.', 'raqvio-agent-guardrails' )
			: __( 'The MCP Adapter is active. MCP calls are labelled and governed.', 'raqvio-agent-guardrails' );
		return self::row( 'mcp', $label, 'pass', $message );
	}

	/**
	 * Public / MCP-exposed abilities with elevated risk.
	 *
	 * @return array{id: string, label: string, status: string, message: string, fix: string}
	 */
	private static function public_abilities(): array {
		$label  = __( 'Publicly exposed abilities', 'raqvio-agent-guardrails' );
		$public = array_filter( Inventory::all(), static fn( $row ) => $row['public'] );
		$risky  = array_filter( $public, static fn( $row ) => 'read' !== $row['risk'] );

		if ( ! $public ) {
			return self::row( 'public_abilities', $label, 'pass', __( 'No abilities are exposed publicly or to MCP.', 'raqvio-agent-guardrails' ) );
		}
		if ( $risky ) {
			return self::row(
				'public_abilities',
				$label,
				'warn',
				sprintf(
					/* translators: 1: total count, 2: risky count, 3: ability names */
					__( '%1$d abilities are exposed, %2$d of which can change data: %3$s.', 'raqvio-agent-guardrails' ),
					count( $public ),
					count( $risky ),
					implode( ', ', array_slice( wp_list_pluck( $risky, 'name' ), 0, 8 ) )
				),
				__( 'Make sure every agent has an explicit allow/deny for these abilities on the Agents screen.', 'raqvio-agent-guardrails' )
			);
		}
		/* translators: %d: count */
		return self::row( 'public_abilities', $label, 'pass', sprintf( __( '%d read-only abilities are exposed.', 'raqvio-agent-guardrails' ), count( $public ) ) );
	}

	/**
	 * Application passwords on administrator accounts.
	 *
	 * @return array{id: string, label: string, status: string, message: string, fix: string}
	 */
	private static function admin_app_passwords(): array {
		$label = __( 'Administrator application passwords', 'raqvio-agent-guardrails' );
		if ( ! class_exists( 'WP_Application_Passwords' ) ) {
			return self::row( 'admin_app_passwords', $label, 'info', __( 'Application passwords are not available.', 'raqvio-agent-guardrails' ) );
		}
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'fields' => array( 'ID', 'user_login' ),
				'number' => 200,
			)
		);
		$with   = array();
		foreach ( $admins as $admin ) {
			if ( \WP_Application_Passwords::get_user_application_passwords( (int) $admin->ID ) ) {
				$with[] = $admin->user_login;
			}
		}
		if ( ! $with ) {
			return self::row( 'admin_app_passwords', $label, 'pass', __( 'No administrator has an application password.', 'raqvio-agent-guardrails' ) );
		}
		return self::row(
			'admin_app_passwords',
			$label,
			'warn',
			/* translators: %s: user logins */
			sprintf( __( 'These administrators have application passwords: %s. An agent using one has full admin power.', 'raqvio-agent-guardrails' ), implode( ', ', $with ) ),
			__( 'Create a dedicated user with the “AI Agent (Raqvio Agent Guardrails)” role for each agent, give it only the capabilities it needs, and revoke admin application passwords used by agents.', 'raqvio-agent-guardrails' )
		);
	}

	/**
	 * Dedicated agent users.
	 *
	 * @return array{id: string, label: string, status: string, message: string, fix: string}
	 */
	private static function agent_users(): array {
		$label = __( 'Dedicated agent users', 'raqvio-agent-guardrails' );
		$count = count(
			get_users(
				array(
					'role'   => Capabilities::AGENT_ROLE,
					'fields' => 'ID',
					'number' => 1,
				)
			)
		);
		if ( $count ) {
			return self::row( 'agent_users', $label, 'pass', __( 'At least one user has the AI Agent role.', 'raqvio-agent-guardrails' ) );
		}
		return self::row( 'agent_users', $label, 'info', __( 'No users have the AI Agent role yet.', 'raqvio-agent-guardrails' ), __( 'Users → Add New, role “AI Agent (Raqvio Agent Guardrails)”, then create an application password for it.', 'raqvio-agent-guardrails' ) );
	}

	/**
	 * Kill switch state.
	 *
	 * @return array{id: string, label: string, status: string, message: string, fix: string}
	 */
	private static function kill_switch(): array {
		$label = __( 'Emergency kill switch', 'raqvio-agent-guardrails' );
		if ( Settings::kill_switch_active() ) {
			return self::row( 'kill_switch', $label, 'warn', __( 'The kill switch is ON: every governed agent action is blocked.', 'raqvio-agent-guardrails' ) );
		}
		return self::row( 'kill_switch', $label, 'info', __( 'Off. Use the admin bar toggle to block all agents instantly.', 'raqvio-agent-guardrails' ) );
	}
}

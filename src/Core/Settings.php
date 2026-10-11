<?php
/**
 * Plugin settings (single autoloaded option).
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Typed access to the `raqvio_ag_settings` option.
 */
final class Settings {

	public const OPTION = 'raqvio_ag_settings';

	public const DEFAULT_RETENTION_DAYS = 30;

	/**
	 * Per-request cache.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $cache = null;

	/**
	 * Default values.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		$defaults = array(
			'kill_switch'              => false,
			'kill_switch_until'        => 0,
			'govern_all'               => false,
			'unknown_agent_defaults'   => array(
				'read'        => 'allow',
				'write'       => 'deny',
				'financial'   => 'deny',
				'destructive' => 'deny',
			),
			'shop_manager_access'      => false,
			'delete_data_on_uninstall' => false,
			'redaction_keys'           => array(),
			'audit_retention_days'     => self::DEFAULT_RETENTION_DAYS,
		);

		/**
		 * Default values for additional settings (Raqvio Agent Guardrails Pro adds its own).
		 *
		 * @param array<string, mixed> $extra Extra defaults.
		 */
		$extra = (array) apply_filters( 'raqvio_ag_settings_defaults', array() );
		return array_merge( $extra, $defaults );
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
		}
		return self::$cache;
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key     Key.
	 * @param mixed  $fallback Fallback when missing.
	 * @return mixed
	 */
	public static function get( string $key, $fallback = null ) {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Update several settings (already sanitized).
	 *
	 * @param array<string, mixed> $values Values.
	 */
	public static function update( array $values ): void {
		$previous = self::all();
		$all      = array_merge( $previous, $values );
		update_option( self::OPTION, $all, true );
		self::$cache = $all;
		do_action( 'raqvio_ag_settings_updated', $all, $previous );
	}

	/**
	 * Sanitize an incoming settings payload. Unknown keys are dropped.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return array<string, mixed>
	 */
	public static function sanitize( array $input ): array {
		$out      = array();
		$defaults = self::defaults();

		foreach ( array( 'kill_switch', 'govern_all', 'shop_manager_access', 'delete_data_on_uninstall' ) as $bool ) {
			if ( array_key_exists( $bool, $input ) ) {
				$out[ $bool ] = (bool) rest_sanitize_boolean( (string) $input[ $bool ] );
			}
		}

		if ( array_key_exists( 'kill_switch_until', $input ) ) {
			$out['kill_switch_until'] = max( 0, (int) $input['kill_switch_until'] );
		}

		if ( isset( $input['unknown_agent_defaults'] ) && is_array( $input['unknown_agent_defaults'] ) ) {
			$map = array();
			foreach ( $defaults['unknown_agent_defaults'] as $risk => $default ) {
				$value        = $input['unknown_agent_defaults'][ $risk ] ?? $default;
				$map[ $risk ] = in_array( $value, array( 'allow', 'deny' ), true ) ? $value : $default;
			}
			$out['unknown_agent_defaults'] = $map;
		}

		if ( isset( $input['redaction_keys'] ) ) {
			$keys = is_array( $input['redaction_keys'] ) ? $input['redaction_keys'] : explode( ',', (string) $input['redaction_keys'] );
			$keys = array_values( array_filter( array_map( static fn( $k ) => sanitize_key( trim( (string) $k ) ), $keys ) ) );

			$out['redaction_keys'] = array_slice( array_unique( $keys ), 0, 100 );
		}

		if ( array_key_exists( 'audit_retention_days', $input ) ) {
			$out['audit_retention_days'] = min( 365, max( 1, (int) $input['audit_retention_days'] ) );
		}
		/**
		 * Sanitize additional settings. Return only keys you own; core keys are already handled.
		 *
		 * @param array<string, mixed> $extra Sanitized extra values.
		 * @param array<string, mixed> $input Raw input.
		 */
		$extra = (array) apply_filters( 'raqvio_ag_sanitize_settings', array(), $input );
		return array_merge( $extra, $out );
	}

	/**
	 * Whether the emergency kill switch is currently active (honours expiry).
	 */
	public static function kill_switch_active(): bool {
		if ( ! self::get( 'kill_switch', false ) ) {
			return false;
		}
		$until = (int) self::get( 'kill_switch_until', 0 );
		return 0 === $until || $until > time();
	}

	/**
	 * Reset the per-request cache (tests / option changes from elsewhere).
	 */
	public static function flush(): void {
		self::$cache = null;
	}
}

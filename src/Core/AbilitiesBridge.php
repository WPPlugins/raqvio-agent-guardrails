<?php
/**
 * The single place where Raqvio Agent Guardrails touches Abilities API hooks.
 *
 * Keeping every hook name and signature here isolates us from Abilities API changes
 * (see docs/spike-findings.md §1 for the verified 7.1 lifecycle).
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Core;

use Raqvio\AgentGuardrails\Abilities\Registrar;
use Raqvio\AgentGuardrails\Policy\Governor;

defined( 'ABSPATH' ) || exit;

/**
 * Abilities API adapter.
 */
final class AbilitiesBridge {

	/**
	 * Governor that receives lifecycle events.
	 *
	 * @var Governor|null
	 */
	private static ?Governor $governor = null;

	/**
	 * Register hooks.
	 *
	 * @param Governor $governor Governor instance.
	 */
	public static function init( Governor $governor ): void {
		self::$governor = $governor;

		if ( ! self::api_available() ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( Registrar::class, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( Registrar::class, 'register_abilities' ) );
		// WooCommerce's convention for extension abilities (10.9+): register definition classes.
		add_filter( 'woocommerce_ability_definition_classes', array( Registrar::class, 'woocommerce_definitions' ) );

		if ( self::supports_enforcement() ) {
			// Enforcement runs early so nothing executes before we decide.
			add_filter( 'wp_pre_execute_ability', array( self::class, 'pre_execute' ), 1, 4 );
			// Detect short-circuits by other plugins after us.
			add_filter( 'wp_pre_execute_ability', array( self::class, 'pre_execute_late' ), PHP_INT_MAX, 2 );
			add_filter( 'wp_ability_normalize_input', array( self::class, 'normalize_input' ), PHP_INT_MAX, 2 );
			add_filter( 'wp_ability_validate_input', array( self::class, 'validate_input' ), PHP_INT_MAX, 3 );
			add_filter( 'wp_ability_permission_result', array( self::class, 'permission_result' ), PHP_INT_MAX, 4 );
			add_action( 'wp_before_execute_ability', array( self::class, 'before_execute' ), 10, 3 );
			add_filter( 'wp_ability_execute_result', array( self::class, 'execute_result' ), PHP_INT_MAX, 2 );
			add_filter( 'wp_ability_validate_output', array( self::class, 'validate_output' ), PHP_INT_MAX, 3 );
			add_action( 'wp_after_execute_ability', array( self::class, 'after_execute' ), PHP_INT_MAX, 3 );
		} else {
			// 6.9 / 7.0: observe-only.
			add_action( 'wp_before_execute_ability', array( self::class, 'before_execute_audit_only' ), 1, 2 );
			add_action( 'wp_after_execute_ability', array( self::class, 'after_execute_audit_only' ), PHP_INT_MAX, 3 );
		}

		add_action( 'shutdown', array( $governor, 'flush' ), 1 );
	}

	/**
	 * The governor (set in init()).
	 */
	private static function governor(): Governor {
		if ( null === self::$governor ) {
			self::$governor = Governor::instance();
		}
		return self::$governor;
	}

	/**
	 * Whether the Abilities API (6.9+) is present at all.
	 */
	public static function api_available(): bool {
		return function_exists( 'wp_register_ability' ) && class_exists( 'WP_Ability' );
	}

	/**
	 * Whether the 7.1 execution-lifecycle filters exist.
	 *
	 * `WP_Filter_Sentinel` already ships in 7.0, so we detect by version.
	 */
	public static function supports_enforcement(): bool {
		$version  = (string) get_bloginfo( 'version' );
		$supports = self::api_available() && version_compare( $version, '7.1-alpha', '>=' );

		/**
		 * Override enforcement feature detection (e.g. for a 7.1 beta or back-port).
		 *
		 * @param bool $supports Detected support.
		 */
		return (bool) apply_filters( 'raqvio_ag_supports_enforcement', $supports );
	}

	/**
	 * Registered abilities, keyed by name.
	 *
	 * @return array<string, \WP_Ability>
	 */
	public static function get_abilities(): array {
		if ( ! self::api_available() || ! did_action( 'init' ) ) {
			return array();
		}
		$out = array();
		foreach ( wp_get_abilities() as $ability ) {
			$out[ $ability->get_name() ] = $ability;
		}
		return $out;
	}

	/**
	 * One ability.
	 *
	 * @param string $name Ability name.
	 */
	public static function get_ability( string $name ): ?\WP_Ability {
		if ( ! self::api_available() || ! did_action( 'init' ) ) {
			return null;
		}
		return wp_get_ability( $name );
	}

	/**
	 * Execute an ability server-side (used for approval re-execution).
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $input Input.
	 * @return mixed|\WP_Error
	 */
	public static function execute( string $name, $input ) {
		$ability = self::get_ability( $name );
		if ( ! $ability ) {
			return new \WP_Error( 'raqvio_ag_ability_missing', __( 'The ability is no longer registered.', 'raqvio-agent-guardrails' ) );
		}
		return $ability->execute( $input );
	}

	/**
	 * Read a meta item without assuming it exists on older cores.
	 *
	 * @param \WP_Ability $ability Ability.
	 * @param string      $key     Meta key.
	 * @param mixed       $fallback Fallback.
	 * @return mixed
	 */
	public static function meta( \WP_Ability $ability, string $key, $fallback = null ) {
		return $ability->get_meta_item( $key, $fallback );
	}

	/**
	 * Whether an ability is exposed publicly / to MCP.
	 *
	 * @param \WP_Ability $ability Ability.
	 */
	public static function is_public( \WP_Ability $ability ): bool {
		$mcp = self::meta( $ability, 'mcp', array() );
		return true === self::meta( $ability, 'public', false )
			|| ( is_array( $mcp ) && ! empty( $mcp['public'] ) );
	}

	/*
	 * ---------------------------------------------------------------------
	 * 7.1 lifecycle callbacks → Governor.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * `wp_pre_execute_ability` (priority 1).
	 *
	 * @param mixed       $pre     Sentinel or short-circuit value.
	 * @param string      $name    Ability name.
	 * @param mixed       $input   Raw input.
	 * @param \WP_Ability $ability Ability.
	 * @return mixed
	 */
	public static function pre_execute( $pre, $name, $input, $ability = null ) {
		if ( ! self::is_sentinel( $pre ) || ! $ability instanceof \WP_Ability ) {
			return $pre;
		}
		$verdict = self::governor()->pre_execute( (string) $name, $input, $ability );
		return null === $verdict ? $pre : $verdict;
	}

	/**
	 * `wp_pre_execute_ability` (last): another plugin short-circuited after we allowed.
	 *
	 * @param mixed  $pre  Value.
	 * @param string $name Ability name.
	 * @return mixed
	 */
	public static function pre_execute_late( $pre, $name ) {
		if ( ! self::is_sentinel( $pre ) ) {
			self::governor()->short_circuited( (string) $name, $pre );
		}
		return $pre;
	}

	/**
	 * `wp_ability_normalize_input`: a filter returning WP_Error halts execution.
	 *
	 * @param mixed  $input Normalized input or WP_Error.
	 * @param string $name  Ability name.
	 * @return mixed
	 */
	public static function normalize_input( $input, $name ) {
		if ( is_wp_error( $input ) ) {
			self::governor()->failed( (string) $name, $input, 'invalid_input' );
		}
		return $input;
	}

	/**
	 * `wp_ability_validate_input`.
	 *
	 * @param true|\WP_Error $valid Validity.
	 * @param mixed          $input Input.
	 * @param string         $name  Ability name.
	 * @return true|\WP_Error
	 */
	public static function validate_input( $valid, $input, $name ) {
		if ( is_wp_error( $valid ) ) {
			self::governor()->failed( (string) $name, $valid, 'invalid_input' );
		}
		return $valid;
	}

	/**
	 * `wp_ability_permission_result`.
	 *
	 * @param bool|\WP_Error $permission Permission.
	 * @param string         $name       Ability name.
	 * @param mixed          $input      Input.
	 * @param \WP_Ability    $ability    Ability.
	 * @return bool|\WP_Error
	 */
	public static function permission_result( $permission, $name, $input = null, $ability = null ) {
		if ( true !== $permission ) {
			$inside = self::governor()->failed(
				(string) $name,
				is_wp_error( $permission ) ? $permission : new \WP_Error( 'ability_invalid_permissions', __( 'Permission check failed.', 'raqvio-agent-guardrails' ) ),
				'permission_denied'
			);
			// Outside execute(): the REST controller's pre-check. Audit governed callers.
			if ( ! $inside && $ability instanceof \WP_Ability ) {
				self::governor()->core_denied( (string) $name, $input, $ability );
			}
		}
		return $permission;
	}

	/**
	 * `wp_before_execute_ability`.
	 *
	 * @param string      $name    Ability name.
	 * @param mixed       $input   Normalized input.
	 * @param \WP_Ability $ability Ability.
	 */
	public static function before_execute( $name, $input, $ability = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- hook signature.
		self::governor()->before_execute( (string) $name, $input );
	}

	/**
	 * `wp_ability_execute_result` — the only hook that sees callback errors.
	 *
	 * @param mixed  $result Result.
	 * @param string $name   Ability name.
	 * @return mixed
	 */
	public static function execute_result( $result, $name ) {
		if ( is_wp_error( $result ) ) {
			self::governor()->failed( (string) $name, $result, 'error' );
		}
		return $result;
	}

	/**
	 * `wp_ability_validate_output`.
	 *
	 * @param true|\WP_Error $valid Validity.
	 * @param mixed          $output Output.
	 * @param string         $name  Ability name.
	 * @return true|\WP_Error
	 */
	public static function validate_output( $valid, $output, $name ) {
		if ( is_wp_error( $valid ) ) {
			self::governor()->failed( (string) $name, $valid, 'invalid_output' );
		}
		return $valid;
	}

	/**
	 * `wp_after_execute_ability`.
	 *
	 * @param string $name   Ability name.
	 * @param mixed  $input  Input.
	 * @param mixed  $result Result.
	 */
	public static function after_execute( $name, $input, $result ): void {
		self::governor()->after_execute( (string) $name, $result );
	}

	/*
	 * ---------------------------------------------------------------------
	 * 6.9 / 7.0 audit-only callbacks.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Observe-only start.
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $input Input.
	 */
	public static function before_execute_audit_only( $name, $input ): void {
		$ability = self::get_ability( (string) $name );
		if ( $ability ) {
			self::governor()->observe_start( (string) $name, $input, $ability );
		}
	}

	/**
	 * Observe-only end.
	 *
	 * @param string $name   Ability name.
	 * @param mixed  $input  Input.
	 * @param mixed  $result Result.
	 */
	public static function after_execute_audit_only( $name, $input, $result ): void {
		self::governor()->after_execute( (string) $name, $result );
	}

	/**
	 * Whether `$pre` is still core's "continue" sentinel.
	 *
	 * @param mixed $pre Value.
	 */
	private static function is_sentinel( $pre ): bool {
		return $pre instanceof \WP_Filter_Sentinel;
	}
}

<?php
/**
 * Compiled policy cache.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Policy;

use Raqvio\AgentGuardrails\Agents\AgentRepository;
use Raqvio\AgentGuardrails\Risk\AbilityMetaRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Agents, bindings, the matrix and ability overrides compiled into one array, cached in the
 * object cache and a transient. Nothing on the hot path queries the database.
 */
final class PolicyCache {

	public const KEY   = 'raqvio_ag_compiled_policy';
	public const GROUP = 'raqvio-ag';

	public const GENERATION_OPTION = 'raqvio_ag_policy_generation';

	/**
	 * Per-request memo.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $memo = null;

	/**
	 * Compiled policy. Keys: agents (id => row), bindings (app_password uuid => id, user id => id),
	 * internal_agent (id|null), matrix (agent id => ability => mode), ability_meta (ability =>
	 * risk_override/sensitive), extra (extension data such as Pro rules).
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}

		$key    = self::key();
		$cached = wp_cache_get( $key, self::GROUP );
		if ( ! is_array( $cached ) ) {
			$cached = get_transient( $key );
		}
		if ( ! is_array( $cached ) || ! isset( $cached['agents'] ) ) {
			$cached = self::compile();
			set_transient( $key, $cached, DAY_IN_SECONDS );
		}
		wp_cache_set( $key, $cached, self::GROUP, HOUR_IN_SECONDS );

		self::$memo = $cached;
		return $cached;
	}

	/**
	 * Build the compiled structure from the database.
	 *
	 * @return array<string, mixed>
	 */
	public static function compile(): array {
		$compiled = array(
			'agents'         => array(),
			'bindings'       => array(
				'app_password' => array(),
				'user'         => array(),
			),
			'internal_agent' => null,
			'matrix'         => array(),
			'ability_meta'   => AbilityMetaRepository::all_compiled(),
			'extra'          => array(),
		);

		foreach ( AgentRepository::all() as $agent ) {
			$id                        = (int) $agent['id'];
			$compiled['agents'][ $id ] = array(
				'id'           => $id,
				'name'         => (string) $agent['name'],
				'status'       => (string) $agent['status'],
				'default_mode' => (string) $agent['default_mode'],
				'wp_user_id'   => (int) $agent['wp_user_id'],
				'binding_type' => (string) $agent['binding_type'],
			);
			switch ( $agent['binding_type'] ) {
				case 'app_password':
					$compiled['bindings']['app_password'][ (string) $agent['binding_ref'] ] = $id;
					break;
				case 'user':
					$compiled['bindings']['user'][ (int) $agent['wp_user_id'] ] = $id;
					break;
				case 'internal':
					$compiled['internal_agent'] = $id;
					break;
			}
		}

		$compiled['matrix'] = AgentRepository::all_matrices();

		/**
		 * Let extensions (Pro rules) add compiled data.
		 *
		 * @param array<string, mixed> $extra Extra data.
		 */
		$compiled['extra'] = (array) apply_filters( 'raqvio_ag_compile_policy', array() );

		return $compiled;
	}

	/**
	 * Invalidate after any agent / matrix / rule / ability-meta change.
	 */
	public static function invalidate(): void {
		$old = self::key();
		// Bumping the generation makes any compile still in flight elsewhere write to a dead key.
		update_option( self::GENERATION_OPTION, self::generation() + 1, true );
		self::$memo = null;
		wp_cache_delete( $old, self::GROUP );
		delete_transient( $old );
		do_action( 'raqvio_ag_policy_cache_invalidated' );
	}

	/**
	 * Current generation.
	 */
	private static function generation(): int {
		return (int) get_option( self::GENERATION_OPTION, 1 );
	}

	/**
	 * Cache key: generation + whether Pro contributes rules (a free↔Pro switch must never
	 * reuse a compile that lacks, or wrongly contains, Pro rules).
	 */
	private static function key(): string {
		return self::KEY . '_' . self::generation() . ( apply_filters( 'raqvio_ag_has_pro', false ) ? '_p' : '_f' );
	}
}

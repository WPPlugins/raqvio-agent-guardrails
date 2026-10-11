<?php
/**
 * Admin overrides per ability.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Risk;

use Raqvio\AgentGuardrails\Policy\PolicyCache;

defined( 'ABSPATH' ) || exit;

/**
 * `raqvio_ag_ability_meta`: risk override, sensitive flag, notes.
 */
final class AbilityMetaRepository {

	/**
	 * Table.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'raqvio_ag_ability_meta';
	}

	/**
	 * All rows keyed by ability.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', self::table() ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ $row['ability_name'] ] = $row;
		}
		return $out;
	}

	/**
	 * Compact form for the policy cache.
	 *
	 * @return array<string, array{risk_override: string|null, sensitive: bool}>
	 */
	public static function all_compiled(): array {
		$out = array();
		foreach ( self::all() as $name => $row ) {
			$out[ $name ] = array(
				'risk_override' => $row['risk_override'] ? (string) $row['risk_override'] : null,
				'sensitive'     => (bool) $row['is_sensitive'],
			);
		}
		return $out;
	}

	/**
	 * Save overrides for one ability.
	 *
	 * @param string               $name Ability.
	 * @param array<string, mixed> $data risk_override (''|level), sensitive, notes.
	 */
	public static function save( string $name, array $data ): void {
		global $wpdb;
		$current = self::all()[ $name ] ?? array(
			'risk_override' => null,
			'is_sensitive'  => 0,
			'notes'         => '',
		);

		$risk = $data['risk_override'] ?? $current['risk_override'];
		$risk = in_array( $risk, Classifier::LEVELS, true ) ? $risk : null;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->replace(
			self::table(),
			array(
				'ability_name'  => $name,
				'risk_override' => $risk,
				'is_sensitive'  => array_key_exists( 'sensitive', $data ) ? (int) (bool) $data['sensitive'] : (int) $current['is_sensitive'],
				'notes'         => array_key_exists( 'notes', $data ) ? sanitize_textarea_field( (string) $data['notes'] ) : (string) $current['notes'],
			)
		);
		PolicyCache::invalidate();
		Inventory::invalidate();
		do_action( 'raqvio_ag_ability_meta_saved', $name, $data );
	}
}

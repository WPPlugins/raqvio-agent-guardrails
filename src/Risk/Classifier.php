<?php
/**
 * Ability risk classification.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Risk;

use Raqvio\AgentGuardrails\Policy\PolicyCache;

defined( 'ABSPATH' ) || exit;

/**
 * Admin override → curated map → heuristics (name, description, annotations).
 */
final class Classifier {

	public const LEVELS = array( 'read', 'write', 'financial', 'destructive' );

	/**
	 * Curated map (memoized).
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $known = null;

	/**
	 * Risk for an ability, including admin overrides.
	 *
	 * @param \WP_Ability $ability Ability.
	 */
	public static function risk_for( \WP_Ability $ability ): string {
		$name     = $ability->get_name();
		$override = PolicyCache::get()['ability_meta'][ $name ]['risk_override'] ?? null;
		if ( $override && in_array( $override, self::LEVELS, true ) ) {
			return $override;
		}
		return self::classify( $name, $ability->get_description(), (array) $ability->get_meta_item( 'annotations', array() ) )['risk'];
	}

	/**
	 * Whether the ability is marked sensitive (input never logged).
	 *
	 * @param string $name Ability name.
	 */
	public static function is_sensitive( string $name ): bool {
		return ! empty( PolicyCache::get()['ability_meta'][ $name ]['sensitive'] );
	}

	/**
	 * Classify without overrides. Pure apart from the curated map include.
	 *
	 * @param string               $name        Ability name.
	 * @param string               $description Description.
	 * @param array<string, mixed> $annotations Annotations.
	 * @return array{risk: string, source: string}
	 */
	public static function classify( string $name, string $description = '', array $annotations = array() ): array {
		$known = self::known();
		if ( isset( $known[ $name ] ) ) {
			return array(
				'risk'   => $known[ $name ],
				'source' => 'known',
			);
		}

		return array(
			'risk'   => self::heuristic( $name, $description, $annotations ),
			'source' => 'heuristic',
		);
	}

	/**
	 * Heuristic classification.
	 *
	 * @param string               $name        Name.
	 * @param string               $description Description.
	 * @param array<string, mixed> $annotations Annotations.
	 */
	public static function heuristic( string $name, string $description = '', array $annotations = array() ): string {
		$slash = strpos( $name, '/' );
		$slug  = strtolower( false === $slash ? $name : substr( $name, $slash + 1 ) );

		// The name is the strongest signal; the description is only consulted when the name is silent.
		$from_slug = self::words_risk( $slug, $annotations );
		if ( null !== $from_slug ) {
			return $from_slug;
		}
		if ( ! empty( $annotations['destructive'] ) ) {
			return 'destructive';
		}
		if ( ! empty( $annotations['readonly'] ) ) {
			return 'read';
		}
		$from_description = self::words_risk( strtolower( $description ), array() );
		if ( null !== $from_description ) {
			return $from_description;
		}
		// Unknown intent: treat as a write so the default policy denies it for unknown agents.
		return 'write';
	}

	/**
	 * Risk implied by words in a text, or null when no signal.
	 *
	 * @param string               $text        Lowercase text.
	 * @param array<string, mixed> $annotations Annotations (readonly downgrades write words).
	 */
	private static function words_risk( string $text, array $annotations ): ?string {
		$has = static function ( array $words ) use ( $text ): bool {
			$pattern = '/(?<![a-z])(?:' . implode( '|', array_map( static fn( $w ) => preg_quote( $w, '/' ), $words ) ) . ')(?:s|es|d|ed|ing)?(?![a-z])/';
			return 1 === preg_match( $pattern, $text );
		};

		if ( $has( array( 'refund', 'payment', 'charge', 'payout', 'capture', 'withdraw', 'transfer', 'price', 'pricing', 'discount', 'coupon' ) ) ) {
			return 'financial';
		}
		if ( $has( array( 'delete', 'remove', 'destroy', 'purge', 'trash', 'drop', 'wipe', 'uninstall', 'bulk' ) ) ) {
			return 'destructive';
		}
		if ( $has( array( 'update', 'create', 'edit', 'set', 'add', 'insert', 'write', 'publish', 'send', 'upload', 'import', 'assign', 'change', 'cancel', 'save', 'modify' ) ) ) {
			return empty( $annotations['readonly'] ) ? 'write' : 'read';
		}
		if ( $has( array( 'get', 'list', 'query', 'search', 'find', 'read', 'fetch', 'view', 'discover', 'info', 'count', 'check', 'lookup' ) ) ) {
			return 'read';
		}
		return null;
	}

	/**
	 * Curated map.
	 *
	 * @return array<string, string>
	 */
	public static function known(): array {
		if ( null === self::$known ) {
			$map = require __DIR__ . '/known-abilities.php';

			/**
			 * Filter the curated ability → risk map.
			 *
			 * @param array<string, string> $abilities Map.
			 */
			self::$known = (array) apply_filters( 'raqvio_ag_known_abilities', (array) $map['abilities'] );
		}
		return self::$known;
	}
}

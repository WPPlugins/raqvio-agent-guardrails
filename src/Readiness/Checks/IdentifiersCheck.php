<?php
/**
 * GTIN / MPN / brand check.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Readiness\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Product identifiers used by shopping agents and Merchant Center.
 */
final class IdentifiersCheck extends AbstractCheck {

	/**
	 * Common GTIN meta keys used by popular plugins.
	 */
	public const GTIN_META_KEYS = array( '_gtin', 'gtin', '_wpm_gtin_code', 'hwp_product_gtin', '_alg_ean', '_ean', 'ean', '_barcode', '_upc', '_isbn', '_ts_gtin' );

	public const MPN_META_KEYS = array( '_mpn', 'mpn', '_wpm_mpn', '_ts_mpn' );

	public const BRAND_META_KEYS = array( '_brand', 'brand', '_wpm_brand' );

	/** {@inheritDoc} */
	public function id(): string {
		return 'identifiers';
	}

	/** {@inheritDoc} */
	public function weight(): int {
		return 15;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WC_Product $product Product.
	 */
	public function evaluate( \WC_Product $product ): ?array {
		$missing = array();
		$penalty = 0;
		if ( '' === self::gtin( $product ) && '' === self::mpn( $product ) && ! self::variations_have_identifiers( $product ) ) {
			$missing[] = __( 'GTIN or MPN', 'raqvio-agent-guardrails' );
			$penalty  += 10;
		}
		if ( '' === self::brand( $product ) ) {
			$missing[] = __( 'brand', 'raqvio-agent-guardrails' );
			$penalty  += 5;
		}
		if ( ! $missing ) {
			return null;
		}
		/* translators: %s: comma-separated list of missing fields */
		return $this->issue( sprintf( __( 'Missing %s.', 'raqvio-agent-guardrails' ), implode( ', ', $missing ) ), $penalty );
	}

	/**
	 * GTIN: WooCommerce native field (9.2+) first, then common meta keys.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function gtin( \WC_Product $product ): string {
		// WooCommerce's native GTIN/UPC/EAN/ISBN field (9.2+; Raqvio Agent Guardrails requires 10.0).
		$native = trim( (string) $product->get_global_unique_id() );
		if ( '' !== $native ) {
			return $native;
		}
		return self::first_meta( $product, (array) apply_filters( 'raqvio_ag_gtin_meta_keys', self::GTIN_META_KEYS ) );
	}

	/**
	 * Variable products usually carry GTIN/MPN on each variation, not the parent.
	 *
	 * @param \WC_Product $product Product.
	 */
	private static function variations_have_identifiers( \WC_Product $product ): bool {
		if ( ! $product->is_type( 'variable' ) ) {
			return false;
		}
		$children = array_slice( $product->get_children(), 0, 50 );
		if ( ! $children ) {
			return false;
		}
		foreach ( $children as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( ! $child || ( '' === self::gtin( $child ) && '' === self::mpn( $child ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * MPN.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function mpn( \WC_Product $product ): string {
		return self::first_meta( $product, (array) apply_filters( 'raqvio_ag_mpn_meta_keys', self::MPN_META_KEYS ) );
	}

	/**
	 * Brand: WooCommerce Brands taxonomy, `pa_brand` attribute, then meta.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function brand( \WC_Product $product ): string {
		$id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		foreach ( array( 'product_brand', 'pa_brand' ) as $taxonomy ) {
			if ( taxonomy_exists( $taxonomy ) ) {
				$terms = get_the_terms( $id, $taxonomy );
				if ( is_array( $terms ) && $terms ) {
					return (string) $terms[0]->name;
				}
			}
		}
		$attribute = trim( (string) $product->get_attribute( 'brand' ) );
		if ( '' !== $attribute ) {
			return $attribute;
		}
		return self::first_meta( $product, (array) apply_filters( 'raqvio_ag_brand_meta_keys', self::BRAND_META_KEYS ) );
	}

	/**
	 * First non-empty meta value.
	 *
	 * @param \WC_Product $product Product.
	 * @param string[]    $keys    Keys.
	 */
	private static function first_meta( \WC_Product $product, array $keys ): string {
		foreach ( $keys as $key ) {
			$value = $product->get_meta( $key, true );
			if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				return trim( (string) $value );
			}
		}
		return '';
	}
}

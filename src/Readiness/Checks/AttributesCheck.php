<?php
/**
 * Key attributes check.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Readiness\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Missing key attributes for the product's categories.
 *
 * Key attributes per category come from the `raqvio_ag_readiness_key_attributes` filter
 * (category slug => attribute names). Without a mapping, the product needs at least one attribute.
 */
final class AttributesCheck extends AbstractCheck {

	/** {@inheritDoc} */
	public function id(): string {
		return 'attributes';
	}

	/** {@inheritDoc} */
	public function weight(): int {
		return 10;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WC_Product $product Product.
	 */
	public function evaluate( \WC_Product $product ): ?array {
		$attributes = array_map( static fn( $name ) => strtolower( (string) preg_replace( '/^pa_/', '', (string) $name ) ), array_keys( $product->get_attributes() ) );

		/**
		 * Required attributes per product category slug.
		 *
		 * @param array<string, string[]> $map Category slug => attribute names (without pa_).
		 */
		$map      = (array) apply_filters( 'raqvio_ag_readiness_key_attributes', array() );
		$required = array();
		foreach ( wc_get_product_cat_ids( $product->get_id() ) as $term_id ) {
			$term = get_term( $term_id, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) && isset( $map[ $term->slug ] ) ) {
				$required = array_merge( $required, array_map( 'strtolower', (array) $map[ $term->slug ] ) );
			}
		}

		if ( $required ) {
			$missing = array_diff( array_unique( $required ), $attributes );
			/* translators: %s: attribute names */
			return $missing ? $this->issue( sprintf( __( 'Missing key attributes: %s.', 'raqvio-agent-guardrails' ), implode( ', ', $missing ) ) ) : null;
		}

		return $attributes ? null : $this->issue( __( 'No product attributes (e.g. color, size, material).', 'raqvio-agent-guardrails' ), 5 );
	}
}

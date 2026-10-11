<?php
/**
 * Variation distinctness check.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Readiness\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Variations must be distinguishable by their attributes.
 */
final class VariationsCheck extends AbstractCheck {

	/** {@inheritDoc} */
	public function id(): string {
		return 'variations';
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
		if ( ! $product->is_type( 'variable' ) ) {
			return null;
		}
		$seen     = array();
		$problems = 0;
		$children = $product->get_children();
		foreach ( array_slice( $children, 0, 100 ) as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( ! $variation instanceof \WC_Product_Variation ) {
				continue;
			}
			$attrs = array_filter( $variation->get_attributes(), static fn( $v ) => '' !== (string) $v );
			ksort( $attrs );
			$key = wp_json_encode( $attrs );
			if ( ! $attrs || isset( $seen[ $key ] ) ) {
				++$problems;
			}
			$seen[ $key ] = true;
		}
		if ( ! $problems ) {
			return null;
		}
		/* translators: %d: number of variations */
		return $this->issue( sprintf( _n( '%d variation has no distinct attribute values.', '%d variations have no distinct attribute values.', $problems, 'raqvio-agent-guardrails' ), $problems ) );
	}
}

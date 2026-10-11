<?php
/**
 * Price & stock check.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Readiness\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Missing price or stock information.
 */
final class PriceStockCheck extends AbstractCheck {

	/** {@inheritDoc} */
	public function id(): string {
		return 'price_stock';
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
		if ( $product->is_type( array( 'grouped', 'external' ) ) ) {
			return null;
		}
		$missing = array();
		$penalty = 0;
		if ( '' === (string) $product->get_price() ) {
			$missing[] = __( 'price', 'raqvio-agent-guardrails' );
			$penalty  += 7;
		}
		if ( $product->managing_stock() && null === $product->get_stock_quantity() ) {
			$missing[] = __( 'stock quantity', 'raqvio-agent-guardrails' );
			$penalty  += 3;
		}
		if ( ! $missing ) {
			return null;
		}
		/* translators: %s: comma-separated list of missing fields */
		return $this->issue( sprintf( __( 'Missing %s.', 'raqvio-agent-guardrails' ), implode( ', ', $missing ) ), $penalty );
	}
}

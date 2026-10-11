<?php
/**
 * SKU check.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Readiness\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Missing SKU.
 */
final class SkuCheck extends AbstractCheck {

	/** {@inheritDoc} */
	public function id(): string {
		return 'sku';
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
		return '' === trim( (string) $product->get_sku() ) ? $this->issue( __( 'No SKU.', 'raqvio-agent-guardrails' ) ) : null;
	}
}

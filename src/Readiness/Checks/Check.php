<?php
/**
 * Readiness check contract.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Readiness\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * One product-level readiness check. Weights of all checks add up to 100.
 */
interface Check {

	/**
	 * Stable id.
	 */
	public function id(): string;

	/**
	 * Points deducted when the check fails.
	 */
	public function weight(): int;

	/**
	 * Evaluate a product.
	 *
	 * @param \WC_Product $product Product.
	 * @return array{id: string, message: string, penalty: int}|null Issue, or null when fine.
	 */
	public function evaluate( \WC_Product $product ): ?array;
}

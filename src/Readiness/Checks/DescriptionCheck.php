<?php
/**
 * Description check.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Readiness\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Missing or short description.
 */
final class DescriptionCheck extends AbstractCheck {

	public const MIN_CHARS = 150;

	/** {@inheritDoc} */
	public function id(): string {
		return 'description';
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
		$text   = trim( wp_strip_all_tags( $product->get_description() . ' ' . $product->get_short_description() ) );
		$length = mb_strlen( $text );
		if ( 0 === $length ) {
			return $this->issue( __( 'No description.', 'raqvio-agent-guardrails' ) );
		}
		if ( $length < self::MIN_CHARS ) {
			/* translators: %d: characters */
			return $this->issue( sprintf( __( 'Description is short (%d characters).', 'raqvio-agent-guardrails' ), $length ), 8 );
		}
		return null;
	}
}

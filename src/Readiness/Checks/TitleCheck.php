<?php
/**
 * Title quality check.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Readiness\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Title length and quality heuristics.
 */
final class TitleCheck extends AbstractCheck {

	/** {@inheritDoc} */
	public function id(): string {
		return 'title';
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
		$problem = self::problem( (string) $product->get_name() );
		return $problem ? $this->issue( $problem ) : null;
	}

	/**
	 * Describe what's wrong with a title, or null.
	 *
	 * @param string $title Title.
	 */
	public static function problem( string $title ): ?string {
		$title  = trim( $title );
		$length = mb_strlen( $title );
		if ( $length < 10 ) {
			return __( 'Title is too short to describe the product.', 'raqvio-agent-guardrails' );
		}
		if ( $length > 150 ) {
			return __( 'Title is longer than 150 characters.', 'raqvio-agent-guardrails' );
		}
		$letters = preg_replace( '/[^\p{L}]/u', '', $title );
		if ( is_string( $letters ) && mb_strlen( $letters ) >= 8 && mb_strtoupper( $letters ) === $letters ) {
			return __( 'Title is written in all caps.', 'raqvio-agent-guardrails' );
		}
		if ( preg_match( '/[!?*$]{2,}|\b(best|cheap|sale|free shipping)\b.*\b(best|cheap|sale|free shipping)\b/i', $title ) ) {
			return __( 'Title contains promotional noise.', 'raqvio-agent-guardrails' );
		}
		return null;
	}
}

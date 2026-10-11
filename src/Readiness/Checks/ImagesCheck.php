<?php
/**
 * Image check.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Readiness\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Missing images or alt text.
 */
final class ImagesCheck extends AbstractCheck {

	/** {@inheritDoc} */
	public function id(): string {
		return 'images';
	}

	/** {@inheritDoc} */
	public function weight(): int {
		return 20;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WC_Product $product Product.
	 */
	public function evaluate( \WC_Product $product ): ?array {
		$image_id = (int) $product->get_image_id();
		if ( ! $image_id ) {
			return $this->issue( __( 'No product image.', 'raqvio-agent-guardrails' ) );
		}
		$ids     = array_merge( array( $image_id ), array_map( 'intval', $product->get_gallery_image_ids() ) );
		$missing = 0;
		foreach ( $ids as $id ) {
			if ( '' === trim( (string) get_post_meta( $id, '_wp_attachment_image_alt', true ) ) ) {
				++$missing;
			}
		}
		if ( $missing ) {
			/* translators: %d: number of images */
			return $this->issue( sprintf( _n( '%d image has no alt text.', '%d images have no alt text.', $missing, 'raqvio-agent-guardrails' ), $missing ), 5 );
		}
		return null;
	}
}

<?php
/**
 * Base check.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Readiness\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Helper to build issues.
 */
abstract class AbstractCheck implements Check {

	/**
	 * Build an issue.
	 *
	 * @param string   $message Message.
	 * @param int|null $penalty Penalty (defaults to full weight).
	 * @return array{id: string, message: string, penalty: int}
	 */
	protected function issue( string $message, ?int $penalty = null ): array {
		return array(
			'id'      => $this->id(),
			'message' => $message,
			'penalty' => null === $penalty ? $this->weight() : min( $penalty, $this->weight() ),
		);
	}
}

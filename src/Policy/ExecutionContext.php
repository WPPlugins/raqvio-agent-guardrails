<?php
/**
 * Per-invocation governance context.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Policy;

defined( 'ABSPATH' ) || exit;

/**
 * Mutable state for one ability execution, from pre-execute to audit write.
 */
final class ExecutionContext {

	/**
	 * Lifecycle phase: pending (decided, not yet running) → running → done.
	 *
	 * @var string
	 */
	public string $phase = 'pending';

	/**
	 * Final status: success | error | blocked | pending_approval | invalid_input | permission_denied | invalid_output | short_circuited | incomplete.
	 *
	 * @var string
	 */
	public string $status = 'pending';

	/**
	 * Risk level.
	 *
	 * @var string
	 */
	public string $risk = 'write';

	/**
	 * Policy decision.
	 *
	 * @var Decision|null
	 */
	public ?Decision $decision = null;

	/**
	 * Short, non-sensitive result summary.
	 *
	 * @var string
	 */
	public string $result_summary = '';

	/**
	 * Snapshot ids taken for this execution (Pro).
	 *
	 * @var int[]
	 */
	public array $snapshot_ids = array();

	/**
	 * Linked approval.
	 *
	 * @var int|null
	 */
	public ?int $approval_id = null;

	/**
	 * Whether the decision was enforced (false in 6.9/7.0 audit-only mode).
	 *
	 * @var bool
	 */
	public bool $enforced = true;

	/**
	 * Whether the ability is marked sensitive (input never logged).
	 *
	 * @var bool
	 */
	public bool $sensitive = false;

	/**
	 * Audit row id once written.
	 *
	 * @var int|null
	 */
	public ?int $audit_id = null;

	/**
	 * Arbitrary data for extensions (e.g. Pro metrics).
	 *
	 * @var array<string, mixed>
	 */
	public array $extra = array();

	/**
	 * High-resolution start time (ns).
	 *
	 * @var int
	 */
	public int $started_ns;

	/**
	 * Constructor.
	 *
	 * @param string                    $request_id UUID.
	 * @param string                    $ability    Ability name.
	 * @param mixed                     $input      Raw input.
	 * @param string                    $channel    mcp | rest | internal.
	 * @param int                       $user_id    Current WP user id.
	 * @param array<string, mixed>|null $agent      Agent row (null for unknown agents).
	 */
	public function __construct(
		public readonly string $request_id,
		public readonly string $ability,
		public readonly mixed $input,
		public readonly string $channel,
		public readonly int $user_id,
		public readonly ?array $agent
	) {
		$this->started_ns = hrtime( true );
	}

	/**
	 * Agent id or null for unknown agents.
	 */
	public function agent_id(): ?int {
		return isset( $this->agent['id'] ) ? (int) $this->agent['id'] : null;
	}

	/**
	 * Elapsed milliseconds.
	 */
	public function duration_ms(): float {
		return round( ( hrtime( true ) - $this->started_ns ) / 1e6, 2 );
	}
}

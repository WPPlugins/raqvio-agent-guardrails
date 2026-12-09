<?php
/**
 * Enforcement engine: turns lifecycle events into decisions and audit entries.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Policy;

use Raqvio\AgentGuardrails\Agents\AgentResolver;
use Raqvio\AgentGuardrails\Audit\Logger;
use Raqvio\AgentGuardrails\Core\Settings;
use Raqvio\AgentGuardrails\Risk\Classifier;

defined( 'ABSPATH' ) || exit;

/**
 * Receives calls from AbilitiesBridge. Never throws: internal failures fail closed for
 * anything that can change state and open for read abilities, and are always logged.
 */
final class Governor {

	/**
	 * Abilities agents must always be able to call (self-limiting, polling). Read-only.
	 */
	public const EXEMPT = array( 'raqvio-ag/get-approval-status', 'raqvio-ag/get-my-permissions', 'raqvio-ag/get-readiness-summary' );

	/**
	 * The MCP Adapter's wrapper ability: it runs the ability named in its `ability_name` input.
	 */
	public const MCP_EXECUTE = 'mcp-adapter/execute-ability';

	/**
	 * Singleton.
	 *
	 * @var Governor|null
	 */
	private static ?Governor $instance = null;

	/**
	 * Open execution contexts (LIFO — nested executions push on top).
	 *
	 * @var ExecutionContext[]
	 */
	private array $stack = array();

	/**
	 * Set when we short-circuit with our own error, so the late pre-execute watcher ignores it.
	 *
	 * @var bool
	 */
	private bool $just_blocked = false;

	/**
	 * Instance.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Abilities never governed (our own; re-entrancy guard).
	 *
	 * @param string $name Ability name.
	 */
	public static function is_exempt( string $name ): bool {
		// Only Raqvio Agent Guardrails's own read-only informational abilities; raqvio-ag/order-create-refund is governed.
		return in_array( $name, self::EXEMPT, true );
	}

	/**
	 * Whether a call is exempt: an exempt ability, or the MCP Adapter's wrapper running one.
	 *
	 * Without the wrapper case, the kill switch and a paused agent would block the wrapper before the
	 * exempt ability inside it could run, so agents on the MCP Adapter could not check their permissions
	 * or poll approvals. The wrapper runs only the ability it names, and that ability is exempt anyway.
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $input Raw input.
	 */
	public static function is_exempt_call( string $name, $input ): bool {
		if ( self::is_exempt( $name ) ) {
			return true;
		}
		return self::MCP_EXECUTE === $name
			&& is_array( $input )
			&& isset( $input['ability_name'] )
			&& is_string( $input['ability_name'] )
			&& self::is_exempt( $input['ability_name'] );
	}

	/**
	 * Enforcement decision (7.1 `wp_pre_execute_ability`).
	 *
	 * @param string      $name    Ability name.
	 * @param mixed       $input   Raw input.
	 * @param \WP_Ability $ability Ability.
	 * @return \WP_Error|null Null to continue execution.
	 */
	public function pre_execute( string $name, $input, \WP_Ability $ability ): ?\WP_Error {
		if ( self::is_exempt_call( $name, $input ) ) {
			return null;
		}

		$ctx = null;
		try {
			$ctx = $this->create_context( $name, $input, $ability, true );
			if ( null === $ctx ) {
				return null; // Not an agent call (e.g. a human in wp-admin).
			}

			// Emergency controls come first: nothing — not even an approved request — runs past them.
			if ( Settings::kill_switch_active() ) {
				$ctx->decision = Decision::deny( __( 'The Raqvio Agent Guardrails emergency kill switch is on: all AI agent actions are blocked.', 'raqvio-agent-guardrails' ), 'kill_switch' );
				return $this->block( $ctx, 'raqvio_ag_blocked' );
			}
			if ( $ctx->agent && 'active' !== $ctx->agent['status'] ) {
				$ctx->decision = Decision::deny( __( 'This agent is paused.', 'raqvio-agent-guardrails' ), 'agent_paused' );
				return $this->block( $ctx, 'raqvio_ag_denied' );
			}

			/**
			 * Approval re-execution bypass (Pro). Return the approval id to allow once.
			 *
			 * @param int|null $approval_id Null when no valid bypass token.
			 * @param string   $name        Ability.
			 * @param mixed    $input       Raw input.
			 */
			$approval_id = apply_filters( 'raqvio_ag_consume_bypass', null, $name, $input );
			if ( is_int( $approval_id ) && $approval_id > 0 ) {
				$ctx->approval_id = $approval_id;
				$ctx->decision    = Decision::allow( __( 'Executed after human approval.', 'raqvio-agent-guardrails' ), 'approval' );
				$this->stack[]    = $ctx;
				return null;
			}

			// Judge what will actually run: apply schema defaults / normalization filters first.
			$ctx->decision = Engine::evaluate( $ctx, self::normalized( $ability, $input ) );

			if ( Decision::DENY === $ctx->decision->decision ) {
				return $this->block( $ctx, 'raqvio_ag_denied' );
			}

			if ( Decision::APPROVAL === $ctx->decision->decision ) {
				return $this->request_approval( $ctx, $input );
			}

			$this->stack[] = $ctx;
			return null;
		} catch ( \Throwable $e ) {
			return $this->fail_safe( $name, $input, $ability, $e, $ctx );
		}
	}

	/**
	 * Audit-only start (6.9 / 7.0): evaluate and record what *would* happen.
	 *
	 * @param string      $name    Ability name.
	 * @param mixed       $input   Input.
	 * @param \WP_Ability $ability Ability.
	 */
	public function observe_start( string $name, $input, \WP_Ability $ability ): void {
		if ( self::is_exempt_call( $name, $input ) ) {
			return;
		}
		try {
			$ctx = $this->create_context( $name, $input, $ability, false );
			if ( null === $ctx ) {
				return;
			}
			$ctx->decision = Settings::kill_switch_active()
				? Decision::deny( __( 'Kill switch on (not enforced: requires WordPress 7.1).', 'raqvio-agent-guardrails' ), 'kill_switch' )
				: Engine::evaluate( $ctx, $input );
			$ctx->phase    = 'running';
			$this->stack[] = $ctx;
			$this->run_extension( 'raqvio_ag_before_ability_execute', $ctx, $input );
		} catch ( \Throwable $e ) {
			$this->log_internal_error( $e );
		}
	}

	/**
	 * `wp_before_execute_ability`: validation and permission passed.
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $input Normalized input.
	 */
	public function before_execute( string $name, $input ): void {
		$ctx = $this->find( $name, array( 'pending' ) );
		if ( ! $ctx ) {
			return;
		}
		$ctx->phase = 'running';
		$this->run_extension( 'raqvio_ag_before_ability_execute', $ctx, $input );
	}

	/**
	 * Execution finished successfully.
	 *
	 * @param string $name   Ability name.
	 * @param mixed  $result Result.
	 */
	public function after_execute( string $name, $result ): void {
		$ctx = $this->find( $name, array( 'running' ) );
		if ( ! $ctx ) {
			return;
		}
		$ctx->status         = 'success';
		$ctx->result_summary = Logger::summarize( $result );
		$this->run_extension( 'raqvio_ag_after_ability_execute', $ctx, $result );
		$this->finalize( $ctx );
	}

	/**
	 * Something inside execute() failed after we allowed it.
	 *
	 * @param string    $name   Ability name.
	 * @param \WP_Error $error  Error.
	 * @param string    $status Status label.
	 * @return bool Whether an open execution context was found.
	 */
	public function failed( string $name, \WP_Error $error, string $status ): bool {
		$ctx = $this->find( $name, array( 'pending', 'running' ) );
		if ( ! $ctx ) {
			return false;
		}
		$ctx->status         = $status;
		$ctx->result_summary = Logger::summarize( $error );
		$this->run_extension( 'raqvio_ag_after_ability_execute', $ctx, $error );
		$this->finalize( $ctx );
		return true;
	}

	/**
	 * WordPress's own permission check refused a governed caller outside execute()
	 * (the REST run controller checks permissions before calling execute()). Audit it.
	 *
	 * @param string      $name    Ability name.
	 * @param mixed       $input   Input.
	 * @param \WP_Ability $ability Ability.
	 */
	public function core_denied( string $name, $input, \WP_Ability $ability ): void {
		if ( self::is_exempt_call( $name, $input ) ) {
			return;
		}
		try {
			$ctx = $this->create_context( $name, $input, $ability, true );
			if ( null === $ctx ) {
				return;
			}
			$ctx->decision       = Decision::deny( __( 'Refused by the ability’s own WordPress permission check (the user lacks the required capability or object access).', 'raqvio-agent-guardrails' ), 'core_permission' );
			$ctx->status         = 'permission_denied';
			$ctx->result_summary = 'rest_ability_cannot_execute';
			$this->finalize( $ctx, false );
		} catch ( \Throwable $e ) {
			$this->log_internal_error( $e );
		}
	}

	/**
	 * Another plugin short-circuited execution after we allowed.
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $value Returned value.
	 */
	public function short_circuited( string $name, $value ): void {
		if ( $this->just_blocked ) {
			// Our own denial short-circuited the call; it is already logged.
			$this->just_blocked = false;
			return;
		}
		$ctx = $this->find( $name, array( 'pending' ) );
		if ( ! $ctx ) {
			return;
		}
		$ctx->status         = is_wp_error( $value ) ? 'error' : 'short_circuited';
		$ctx->result_summary = Logger::summarize( $value );
		$this->finalize( $ctx );
	}

	/**
	 * On shutdown: record contexts that never completed (fatal, or audit-only errors).
	 */
	public function flush(): void {
		while ( $this->stack ) {
			$ctx = end( $this->stack );
			if ( 'pending' === $ctx->status ) {
				$ctx->status = 'incomplete';
			}
			$this->finalize( $ctx );
		}
	}

	/**
	 * The calling agent's context for an ability (for `get-my-permissions`).
	 *
	 * @param string $name Ability name.
	 * @return array<string, mixed>|null Null if the caller is not governed.
	 */
	public function preview( string $name ): ?array {
		$ability = \Raqvio\AgentGuardrails\Core\AbilitiesBridge::get_ability( $name );
		if ( ! $ability ) {
			return null;
		}
		$identity = AgentResolver::resolve();
		if ( ! $identity['governed'] ) {
			return null;
		}
		$ctx       = new ExecutionContext( '', $name, null, $identity['channel'], $identity['user_id'], $identity['agent'] );
		$ctx->risk = Classifier::risk_for( $ability );
		// Preview mode: conditional rules are reported, never evaluated (no rate-limit side effects).
		$ctx->extra['preview'] = true;

		if ( Settings::kill_switch_active() ) {
			$decision = Decision::deny( __( 'Kill switch on.', 'raqvio-agent-guardrails' ), 'kill_switch' );
		} else {
			$decision = Engine::evaluate( $ctx, null );
		}
		$out = array(
			'decision' => $decision->decision,
			// Rule names are admin-facing; agents only learn that a policy rule applied.
			'reason'   => 'rule' === $decision->source ? __( 'A policy rule applies.', 'raqvio-agent-guardrails' ) : $decision->reason,
			'risk'     => $ctx->risk,
		);
		if ( ! empty( $ctx->extra['conditional'] ) ) {
			$out['conditional'] = array_values( array_unique( (array) $ctx->extra['conditional'] ) );
		}
		return $out;
	}

	/**
	 * Input as the ability will see it (schema defaults + `wp_ability_normalize_input`).
	 *
	 * @param \WP_Ability $ability Ability.
	 * @param mixed       $input   Raw input.
	 * @return mixed
	 */
	private static function normalized( \WP_Ability $ability, $input ) {
		$normalized = $ability->normalize_input( $input );
		return is_wp_error( $normalized ) ? $input : $normalized;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Internals.
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Build a context when the call is governed.
	 *
	 * @param string      $name     Ability name.
	 * @param mixed       $input    Raw input.
	 * @param \WP_Ability $ability  Ability.
	 * @param bool        $enforced Whether decisions are enforced.
	 */
	private function create_context( string $name, $input, \WP_Ability $ability, bool $enforced ): ?ExecutionContext {
		$identity = AgentResolver::resolve();
		if ( ! $identity['governed'] ) {
			return null;
		}
		$ctx            = new ExecutionContext( wp_generate_uuid4(), $name, $input, $identity['channel'], $identity['user_id'], $identity['agent'] );
		$ctx->enforced  = $enforced;
		$ctx->risk      = Classifier::risk_for( $ability );
		$ctx->sensitive = Classifier::is_sensitive( $name );
		return $ctx;
	}

	/**
	 * Deny: log and return the error.
	 *
	 * @param ExecutionContext $ctx  Context.
	 * @param string           $code raqvio_ag_blocked | raqvio_ag_denied.
	 */
	private function block( ExecutionContext $ctx, string $code ): \WP_Error {
		$this->just_blocked = true;
		$ctx->status        = 'blocked';
		$this->finalize( $ctx, false );

		$data = array(
			'status'     => 403,
			'rule_id'    => $ctx->decision?->rule_id,
			'request_id' => $ctx->request_id,
		);

		/**
		 * Filter the error returned to an agent when an execution is denied.
		 *
		 * @param \WP_Error        $error Error.
		 * @param ExecutionContext $ctx   Context.
		 */
		// Prefixed so agents on any transport (MCP passes only the message) know who blocked them.
		$message = sprintf(
			/* translators: %s: reason */
			__( 'Blocked by Raqvio Agent Guardrails: %s', 'raqvio-agent-guardrails' ),
			$ctx->decision ? $ctx->decision->reason : ''
		);
		return apply_filters( 'raqvio_ag_denied_error', new \WP_Error( $code, $message, $data ), $ctx );
	}

	/**
	 * Create an approval request via Pro, or deny when unavailable.
	 *
	 * @param ExecutionContext $ctx   Context.
	 * @param mixed            $input Raw input.
	 */
	private function request_approval( ExecutionContext $ctx, $input ): \WP_Error {
		/**
		 * Whether this call may be queued for approval at all. Return a WP_Error to deny it instead,
		 * e.g. when the caller could not run the ability even if a human approved it.
		 *
		 * @param true|\WP_Error   $allowed True to queue.
		 * @param ExecutionContext $ctx     Context.
		 */
		$allowed = apply_filters( 'raqvio_ag_approval_precheck', true, $ctx );
		if ( is_wp_error( $allowed ) ) {
			$ctx->decision = Decision::deny( $allowed->get_error_message(), 'approval' );
			return $this->block( $ctx, 'raqvio_ag_denied' );
		}

		/**
		 * Create an approval request. Pro returns the new approval id.
		 *
		 * @param int|null         $approval_id Null when approvals are unavailable.
		 * @param ExecutionContext $ctx         Context.
		 * @param mixed            $input       Raw input.
		 */
		$approval_id = apply_filters( 'raqvio_ag_request_approval', null, $ctx, $input );

		if ( ! is_int( $approval_id ) || $approval_id <= 0 ) {
			$ctx->decision = Decision::deny( __( 'This action requires human approval, which could not be requested.', 'raqvio-agent-guardrails' ), 'approval' );
			return $this->block( $ctx, 'raqvio_ag_denied' );
		}

		$ctx->approval_id   = $approval_id;
		$ctx->status        = 'pending_approval';
		$this->just_blocked = true;
		$this->finalize( $ctx, false );

		do_action( 'raqvio_ag_approval_requested', $approval_id, $ctx );

		return new \WP_Error(
			'raqvio_ag_approval_required',
			// The id is in the message too: MCP clients only receive the error message.
			sprintf(
				/* translators: %d: approval id */
				__( 'This action needs human approval. It has been queued as approval_id %d; poll raqvio-ag/get-approval-status with that approval_id.', 'raqvio-agent-guardrails' ),
				$approval_id
			),
			array(
				'status'       => 202,
				'approval_id'  => $approval_id,
				'poll_ability' => 'raqvio-ag/get-approval-status',
				'rule_id'      => $ctx->decision?->rule_id,
			)
		);
	}

	/**
	 * Internal failure: fail open for read, closed otherwise. Always log.
	 *
	 * @param string                $name    Ability.
	 * @param mixed                 $input   Input.
	 * @param \WP_Ability           $ability Ability.
	 * @param \Throwable            $e       Error.
	 * @param ExecutionContext|null $ctx     Partially built context.
	 */
	private function fail_safe( string $name, $input, \WP_Ability $ability, \Throwable $e, ?ExecutionContext $ctx ): ?\WP_Error {
		$this->log_internal_error( $e );

		try {
			$risk = Classifier::risk_for( $ability );
		} catch ( \Throwable $inner ) {
			$risk = 'destructive';
		}
		$fail_open = 'read' === $risk;

		try {
			if ( ! $ctx ) {
				$ctx = new ExecutionContext( wp_generate_uuid4(), $name, $input, 'internal', get_current_user_id(), null );
			}
			$ctx->risk     = $risk;
			$ctx->decision = $fail_open
				? Decision::allow( __( 'Policy engine error: allowed (read-only ability).', 'raqvio-agent-guardrails' ), 'engine_error' )
				: Decision::deny( __( 'Policy engine error: blocked for safety.', 'raqvio-agent-guardrails' ), 'engine_error' );

			if ( $fail_open ) {
				$this->stack[] = $ctx;
				return null;
			}
			$ctx->status = 'blocked';
			$this->finalize( $ctx, false );
		} catch ( \Throwable $inner ) {
			$this->log_internal_error( $inner );
		}

		return $fail_open ? null : new \WP_Error( 'raqvio_ag_engine_error', __( 'Raqvio Agent Guardrails could not evaluate this request and blocked it for safety.', 'raqvio-agent-guardrails' ), array( 'status' => 503 ) );
	}

	/**
	 * Find the innermost open context for an ability in one of the given phases.
	 *
	 * @param string   $name   Ability.
	 * @param string[] $phases Accepted phases.
	 */
	private function find( string $name, array $phases ): ?ExecutionContext {
		for ( $i = count( $this->stack ) - 1; $i >= 0; $i-- ) {
			$ctx = $this->stack[ $i ];
			if ( $ctx->ability === $name && in_array( $ctx->phase, $phases, true ) ) {
				return $ctx;
			}
		}
		return null;
	}

	/**
	 * Write the audit entry and remove the context from the stack.
	 *
	 * @param ExecutionContext $ctx      Context.
	 * @param bool             $on_stack Whether it was pushed.
	 */
	private function finalize( ExecutionContext $ctx, bool $on_stack = true ): void {
		$ctx->phase = 'done';
		if ( $on_stack ) {
			$index = array_search( $ctx, $this->stack, true );
			if ( false !== $index ) {
				array_splice( $this->stack, (int) $index, 1 );
			}
		}
		try {
			$ctx->audit_id = Logger::log( $ctx );
			do_action( 'raqvio_ag_audit_logged', $ctx->audit_id, $ctx );
		} catch ( \Throwable $e ) {
			$this->log_internal_error( $e );
		}
	}

	/**
	 * Run an extension action without letting it break execution.
	 *
	 * @param non-empty-string $hook Hook.
	 * @param ExecutionContext $ctx  Context.
	 * @param mixed            $data Input or result.
	 */
	private function run_extension( string $hook, ExecutionContext $ctx, $data ): void {
		try {
			do_action( $hook, $ctx, $data ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- $hook is one of our raqvio_ag_* hooks.
		} catch ( \Throwable $e ) {
			$this->log_internal_error( $e );
		}
	}

	/**
	 * Record an internal error without leaking details to agents.
	 *
	 * @param \Throwable $e Error.
	 */
	private function log_internal_error( \Throwable $e ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- operational logging of engine faults.
		error_log( sprintf( '[Raqvio Agent Guardrails] %s in %s:%d', $e->getMessage(), $e->getFile(), $e->getLine() ) );
		do_action( 'raqvio_ag_internal_error', $e );
	}
}

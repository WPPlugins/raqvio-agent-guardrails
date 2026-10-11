<?php
/**
 * Action Scheduler job registration.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Core;

use Raqvio\AgentGuardrails\Audit\Pruner;
use Raqvio\AgentGuardrails\Readiness\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * Background jobs: audit pruning (daily) and readiness scan batches.
 * Pro adds approval expiry and feed generation via `raqvio_ag_recurring_jobs`.
 */
final class Jobs {

	public const GROUP = 'raqvio-ag';

	/**
	 * Every recurring job any edition may schedule.
	 */
	private const KNOWN_RECURRING = array( 'raqvio_ag_prune_audit', 'raqvio_ag_expire_approvals', 'raqvio_ag_generate_feed', 'raqvio_ag_seal_audit' );

	/**
	 * Recurring job definitions: hook => interval seconds.
	 *
	 * @return array<string, int>
	 */
	public static function recurring(): array {
		return (array) apply_filters(
			'raqvio_ag_recurring_jobs',
			array(
				Pruner::HOOK => DAY_IN_SECONDS,
			)
		);
	}

	/**
	 * Hook names of recurring jobs.
	 *
	 * @return string[]
	 */
	public static function recurring_hooks(): array {
		return array_unique(
			array_merge(
				array_keys( self::recurring() ),
				array( 'raqvio_ag_expire_approvals', 'raqvio_ag_generate_feed', 'raqvio_ag_generate_feed_single', 'raqvio_ag_generate_feed_batch', 'raqvio_ag_readiness_scan_batch', 'raqvio_ag_fixer_generate', 'raqvio_ag_seal_audit', 'raqvio_ag_send_alert' )
			)
		);
	}

	/**
	 * Register job callbacks and ensure recurring schedules exist.
	 */
	public static function init(): void {
		add_action( Pruner::HOOK, array( Pruner::class, 'run' ) );
		add_action( Scanner::BATCH_HOOK, array( Scanner::class, 'run_batch' ), 10, 1 );

		add_action( 'action_scheduler_init', array( self::class, 'ensure_scheduled' ) );
	}

	/**
	 * Schedule recurring actions if missing. Cheap: only checks once per day via a transient.
	 */
	public static function ensure_scheduled(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		// Keyed by the set of recurring hooks, so enabling Pro (licence change) schedules its jobs at once.
		$signature = md5( implode( ',', array_keys( self::recurring() ) ) );
		if ( get_transient( 'raqvio_ag_jobs_checked' ) === $signature && ! get_option( 'raqvio_ag_needs_schedule' ) ) {
			return;
		}
		// Recurring jobs no longer provided (e.g. Pro licence lapsed): unschedule, or they fail hourly.
		foreach ( array_diff( self::KNOWN_RECURRING, array_keys( self::recurring() ) ) as $orphan ) {
			if ( as_has_scheduled_action( $orphan ) ) {
				as_unschedule_all_actions( $orphan );
			}
		}
		foreach ( self::recurring() as $hook => $interval ) {
			if ( ! as_has_scheduled_action( $hook, array(), self::GROUP ) ) {
				as_schedule_recurring_action( time() + 300, $interval, $hook, array(), self::GROUP, true );
			}
		}
		delete_option( 'raqvio_ag_needs_schedule' );
		set_transient( 'raqvio_ag_jobs_checked', $signature, DAY_IN_SECONDS );
	}

	/**
	 * Whether Action Scheduler is available.
	 */
	public static function available(): bool {
		return function_exists( 'as_enqueue_async_action' );
	}
}

<?php
/**
 * Audit retention.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Audit;

use Raqvio\AgentGuardrails\Core\Jobs;
use Raqvio\AgentGuardrails\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Daily prune in batches. Entries older than the retention set in Settings are deleted.
 */
final class Pruner {

	public const HOOK        = 'raqvio_ag_prune_audit';
	public const BATCH       = 1000;
	public const MAX_BATCHES = 20;

	/**
	 * Retention in days, from the `audit_retention_days` setting.
	 */
	public static function retention_days(): int {
		return max( 1, (int) apply_filters( 'raqvio_ag_audit_retention_days', (int) Settings::get( 'audit_retention_days', Settings::DEFAULT_RETENTION_DAYS ) ) );
	}

	/**
	 * Run one prune pass; reschedules itself if work remains.
	 */
	public static function run(): void {
		global $wpdb;
		$audit     = $wpdb->prefix . 'raqvio_ag_audit';
		$snapshots = $wpdb->prefix . 'raqvio_ag_snapshots';
		$cutoff    = gmdate( 'Y-m-d H:i:s', time() - self::retention_days() * DAY_IN_SECONDS );
		$more      = false;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom tables, prepared values.
		for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
			$deleted = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s ORDER BY id ASC LIMIT %d', $audit, $cutoff, self::BATCH ) );
			if ( $deleted < self::BATCH ) {
				break;
			}
			$more = self::MAX_BATCHES - 1 === $i;
		}

		// Snapshot retention follows audit retention.
		for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
			$deleted = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s ORDER BY id ASC LIMIT %d', $snapshots, $cutoff, self::BATCH ) );
			if ( $deleted < self::BATCH ) {
				break;
			}
			$more = $more || self::MAX_BATCHES - 1 === $i;
		}

		// Rate-limit counters older than two days.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE window_start < %d', $wpdb->prefix . 'raqvio_ag_counters', time() - 2 * DAY_IN_SECONDS ) );
		// phpcs:enable

		do_action( 'raqvio_ag_prune', $cutoff );

		delete_transient( 'raqvio_ag_audit_total' );

		if ( $more && Jobs::available() ) {
			as_enqueue_async_action( self::HOOK, array(), Jobs::GROUP, true );
		}
	}
}

<?php
/**
 * Audit queries for the admin UI.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Audit;

use Raqvio\AgentGuardrails\Policy\PolicyCache;

defined( 'ABSPATH' ) || exit;

/**
 * Read access to `raqvio_ag_audit`.
 */
final class AuditRepository {

	/**
	 * Paged query. Free UI only passes page/per_page; Pro adds filters.
	 *
	 * @param array<string, mixed> $args page, per_page, agent_id, ability, decision, status, channel, from, to.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public static function query( array $args ): array {
		global $wpdb;
		$table = Logger::table();

		$where  = array( '1=1' );
		$params = array();

		if ( isset( $args['agent_id'] ) && '' !== $args['agent_id'] ) {
			if ( 'unknown' === $args['agent_id'] ) {
				$where[] = 'agent_id IS NULL';
			} else {
				$where[]  = 'agent_id = %d';
				$params[] = (int) $args['agent_id'];
			}
		}
		foreach ( array( 'ability', 'decision', 'status', 'channel' ) as $field ) {
			if ( ! empty( $args[ $field ] ) ) {
				$where[]  = "{$field} = %s";
				$params[] = (string) $args[ $field ];
			}
		}
		if ( ! empty( $args['from'] ) ) {
			$where[]  = 'created_at >= %s';
			$params[] = gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $args['from'] ) );
		}
		if ( ! empty( $args['to'] ) ) {
			$where[]  = 'created_at <= %s';
			$params[] = gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) $args['to'] ) );
		}
		if ( ! empty( $args['agents_only'] ) ) {
			// Exclude Raqvio Agent Guardrails's own admin events (config changes, rollbacks).
			$where[]  = 'ability NOT LIKE %s';
			$params[] = Logger::ADMIN_PREFIX . '%';
		}
		if ( ! empty( $args['before_id'] ) ) {
			$where[]  = 'id < %d';
			$params[] = (int) $args['before_id'];
		}
		if ( ! empty( $args['approval_id'] ) ) {
			$where[]  = 'approval_id = %d';
			$params[] = (int) $args['approval_id'];
		}

		$per_page = min( 500, max( 1, (int) ( $args['per_page'] ?? 25 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		$where_sql = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where_sql is built only from fixed fragments with placeholders; every value goes through prepare().
		$total = -1;
		if ( $args['count'] ?? true ) {
			if ( $params ) {
				$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where_sql}", array_merge( array( $table ), $params ) ) );
			} else {
				// Unfiltered COUNT(*) scans the whole table on InnoDB: cache it briefly.
				$total = get_transient( 'raqvio_ag_audit_total' );
				if ( false === $total ) {
					$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
					set_transient( 'raqvio_ag_audit_total', $total, MINUTE_IN_SECONDS );
				}
				$total = (int) $total;
			}
		}

		// created_at DESC, id DESC lets MySQL walk the (x, created_at) indexes instead of filesorting.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE {$where_sql} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
				array_merge( array( $table ), $params, array( $per_page, $offset ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		if ( ! empty( $args['raw'] ) ) {
			return array(
				'items' => (array) $rows,
				'total' => $total,
			);
		}

		$items = array_map( array( self::class, 'to_api' ), (array) $rows );

		/**
		 * Filter a page of audit entries at once (lets extensions batch their lookups).
		 *
		 * @param array<int, array<string, mixed>> $items Entries.
		 */
		$items = (array) apply_filters( 'raqvio_ag_audit_entries', $items );

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * One entry.
	 *
	 * @param int $id Id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Logger::table(), $id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$items = (array) apply_filters( 'raqvio_ag_audit_entries', array( self::to_api( $row ) ) );
		return $items[0];
	}

	/**
	 * Counts by decision over the last N hours.
	 *
	 * @param int $hours Hours.
	 * @return array<string, int>
	 */
	public static function decision_counts( int $hours = 24 ): array {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT decision, COUNT(*) AS c FROM %i WHERE created_at >= %s AND ability NOT LIKE %s GROUP BY decision', Logger::table(), $since, Logger::ADMIN_PREFIX . '%' ), ARRAY_A );
		$out  = array(
			'allow'            => 0,
			'deny'             => 0,
			'require_approval' => 0,
		);
		foreach ( (array) $rows as $row ) {
			$out[ $row['decision'] ] = (int) $row['c'];
		}
		return $out;
	}

	/**
	 * Most recent denied financial/destructive attempt (for a contextual, honest upsell).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function latest_risky_denial(): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE decision = 'deny' AND created_at >= %s AND risk IN ('financial','destructive') ORDER BY created_at DESC LIMIT 1", Logger::table(), gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ), ARRAY_A );
		return is_array( $row ) ? self::to_api( $row ) : null;
	}

	/**
	 * API shape.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	public static function to_api( array $row ): array {
		$agents   = PolicyCache::get()['agents'];
		$agent_id = null !== $row['agent_id'] ? (int) $row['agent_id'] : null;
		$user     = (int) $row['user_id'] ? get_userdata( (int) $row['user_id'] ) : null;

		$entry = array(
			'id'             => (int) $row['id'],
			'request_id'     => (string) $row['request_id'],
			'created_at'     => \Raqvio\AgentGuardrails\Core\Time::iso( (string) $row['created_at'] ),
			'agent_id'       => $agent_id,
			'agent_name'     => null !== $agent_id ? ( $agents[ $agent_id ]['name'] ?? __( '(deleted agent)', 'raqvio-agent-guardrails' ) ) : ( Logger::is_admin_event( (string) $row['ability'] ) ? __( 'Administrator', 'raqvio-agent-guardrails' ) : __( 'Unknown agent', 'raqvio-agent-guardrails' ) ),
			'user_id'        => (int) $row['user_id'],
			'user_login'     => $user ? $user->user_login : '',
			'channel'        => (string) $row['channel'],
			'ability'        => (string) $row['ability'],
			'risk'           => (string) $row['risk'],
			'decision'       => (string) $row['decision'],
			'rule_id'        => null !== $row['rule_id'] ? (int) $row['rule_id'] : null,
			'reason'         => (string) $row['reason'],
			'input'          => null !== $row['input_redacted'] ? json_decode( (string) $row['input_redacted'], true ) : null,
			'result_summary' => (string) $row['result_summary'],
			'status'         => (string) $row['status'],
			'enforced'       => (bool) $row['enforced'],
			'duration_ms'    => (float) $row['duration_ms'],
			'snapshot_id'    => null !== $row['snapshot_id'] ? (int) $row['snapshot_id'] : null,
			'approval_id'    => null !== $row['approval_id'] ? (int) $row['approval_id'] : null,
		);

		return $entry;
	}
}

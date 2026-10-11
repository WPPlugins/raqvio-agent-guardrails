<?php
/**
 * Readiness storage.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Readiness;

defined( 'ABSPATH' ) || exit;

/**
 * `raqvio_ag_readiness` rows and the store summary.
 */
final class ReadinessRepository {

	public const SUMMARY_TRANSIENT = 'raqvio_ag_readiness_summary';
	public const COUNTS_OPTION     = 'raqvio_ag_readiness_issue_counts';

	/**
	 * Table.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'raqvio_ag_readiness';
	}

	/**
	 * Upsert a product score.
	 *
	 * @param int                              $product_id Product.
	 * @param int                              $score      Score.
	 * @param array<int, array<string, mixed>> $issues     Issues.
	 */
	public static function save( int $product_id, int $score, array $issues ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->replace(
			self::table(),
			array(
				'product_id' => $product_id,
				'score'      => $score,
				'issues'     => wp_json_encode( $issues ),
				'scanned_at' => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Remove rows not refreshed since a timestamp.
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function delete_older_than( int $timestamp ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE scanned_at < %s', self::table(), gmdate( 'Y-m-d H:i:s', $timestamp ) ) );
	}

	/**
	 * Recompute per-issue product counts in bounded chunks (end of a scan).
	 */
	public static function recount(): void {
		global $wpdb;
		$counts = array();
		$after  = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, issues FROM %i WHERE product_id > %d ORDER BY product_id ASC LIMIT 1000', self::table(), $after ), ARRAY_A );
			foreach ( $rows as $row ) {
				foreach ( (array) json_decode( (string) $row['issues'], true ) as $issue ) {
					$id = (string) ( $issue['id'] ?? '' );
					if ( '' !== $id ) {
						$counts[ $id ] = ( $counts[ $id ] ?? 0 ) + 1;
					}
				}
				$after = (int) $row['product_id'];
			}
			$fetched = count( $rows );
		} while ( 1000 === $fetched );
		update_option( self::COUNTS_OPTION, $counts, false );
	}

	/**
	 * Re-score one product outside a scan and keep issue counts in step.
	 *
	 * @param int                              $product_id Product.
	 * @param int                              $score      Score.
	 * @param array<int, array<string, mixed>> $issues     Issues.
	 */
	public static function save_and_adjust( int $product_id, int $score, array $issues ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$old    = (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT issues FROM %i WHERE product_id = %d', self::table(), $product_id ) ), true );
		$counts = (array) get_option( self::COUNTS_OPTION, array() );
		foreach ( wp_list_pluck( $old, 'id' ) as $id ) {
			$counts[ $id ] = max( 0, (int) ( $counts[ $id ] ?? 0 ) - 1 );
		}
		foreach ( wp_list_pluck( $issues, 'id' ) as $id ) {
			$counts[ $id ] = (int) ( $counts[ $id ] ?? 0 ) + 1;
		}
		update_option( self::COUNTS_OPTION, array_filter( $counts ), false );
		self::save( $product_id, $score, $issues );
		self::flush_summary();
	}

	/**
	 * Clear the cached summary.
	 */
	public static function flush_summary(): void {
		delete_transient( self::SUMMARY_TRANSIENT );
	}

	/**
	 * Store-wide summary.
	 *
	 * @return array<string, mixed>
	 */
	public static function summary(): array {
		$cached = get_transient( self::SUMMARY_TRANSIENT );
		$state  = Scanner::state();
		if ( is_array( $cached ) ) {
			return array_merge( $cached, array( 'scan' => $state ) );
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$stats = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS products, AVG(score) AS score FROM %i', self::table() ), ARRAY_A );
		$top   = array_filter( (array) get_option( self::COUNTS_OPTION, array() ) );
		arsort( $top );

		$summary = array(
			'products'   => (int) ( $stats['products'] ?? 0 ),
			'score'      => null !== ( $stats['score'] ?? null ) ? (int) round( (float) $stats['score'] ) : null,
			'top_issues' => array_map(
				static fn( $id, $count ) => array(
					'id'    => $id,
					'label' => self::issue_label( $id ),
					'count' => $count,
				),
				array_keys( $top ),
				array_values( $top )
			),
		);
		set_transient( self::SUMMARY_TRANSIENT, $summary, HOUR_IN_SECONDS );

		return array_merge( $summary, array( 'scan' => $state ) );
	}

	/**
	 * Paged product list, worst first.
	 *
	 * @param int    $page     Page.
	 * @param int    $per_page Per page.
	 * @param string $issue    Optional issue id filter.
	 * @return array{items: array<int, array<string, mixed>>, total: int}
	 */
	public static function products( int $page, int $per_page, string $issue = '' ): array {
		global $wpdb;
		$table    = self::table();
		$per_page = min( 100, max( 1, $per_page ) );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		$where    = '1=1';
		$params   = array();
		if ( '' !== $issue ) {
			$where    = 'issues LIKE %s';
			$params[] = '%' . $wpdb->esc_like( '"id":"' . $issue . '"' ) . '%';
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where is a fixed fragment with placeholders; the value goes through prepare().
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", array_merge( array( $table ), $params ) ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY score ASC, product_id ASC LIMIT %d OFFSET %d", array_merge( array( $table ), $params, array( $per_page, $offset ) ) ), ARRAY_A );
		// phpcs:enable

		$items = array();
		foreach ( (array) $rows as $row ) {
			$id      = (int) $row['product_id'];
			$items[] = array(
				'product_id' => $id,
				'name'       => get_the_title( $id ),
				'edit_link'  => get_edit_post_link( $id, 'raw' ),
				'score'      => (int) $row['score'],
				'issues'     => json_decode( (string) $row['issues'], true ),
				'scanned_at' => \Raqvio\AgentGuardrails\Core\Time::iso( (string) $row['scanned_at'] ),
			);
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Label for an issue id.
	 *
	 * @param string $id Issue id.
	 */
	public static function issue_label( string $id ): string {
		$labels = array(
			'description' => __( 'Missing or short description', 'raqvio-agent-guardrails' ),
			'images'      => __( 'Missing images or alt text', 'raqvio-agent-guardrails' ),
			'sku'         => __( 'Missing SKU', 'raqvio-agent-guardrails' ),
			'identifiers' => __( 'Missing GTIN/MPN/brand', 'raqvio-agent-guardrails' ),
			'attributes'  => __( 'Missing key attributes', 'raqvio-agent-guardrails' ),
			'variations'  => __( 'Variations without distinct attributes', 'raqvio-agent-guardrails' ),
			'price_stock' => __( 'Missing price or stock', 'raqvio-agent-guardrails' ),
			'title'       => __( 'Title quality', 'raqvio-agent-guardrails' ),
		);
		return $labels[ $id ] ?? $id;
	}
}

<?php
/**
 * Catalog readiness scanner.
 *
 * @package RaqvioAgentGuardrails
 */

namespace Raqvio\AgentGuardrails\Readiness;

use Raqvio\AgentGuardrails\Core\Jobs;
use Raqvio\AgentGuardrails\Readiness\Checks\AttributesCheck;
use Raqvio\AgentGuardrails\Readiness\Checks\Check;
use Raqvio\AgentGuardrails\Readiness\Checks\DescriptionCheck;
use Raqvio\AgentGuardrails\Readiness\Checks\IdentifiersCheck;
use Raqvio\AgentGuardrails\Readiness\Checks\ImagesCheck;
use Raqvio\AgentGuardrails\Readiness\Checks\PriceStockCheck;
use Raqvio\AgentGuardrails\Readiness\Checks\SkuCheck;
use Raqvio\AgentGuardrails\Readiness\Checks\TitleCheck;
use Raqvio\AgentGuardrails\Readiness\Checks\VariationsCheck;

defined( 'ABSPATH' ) || exit;

/**
 * Scans published products in Action Scheduler batches and stores a 0–100 score per product.
 */
final class Scanner {

	public const BATCH_HOOK   = 'raqvio_ag_readiness_scan_batch';
	public const BATCH_SIZE   = 50;
	public const STATE_OPTION = 'raqvio_ag_readiness_state';

	/**
	 * Registered checks.
	 *
	 * @return Check[]
	 */
	public static function checks(): array {
		$checks = array(
			new DescriptionCheck(),
			new ImagesCheck(),
			new SkuCheck(),
			new IdentifiersCheck(),
			new AttributesCheck(),
			new VariationsCheck(),
			new PriceStockCheck(),
			new TitleCheck(),
		);

		/**
		 * Filter readiness checks. Weights should sum to 100.
		 *
		 * @param Check[] $checks Checks.
		 */
		return array_values( array_filter( (array) apply_filters( 'raqvio_ag_readiness_checks', $checks ), static fn( $c ) => $c instanceof Check ) );
	}

	/**
	 * Current scan state.
	 *
	 * @return array{status: string, run_id: string, started_at: int, finished_at: int, total: int, processed: int, structured_data: array<string, mixed>|null}
	 */
	public static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return array_merge(
			array(
				'status'          => 'idle',
				'run_id'          => '',
				'started_at'      => 0,
				'finished_at'     => 0,
				'total'           => 0,
				'processed'       => 0,
				'structured_data' => null,
			),
			is_array( $state ) ? $state : array()
		);
	}

	/**
	 * Start a full scan.
	 *
	 * @return array<string, mixed>|\WP_Error New state.
	 */
	public static function start() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return new \WP_Error( 'raqvio_ag_no_woocommerce', __( 'WooCommerce is not active.', 'raqvio-agent-guardrails' ), array( 'status' => 400 ) );
		}
		if ( ! Jobs::available() ) {
			return new \WP_Error( 'raqvio_ag_no_scheduler', __( 'Action Scheduler is not available.', 'raqvio-agent-guardrails' ), array( 'status' => 500 ) );
		}

		$counts = (array) wp_count_posts( 'product' );
		$state  = array(
			'status'          => 'running',
			'run_id'          => wp_generate_uuid4(),
			'started_at'      => time(),
			'finished_at'     => 0,
			'total'           => (int) ( $counts['publish'] ?? 0 ),
			'processed'       => 0,
			'structured_data' => null, // Computed by the first background batch (may do a loopback request).
		);
		update_option( self::STATE_OPTION, $state, false );

		as_unschedule_all_actions( self::BATCH_HOOK ); // Any args: cancels batches of a previous run.
		as_enqueue_async_action(
			self::BATCH_HOOK,
			array(
				array(
					'after_id' => 0,
					'run_id'   => $state['run_id'],
				),
			),
			Jobs::GROUP
		);

		return $state;
	}

	/**
	 * Process one batch of products (keyset paging: stable while the catalog changes).
	 *
	 * @param array{after_id: int, run_id: string} $args Args.
	 */
	public static function run_batch( $args ): void {
		$state = self::state();
		if ( 'running' !== $state['status'] || ( $args['run_id'] ?? '' ) !== $state['run_id'] || ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$after_id = (int) ( $args['after_id'] ?? 0 );
		if ( 0 === $after_id && null === $state['structured_data'] ) {
			$state['structured_data'] = self::structured_data_check();
		}

		$ids    = self::next_ids( $after_id, self::BATCH_SIZE );
		$checks = self::checks();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			$result = self::score( $product, $checks );
			ReadinessRepository::save( $id, $result['score'], $result['issues'] );
			++$state['processed'];
		}

		$state['cursor'] = $ids ? (int) end( $ids ) : $after_id;

		if ( count( $ids ) === self::BATCH_SIZE ) {
			update_option( self::STATE_OPTION, $state, false );
			as_enqueue_async_action(
				self::BATCH_HOOK,
				array(
					array(
						'after_id' => (int) end( $ids ),
						'run_id'   => $state['run_id'],
					),
				),
				Jobs::GROUP
			);
			return;
		}

		// Done: forget products not seen in this run (deleted / unpublished), then aggregate.
		ReadinessRepository::delete_older_than( (int) $state['started_at'] );
		ReadinessRepository::recount();
		$state['status']      = 'idle';
		$state['finished_at'] = time();
		update_option( self::STATE_OPTION, $state, false );
		ReadinessRepository::flush_summary();
	}

	/**
	 * Published product IDs after a given ID.
	 *
	 * @param int $after_id Last processed ID.
	 * @param int $limit    Limit.
	 * @return int[]
	 */
	public static function next_ids( int $after_id, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d", $after_id, $limit ) ) );
	}

	/**
	 * Score one product.
	 *
	 * @param \WC_Product $product Product.
	 * @param Check[]     $checks  Checks.
	 * @return array{score: int, issues: array<int, array{id: string, message: string, penalty: int}>}
	 */
	public static function score( \WC_Product $product, array $checks ): array {
		$score  = 100;
		$issues = array();
		foreach ( $checks as $check ) {
			try {
				$issue = $check->evaluate( $product );
			} catch ( \Throwable $e ) {
				$issue = null;
			}
			if ( $issue ) {
				$score   -= $issue['penalty'];
				$issues[] = $issue;
			}
		}
		return array(
			'score'  => max( 0, $score ),
			'issues' => $issues,
		);
	}

	/**
	 * Store-level check: does the single-product page emit JSON-LD `Product` schema?
	 * Renders WooCommerce's structured data for one sample product server-side.
	 *
	 * @return array{status: string, message: string}
	 */
	public static function structured_data_check(): array {
		if ( ! function_exists( 'WC' ) || ! WC()->structured_data instanceof \WC_Structured_Data ) {
			return array(
				'status'  => 'warn',
				'message' => __( 'WooCommerce structured data is not loaded.', 'raqvio-agent-guardrails' ),
			);
		}
		$sd = WC()->structured_data;

		if ( false === has_action( 'wp_footer', array( $sd, 'output_structured_data' ) ) ) {
			return array(
				'status'  => 'warn',
				'message' => __( 'WooCommerce’s JSON-LD output is disabled. Make sure your SEO plugin outputs Product schema on product pages.', 'raqvio-agent-guardrails' ),
			);
		}

		// WooCommerce only emits Product schema for products with offers (a price) or reviews.
		$sample = array_values(
			array_filter(
				(array) wc_get_products(
					array(
						'status' => 'publish',
						'limit'  => 20,
					)
				),
				static fn( $p ) => '' !== (string) $p->get_price()
			)
		);
		if ( ! $sample ) {
			return array(
				'status'  => 'info',
				'message' => __( 'No published products with a price to test.', 'raqvio-agent-guardrails' ),
			);
		}

		// A throwaway instance keeps the page's real structured data untouched.
		$probe       = new \WC_Structured_Data();
		$probe_hooks = array(
			array( 'woocommerce_before_main_content', 'generate_website_data', 30 ),
			array( 'woocommerce_breadcrumb', 'generate_breadcrumblist_data', 10 ),
			array( 'woocommerce_single_product_summary', 'generate_product_data', 60 ),
			array( 'woocommerce_email_order_details', 'generate_order_data', 20 ),
			array( 'woocommerce_email_order_details', 'output_email_structured_data', 30 ),
			array( 'wp_footer', 'output_structured_data', 10 ),
		);
		foreach ( $probe_hooks as list( $hook, $method, $priority ) ) {
			remove_action( $hook, array( $probe, $method ), $priority );
		}

		$probe->generate_product_data( $sample[0] );
		$has_product = self::contains_type( $probe->get_structured_data( array( 'product' ) ), 'Product' );

		// Server-side render of the real product page (loopback to this site, like Site Health does):
		// catches themes / SEO plugins that remove or replace WooCommerce's JSON-LD.
		$rendered = self::rendered_page_has_product_schema( (string) get_permalink( $sample[0]->get_id() ) );
		if ( null !== $rendered ) {
			return $rendered
				? array(
					'status'  => 'pass',
					'message' => __( 'The rendered product page contains JSON-LD Product schema.', 'raqvio-agent-guardrails' ),
				)
				: array(
					'status'  => 'warn',
					'message' => __( 'The rendered product page has no JSON-LD Product schema. Your theme or SEO plugin may be removing it.', 'raqvio-agent-guardrails' ),
				);
		}

		return $has_product
			? array(
				'status'  => 'pass',
				'message' => __( 'WooCommerce generates JSON-LD Product schema (the page itself could not be fetched to confirm).', 'raqvio-agent-guardrails' ),
			)
			: array(
				'status'  => 'warn',
				'message' => __( 'No JSON-LD Product schema was generated for a sample product.', 'raqvio-agent-guardrails' ),
			);
	}

	/**
	 * Fetch a product page from this site and look for Product JSON-LD.
	 *
	 * @param string $url Permalink.
	 * @return bool|null Null when the loopback request is not possible.
	 */
	private static function rendered_page_has_product_schema( string $url ): ?bool {
		if ( '' === $url || ! apply_filters( 'raqvio_ag_readiness_loopback', true ) ) {
			return null;
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 2,
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter.
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$html = (string) wp_remote_retrieve_body( $response );
		if ( ! preg_match_all( '#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $matches ) ) {
			return false;
		}
		foreach ( $matches[1] as $json ) {
			if ( self::contains_type( json_decode( html_entity_decode( trim( $json ) ), true ), 'Product' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether JSON-LD data contains an item of the given @type (handles @graph).
	 *
	 * @param mixed  $data JSON-LD data.
	 * @param string $type Type.
	 */
	private static function contains_type( $data, string $type ): bool {
		if ( ! is_array( $data ) ) {
			return false;
		}
		if ( isset( $data['@type'] ) && in_array( $type, (array) $data['@type'], true ) ) {
			return true;
		}
		foreach ( $data as $value ) {
			if ( is_array( $value ) && self::contains_type( $value, $type ) ) {
				return true;
			}
		}
		return false;
	}
}

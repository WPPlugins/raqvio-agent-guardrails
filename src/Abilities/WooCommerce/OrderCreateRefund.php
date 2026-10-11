<?php
/**
 * Order create refund ability definition.
 *
 * @package RaqvioAgentGuardrails
 */

declare( strict_types=1 );

namespace Raqvio\AgentGuardrails\Abilities\WooCommerce;

use Automattic\WooCommerce\Abilities\AbilityDefinition;

defined( 'ABSPATH' ) || exit;

/**
 * `raqvio-ag/order-create-refund`: refund an order, optionally through its payment gateway.
 *
 * Follows WooCommerce's ability conventions (WooCommerce 10.9+): a static AbilityDefinition
 * class registered through the `woocommerce_ability_definition_classes` filter, the
 * `woocommerce` category, `{entity}` output wrappers, `wc_rest_check_post_permissions()`
 * authorization, and MCP exposure via `meta.mcp`. The `woocommerce/` namespace is reserved
 * for WooCommerce core, so the ability lives in the `raqvio-ag/` namespace.
 *
 * Refunds are financial and irreversible: Raqvio Agent Guardrails governs this ability like any other
 * (classified `financial`; unknown agents are denied by default) and it pairs with the
 * "Approve refunds over X" rule template.
 */
final class OrderCreateRefund implements AbilityDefinition {

	public const NAME = 'raqvio-ag/order-create-refund';

	/**
	 * Decimal amount pattern (same as WooCommerce's price fields, positive only).
	 */
	private const AMOUNT_PATTERN = '^(?:[0-9]+(?:[\.][0-9]+)?|[\.][0-9]+)$';

	/**
	 * Get the ability name.
	 *
	 * @return string
	 */
	public static function get_name(): string {
		return self::NAME;
	}

	/**
	 * Get the ability registration arguments.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_registration_args(): array {
		return array(
			'label'               => __( 'Create order refund', 'raqvio-agent-guardrails' ),
			'description'         => __(
				'Refund an order, in full or in part, optionally per line item. By default the refund is only recorded in WooCommerce; set refund_payment to also return the money through the order\'s payment gateway. Refunds cannot be undone.',
				'raqvio-agent-guardrails'
			),
			'category'            => 'woocommerce',
			'input_schema'        => self::get_input_schema(),
			'output_schema'       => self::get_output_schema(),
			'execute_callback'    => array( __CLASS__, 'execute' ),
			'permission_callback' => array( __CLASS__, 'can_refund_order' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array(
					'public' => true,
					'type'   => 'tool',
				),
				'annotations'  => array(
					'readonly'    => false,
					'idempotent'  => false,
					'destructive' => true,
				),
			),
		);
	}

	/**
	 * Permission: the same checks as the WooCommerce REST refunds endpoint (edit the order,
	 * create refunds).
	 *
	 * @param mixed $input Ability input.
	 */
	public static function can_refund_order( $input = array() ): bool {
		$order_id = is_array( $input ) && ! empty( $input['id'] ) ? (int) $input['id'] : 0;

		return $order_id > 0
			&& wc_rest_check_post_permissions( 'shop_order', 'edit', $order_id )
			&& wc_rest_check_post_permissions( 'shop_order_refund', 'create' );
	}

	/**
	 * Create the refund.
	 *
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function execute( array $input ) {
		$order = wc_get_order( (int) ( $input['id'] ?? 0 ) );
		if ( ! $order instanceof \WC_Order ) {
			return new \WP_Error( 'raqvio_ag_order_not_found', __( 'Order not found.', 'raqvio-agent-guardrails' ), array( 'status' => 404 ) );
		}

		$line_items = self::prepare_line_items( $order, (array) ( $input['line_items'] ?? array() ) );
		if ( is_wp_error( $line_items ) ) {
			return $line_items;
		}

		$decimals = wc_get_price_decimals();
		if ( isset( $input['amount'] ) && '' !== (string) $input['amount'] ) {
			$amount = (float) wc_format_decimal( (string) $input['amount'], $decimals );
		} elseif ( $line_items ) {
			$amount = (float) wc_format_decimal( (string) array_sum( wp_list_pluck( $line_items, 'refund_total' ) ), $decimals );
		} else {
			return new \WP_Error( 'raqvio_ag_refund_amount_required', __( 'Provide an amount, or line_items with refund_total.', 'raqvio-agent-guardrails' ), array( 'status' => 400 ) );
		}

		$remaining = (float) wc_format_decimal( (string) $order->get_remaining_refund_amount(), $decimals );
		if ( $amount <= 0 ) {
			return new \WP_Error( 'raqvio_ag_refund_invalid_amount', __( 'The refund amount must be greater than zero.', 'raqvio-agent-guardrails' ), array( 'status' => 400 ) );
		}
		if ( $amount > $remaining ) {
			return new \WP_Error(
				'raqvio_ag_refund_invalid_amount',
				sprintf(
					/* translators: %s: remaining refundable amount */
					__( 'The refund amount exceeds the remaining refundable amount (%s).', 'raqvio-agent-guardrails' ),
					wc_format_decimal( (string) $remaining, $decimals )
				),
				array( 'status' => 400 )
			);
		}

		$refund_payment = ! empty( $input['refund_payment'] );
		if ( $refund_payment ) {
			$gateway = wc_get_payment_gateway_by_order( $order );
			if ( ! $gateway instanceof \WC_Payment_Gateway || ! $gateway->can_refund_order( $order ) ) {
				return new \WP_Error( 'raqvio_ag_refund_gateway_unsupported', __( 'The order\'s payment gateway does not support automatic refunds. Refund without refund_payment and return the money manually.', 'raqvio-agent-guardrails' ), array( 'status' => 400 ) );
			}
		}

		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => $amount,
				'reason'         => isset( $input['reason'] ) ? sanitize_text_field( (string) $input['reason'] ) : null,
				'line_items'     => $line_items,
				'refund_payment' => $refund_payment,
				'restock_items'  => ! empty( $input['restock_items'] ),
			)
		);

		if ( is_wp_error( $refund ) ) {
			return new \WP_Error( 'raqvio_ag_refund_failed', $refund->get_error_message(), array( 'status' => 400 ) );
		}
		if ( ! $refund instanceof \WC_Order_Refund ) {
			return new \WP_Error( 'raqvio_ag_refund_failed', __( 'The refund could not be created.', 'raqvio-agent-guardrails' ), array( 'status' => 500 ) );
		}

		$order = wc_get_order( $order->get_id() );

		return array(
			'refund' => self::format_refund( $refund, $refund_payment ),
			'order'  => $order instanceof \WC_Order ? self::format_order( $order ) : null,
		);
	}

	/**
	 * Validate line items and map them to wc_create_refund()'s format (keyed by item id).
	 *
	 * @param \WC_Order                        $order Order.
	 * @param array<int, array<string, mixed>> $items Input items.
	 * @return array<int, array{qty: int, refund_total: float}>|\WP_Error
	 */
	private static function prepare_line_items( \WC_Order $order, array $items ) {
		$out = array();
		foreach ( $items as $item ) {
			$item_id    = (int) ( $item['id'] ?? 0 );
			$order_item = $item_id ? $order->get_item( $item_id ) : false;
			if ( ! $order_item instanceof \WC_Order_Item || ! in_array( $order_item->get_type(), array( 'line_item', 'fee', 'shipping' ), true ) ) {
				return new \WP_Error(
					'raqvio_ag_refund_invalid_line_item',
					/* translators: %d: order item id */
					sprintf( __( 'Order item %d does not belong to this order.', 'raqvio-agent-guardrails' ), $item_id ),
					array( 'status' => 400 )
				);
			}
			$qty = max( 0, (int) ( $item['quantity'] ?? 0 ) );
			if ( $qty > 0 && $order_item instanceof \WC_Order_Item_Product ) {
				$refundable = (int) $order_item->get_quantity() + (int) $order->get_qty_refunded_for_item( $item_id );
				if ( $qty > $refundable ) {
					return new \WP_Error(
						'raqvio_ag_refund_invalid_line_item',
						/* translators: 1: order item id, 2: refundable quantity */
						sprintf( __( 'Only %2$d unit(s) of order item %1$d can still be refunded.', 'raqvio-agent-guardrails' ), $item_id, $refundable ),
						array( 'status' => 400 )
					);
				}
			}
			$out[ $item_id ] = array(
				'qty'          => $qty,
				'refund_total' => (float) wc_format_decimal( (string) ( $item['refund_total'] ?? 0 ), wc_get_price_decimals() ),
			);
		}
		return $out;
	}

	/**
	 * Refund for the response.
	 *
	 * @param \WC_Order_Refund $refund         Refund.
	 * @param bool             $refund_payment Whether a gateway refund was requested.
	 * @return array<string, mixed>
	 */
	private static function format_refund( \WC_Order_Refund $refund, bool $refund_payment ): array {
		$lines = array();
		foreach ( $refund->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			$lines[] = array(
				'refunded_item_id' => (int) $item->get_meta( '_refunded_item_id' ),
				'name'             => $item->get_name(),
				'quantity'         => $item instanceof \WC_Order_Item_Product ? abs( (int) $item->get_quantity() ) : 0,
				'total'            => wc_format_decimal( (string) abs( (float) ( is_callable( array( $item, 'get_total' ) ) ? $item->get_total() : 0 ) ), wc_get_price_decimals() ),
			);
		}
		return array(
			'id'               => $refund->get_id(),
			'order_id'         => $refund->get_parent_id(),
			'amount'           => wc_format_decimal( (string) $refund->get_amount(), wc_get_price_decimals() ),
			'reason'           => (string) $refund->get_reason(),
			'refunded_payment' => $refund_payment && $refund->get_refunded_payment(),
			'date_created_gmt' => wc_rest_prepare_date_response( $refund->get_date_created() ),
			'line_items'       => $lines,
		);
	}

	/**
	 * Order summary after the refund.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string, mixed>
	 */
	private static function format_order( \WC_Order $order ): array {
		return array(
			'id'                      => $order->get_id(),
			'status'                  => $order->get_status(),
			'currency'                => $order->get_currency(),
			'total'                   => $order->get_total(),
			'total_refunded'          => wc_format_decimal( (string) $order->get_total_refunded(), wc_get_price_decimals() ),
			'remaining_refund_amount' => wc_format_decimal( (string) $order->get_remaining_refund_amount(), wc_get_price_decimals() ),
		);
	}

	/**
	 * Input schema.
	 *
	 * @return array<string, mixed>
	 */
	private static function get_input_schema(): array {
		$decimal = array(
			'type'    => 'string',
			'pattern' => self::AMOUNT_PATTERN,
		);
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'             => array(
					'type'        => 'integer',
					'description' => __( 'Order ID.', 'raqvio-agent-guardrails' ),
					'minimum'     => 1,
				),
				'amount'         => array_merge(
					$decimal,
					array( 'description' => __( 'Refund amount as a decimal string without currency symbol. Omit to refund the sum of line_items refund_total.', 'raqvio-agent-guardrails' ) )
				),
				'reason'         => array(
					'type'        => 'string',
					'description' => __( 'Reason for the refund, shown in the order notes.', 'raqvio-agent-guardrails' ),
					'maxLength'   => 500,
				),
				'line_items'     => array(
					'type'        => 'array',
					'description' => __( 'Optional per-item refund breakdown.', 'raqvio-agent-guardrails' ),
					'maxItems'    => 100,
					'items'       => array(
						'type'                 => 'object',
						'properties'           => array(
							'id'           => array(
								'type'        => 'integer',
								'description' => __( 'Order item ID (line item, fee or shipping).', 'raqvio-agent-guardrails' ),
								'minimum'     => 1,
							),
							'quantity'     => array(
								'type'        => 'integer',
								'description' => __( 'Quantity to refund (products only).', 'raqvio-agent-guardrails' ),
								'minimum'     => 0,
							),
							'refund_total' => array_merge(
								$decimal,
								array( 'description' => __( 'Amount to refund for this item, excluding tax.', 'raqvio-agent-guardrails' ) )
							),
						),
						'required'             => array( 'id' ),
						'additionalProperties' => false,
					),
				),
				'refund_payment' => array(
					'type'        => 'boolean',
					'description' => __( 'Also refund the money through the order\'s payment gateway. Defaults to false (record the refund in WooCommerce only).', 'raqvio-agent-guardrails' ),
					'default'     => false,
				),
				'restock_items'  => array(
					'type'        => 'boolean',
					'description' => __( 'Return refunded line item quantities to stock. Defaults to false.', 'raqvio-agent-guardrails' ),
					'default'     => false,
				),
			),
			'required'             => array( 'id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * Output schema.
	 *
	 * @return array<string, mixed>
	 */
	private static function get_output_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'refund' => array(
					'type'       => 'object',
					'properties' => array(
						'id'               => array( 'type' => 'integer' ),
						'order_id'         => array( 'type' => 'integer' ),
						'amount'           => array( 'type' => 'string' ),
						'reason'           => array( 'type' => 'string' ),
						'refunded_payment' => array( 'type' => 'boolean' ),
						'date_created_gmt' => array( 'type' => array( 'string', 'null' ) ),
						'line_items'       => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'refunded_item_id' => array( 'type' => 'integer' ),
									'name'             => array( 'type' => 'string' ),
									'quantity'         => array( 'type' => 'integer' ),
									'total'            => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
				'order'  => array(
					'type'       => array( 'object', 'null' ),
					'properties' => array(
						'id'                      => array( 'type' => 'integer' ),
						'status'                  => array( 'type' => 'string' ),
						'currency'                => array( 'type' => 'string' ),
						'total'                   => array( 'type' => 'string' ),
						'total_refunded'          => array( 'type' => 'string' ),
						'remaining_refund_amount' => array( 'type' => 'string' ),
					),
				),
			),
			'additionalProperties' => false,
		);
	}
}

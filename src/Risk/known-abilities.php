<?php
/**
 * Curated risk map for known abilities.
 *
 * Built from the M0 spike (docs/spike-findings.md §2) against WordPress 7.1.2 and
 * WooCommerce 11.1.2. Versioned: bump the key when ability names or semantics change.
 *
 * @package RaqvioAgentGuardrails
 */

defined( 'ABSPATH' ) || exit;

return array(
	'version'   => '2026.09-wc11.1-mcp',
	'abilities' => array(
		// WordPress core (7.1).
		'core/get-site-info'              => 'read',
		'core/get-user-info'              => 'read',
		'core/get-environment-info'       => 'read',

		// WooCommerce 11.1.
		'woocommerce/orders-query'        => 'read',
		'woocommerce/products-query'      => 'read',
		'woocommerce/order-add-note'      => 'write',
		// Setting `refunded` records a full refund; `cancelled` restocks — money moves.
		'woocommerce/order-update-status' => 'financial',
		'woocommerce/product-create'      => 'write',
		'woocommerce/product-update'      => 'write',
		'woocommerce/product-delete'      => 'destructive',

		// WooCommerce MCP endpoint (/wp-json/woocommerce/mcp, removed in WooCommerce 11.3): REST-derived
		// abilities that WooCommerce registers only during MCP requests. `orders-update` can set `refunded` / `cancelled`, like
		// `order-update-status`, so it is financial.
		'woocommerce/products-list'       => 'read',
		'woocommerce/products-get'        => 'read',
		'woocommerce/products-create'     => 'write',
		'woocommerce/products-update'     => 'write',
		'woocommerce/products-delete'     => 'destructive',
		'woocommerce/orders-list'         => 'read',
		'woocommerce/orders-get'          => 'read',
		'woocommerce/orders-create'       => 'write',
		'woocommerce/orders-update'       => 'financial',

		// MCP Adapter meta-abilities. `execute-ability` runs the target ability through
		// WP_Ability::execute(), which is governed on its own — the wrapper itself is read.
		'mcp-adapter/discover-abilities'  => 'read',
		'mcp-adapter/get-ability-info'    => 'read',
		'mcp-adapter/execute-ability'     => 'read',

		// Raqvio Agent Guardrails. Refunds move money and cannot be undone.
		'raqvio-ag/order-create-refund'   => 'financial',
		'raqvio-ag/get-approval-status'   => 'read',
		'raqvio-ag/get-my-permissions'    => 'read',
		'raqvio-ag/get-readiness-summary' => 'read',
	),
);

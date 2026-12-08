<?php
/**
 * Composite Products check, run on a WooCommerce site (staging first):
 *
 *   wp eval-file wp-content/plugins/iyzipay-kolai-for-woocommerce/tests/composite-check.php <productId> [order]
 *
 * Prints what the Kolai feed reports for a composite product (default
 * configuration price, tax, stock, components) next to Composite Products' own
 * catalog prices, so the feed price can be compared with the storefront.
 *
 * With `order`, it also adds the default configuration to a temporary order
 * through the same code path as POST /orders, prints the order lines and total,
 * and deletes the order again. No stock is reduced (the order is never paid).
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( "Run with wp eval-file.\n" );
}

$product_id = isset( $args[0] ) ? (int) $args[0] : 0;
$with_order = isset( $args[1] ) && 'order' === $args[1];
$product    = $product_id ? wc_get_product( $product_id ) : null;

if ( ! $product ) {
	WP_CLI::error( 'Product not found. Usage: wp eval-file composite-check.php <productId> [order]' );
}

WP_CLI::log( sprintf( 'Product %d: %s', $product_id, $product->get_name() ) );
WP_CLI::log( sprintf( 'Type: %s | Composite API available: %s', $product->get_type(), Kolai_Composite::is_composite( $product ) ? 'yes' : 'NO' ) );
if ( ! Kolai_Composite::is_composite( $product ) ) {
	WP_CLI::error( 'Not a Composite Products product (or the plugin is inactive).' );
}

WP_CLI::log( sprintf( 'get_price(): %s | get_base_price(): %s', $product->get_price(), method_exists( $product, 'get_base_price' ) ? $product->get_base_price() : 'n/a' ) );
if ( method_exists( $product, 'get_composite_price_including_tax' ) ) {
	WP_CLI::log(
		sprintf(
			'Composite Products catalog price incl. tax: min %s / max %s',
			$product->get_composite_price_including_tax( 'min' ),
			$product->get_composite_price_including_tax( 'max' )
		)
	);
}

try {
	$lines = Kolai_Composite::resolve_configuration( $product );
} catch ( Exception $e ) {
	WP_CLI::error( 'Default configuration cannot be resolved: ' . $e->getMessage() );
}

$fields = Kolai_Composite::price_fields( $product, $lines );
WP_CLI::log( '' );
WP_CLI::log( 'Kolai feed (default configuration):' );
WP_CLI::log( sprintf( '  price (incl. tax): %.2f | excl. tax: %.2f | tax: %.2f (%.2f%%)', $fields['price'], $fields['price_excl'], $fields['tax_price'], $fields['tax_percentage'] ) );
WP_CLI::log( sprintf( '  inStock: %s', Kolai_Composite::is_in_stock( $product, $lines ) ? 'true' : 'false' ) );

$components = Kolai_Composite::describe_components(
	$product,
	$lines,
	function () {
		return null;
	}
);
foreach ( $components as $component ) {
	WP_CLI::log( sprintf( '  [%s] %s (qty %d%s)', $component['id'], $component['title'], $component['quantity'], $component['optional'] ? ', optional' : '' ) );
	foreach ( $component['options'] as $option ) {
		WP_CLI::log(
			sprintf(
				'      %s %d %s | %.2f | delta %+.2f | %s',
				$option['is_default'] ? '*' : ' ',
				$option['id'],
				$option['name'],
				$option['price'],
				$option['price_delta'],
				$option['in_stock'] ? 'in stock' : 'OUT OF STOCK'
			)
		);
	}
}

if ( ! $with_order ) {
	WP_CLI::success( 'Compare "price (incl. tax)" with the price the product page shows for the default selection.' );
	return;
}

$handler = null;
if ( function_exists( 'WC_CP' ) ) {
	$handler = WC_CP()->order;
}
if ( ! is_object( $handler ) || ! is_callable( array( $handler, 'add_composite_to_order' ) ) ) {
	WP_CLI::error( 'Composite Products order API (add_composite_to_order) not available.' );
}

$order = wc_create_order();
try {
	$result = $handler->add_composite_to_order(
		$product,
		$order,
		1,
		array(
			'configuration' => Kolai_Composite::to_cp_configuration( $lines ),
			'silent'        => true,
		)
	);
	if ( is_wp_error( $result ) || ! $result ) {
		WP_CLI::warning( 'add_composite_to_order failed: ' . ( is_wp_error( $result ) ? $result->get_error_message() : 'unknown error' ) );
	} else {
		$order->calculate_totals();
		WP_CLI::log( '' );
		WP_CLI::log( sprintf( 'Temporary order %d lines:', $order->get_id() ) );
		foreach ( $order->get_items() as $item ) {
			WP_CLI::log( sprintf( '  %s x%d | total %.2f + tax %.2f', $item->get_name(), $item->get_quantity(), $item->get_total(), $item->get_total_tax() ) );
		}
		WP_CLI::log( sprintf( 'Order total: %.2f | Kolai feed price: %.2f', $order->get_total(), $fields['price'] ) );
		if ( abs( (float) $order->get_total() - $fields['price'] ) > 0.01 ) {
			WP_CLI::warning( 'Order total differs from the feed price.' );
		} else {
			WP_CLI::success( 'Order total matches the feed price.' );
		}
	}
} finally {
	$order->delete( true );
	WP_CLI::log( 'Temporary order deleted.' );
}

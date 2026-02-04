<?php
/**
 * Analyze product_type values for test order products
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('WP_CLI') && !defined('ABSPATH')) {
	exit;
}

echo "=== Product Type Analysis for Test Orders ===\n\n";

// Get test orders
$order_ids = range(274701, 274770, 2); // Every other order from our test batch

$product_type_summary = [];
$products_analyzed = [];

foreach ($order_ids as $order_id) {
	$order = wc_get_order($order_id);
	if (!$order) {
		continue;
	}

	foreach ($order->get_items() as $item) {
		$product = $item->get_product();
		if (!$product) {
			continue;
		}

		$sku = $product->get_sku();
		$product_id = $product->get_id();

		// Skip if we've already analyzed this product
		if (in_array($product_id, $products_analyzed, true)) {
			continue;
		}

		$products_analyzed[] = $product_id;

		$product_type = $product->get_meta('product_type', true);

		// Track product types
		if (!isset($product_type_summary[$product_type])) {
			$product_type_summary[$product_type] = 0;
		}
		$product_type_summary[$product_type]++;

		// Check if it's in the BOM whitelist
		$whitelist_types = ['led_module', 'color_mixer', 'special_order'];
		$in_whitelist = in_array($product_type, $whitelist_types, true);

		echo sprintf("Product: %s (ID: %d)\n", $sku, $product_id);
		echo sprintf("  product_type: '%s'\n", $product_type ?: '(empty)');
		echo sprintf("  In BOM whitelist: %s\n\n", $in_whitelist ? 'YES' : 'NO');
	}
}

echo "\n=== Summary ===\n";
echo sprintf("Total unique products analyzed: %d\n\n", count($products_analyzed));

echo "Product Type Distribution:\n";
arsort($product_type_summary);
foreach ($product_type_summary as $type => $count) {
	$type_display = $type !== '' ? $type : '(empty)';
	$in_whitelist = in_array($type, ['led_module', 'color_mixer', 'special_order'], true);
	$whitelist_indicator = $in_whitelist ? '✓' : '✗';
	echo sprintf("  %s %s: %d products\n", $whitelist_indicator, $type_display, $count);
}

echo "\n=== Recommendations ===\n";

// Count how many products are not in whitelist
$not_in_whitelist = 0;
foreach ($product_type_summary as $type => $count) {
	if (!in_array($type, ['led_module', 'color_mixer', 'special_order'], true)) {
		$not_in_whitelist += $count;
	}
}

if ($not_in_whitelist > 0) {
	echo sprintf("⚠️  %d products have product_type values NOT in BOM whitelist\n", $not_in_whitelist);
	echo "\nOptions:\n";
	echo "1. Update product_type meta to match whitelist values\n";
	echo "2. Create BOM templates for these SKUs\n";
	echo "3. Modify BOM whitelist to include these product_type values\n";
} else {
	echo "✓ All products have valid BOM whitelist product_type values\n";
}

exit(0);

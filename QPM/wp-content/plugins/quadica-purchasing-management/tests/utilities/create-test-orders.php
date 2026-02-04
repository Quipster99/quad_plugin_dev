<?php
/**
 * Create 20 test orders with variety of products from order history
 *
 * This script:
 * 1. Scans recent orders to find product variety
 * 2. Creates 20 new test orders with random product combinations
 * 3. Sets orders to 'process' status to trigger BOM generation
 * 4. Outputs order IDs and details for verification
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('WP_CLI') && !defined('ABSPATH')) {
	exit;
}

echo "=== Creating 20 Test Orders with Variety ===\n\n";

// Step 1: Find products with variety from order history
echo "Step 1: Analyzing order history for product variety...\n";

$historical_orders = wc_get_orders([
	'limit' => 200,
	'status' => ['completed', 'processing', 'on-hold'],
	'orderby' => 'date',
	'order' => 'DESC',
]);

$product_pool = [];
$product_types = [];

foreach ($historical_orders as $order) {
	foreach ($order->get_items() as $item) {
		$product_id = $item->get_product_id();
		$product = $item->get_product();

		if (!$product) {
			continue;
		}

		$sku = $product->get_sku();
		if (empty($sku)) {
			continue;
		}

		// Get product type (for variety)
		$product_type = get_post_meta($product_id, '_product_type', true);

		// Add to pool with metadata
		$product_pool[$product_id] = [
			'id' => $product_id,
			'sku' => $sku,
			'name' => $product->get_name(),
			'price' => $product->get_price(),
			'type' => $product_type ?: 'standard',
		];

		// Track product types for variety
		if (!isset($product_types[$product_type])) {
			$product_types[$product_type] = [];
		}
		$product_types[$product_type][] = $product_id;
	}
}

echo sprintf("  Found %d unique products in order history\n", count($product_pool));
echo sprintf("  Product type breakdown:\n");
foreach ($product_types as $type => $ids) {
	echo sprintf("    - %s: %d products\n", $type ?: '(no type)', count($ids));
}
echo "\n";

if (count($product_pool) < 10) {
	echo "ERROR: Not enough product variety in order history (need at least 10 products)\n";
	exit(1);
}

// Step 2: Create 20 test orders with variety
echo "Step 2: Creating 20 test orders...\n\n";

$created_orders = [];
$order_counter = 0;

// Variety patterns:
// - 10 orders with single items (simple cases)
// - 5 orders with 2-3 items (medium complexity)
// - 5 orders with 4-6 items (high complexity)

$patterns = [
	// Single-item orders (10)
	['min' => 1, 'max' => 1, 'count' => 10],
	// Medium orders (5)
	['min' => 2, 'max' => 3, 'count' => 5],
	// Large orders (5)
	['min' => 4, 'max' => 6, 'count' => 5],
];

// Shuffle product pool for randomness
$product_ids = array_keys($product_pool);
shuffle($product_ids);

foreach ($patterns as $pattern) {
	for ($i = 0; $i < $pattern['count']; $i++) {
		$order_counter++;

		// Determine number of items for this order
		$num_items = rand($pattern['min'], $pattern['max']);

		// Select random products (without replacement within this order)
		$selected_products = [];
		$available_ids = $product_ids;
		shuffle($available_ids);

		for ($j = 0; $j < $num_items && count($available_ids) > 0; $j++) {
			$product_id = array_shift($available_ids);
			$product_data = $product_pool[$product_id];

			// Random quantity (1-5 for variety)
			$quantity = rand(1, 5);

			$selected_products[] = [
				'product_id' => $product_id,
				'quantity' => $quantity,
				'data' => $product_data,
			];
		}

		if (empty($selected_products)) {
			echo "  ⚠️ Skipping order {$order_counter} - no products available\n";
			continue;
		}

		// Create the order
		try {
			$order = wc_create_order();

			// Add products to order
			foreach ($selected_products as $item) {
				$order->add_product(
					wc_get_product($item['product_id']),
					$item['quantity']
				);
			}

			// Set order status to 'pending' first (will transition to 'process')
			$order->set_status('pending', 'Test order created via script');

			// Add order note
			$order->add_order_note(sprintf(
				'Test order #%d created with %d item(s) for BOM generation testing',
				$order_counter,
				count($selected_products)
			));

			// Save order
			$order->save();
			$order_id = $order->get_id();

			// Transition to 'process' to trigger BOM generation
			$order->update_status('process', 'Triggering BOM generation');

			// Collect order details
			$order_info = [
				'id' => $order_id,
				'num_items' => count($selected_products),
				'products' => [],
				'total_qty' => 0,
			];

			foreach ($selected_products as $item) {
				$order_info['products'][] = sprintf(
					'%s x%d (%s)',
					$item['data']['sku'],
					$item['quantity'],
					$item['data']['type']
				);
				$order_info['total_qty'] += $item['quantity'];
			}

			$created_orders[] = $order_info;

			echo sprintf(
				"  ✓ Order %d/%d: #%d (%d items, %d total qty)\n",
				$order_counter,
				20,
				$order_id,
				$order_info['num_items'],
				$order_info['total_qty']
			);

			// Show product details
			foreach ($order_info['products'] as $product_detail) {
				echo sprintf("      - %s\n", $product_detail);
			}
			echo "\n";

		} catch (Exception $e) {
			echo sprintf(
				"  ✗ Failed to create order %d: %s\n\n",
				$order_counter,
				$e->getMessage()
			);
		}

		// Small delay to avoid overwhelming the system
		usleep(100000); // 0.1 second
	}
}

// Step 3: Summary
echo "\n=== Summary ===\n";
echo sprintf("Orders created: %d/%d\n", count($created_orders), 20);

if (count($created_orders) > 0) {
	echo "\nOrder IDs:\n";
	foreach ($created_orders as $order) {
		echo sprintf("  - Order #%d (%d items)\n", $order['id'], $order['num_items']);
	}

	// Statistics
	$total_items = array_sum(array_column($created_orders, 'num_items'));
	$total_qty = array_sum(array_column($created_orders, 'total_qty'));

	echo "\nStatistics:\n";
	echo sprintf("  Total line items: %d\n", $total_items);
	echo sprintf("  Total quantity: %d\n", $total_qty);
	echo sprintf("  Average items per order: %.1f\n", $total_items / count($created_orders));
	echo sprintf("  Average quantity per order: %.1f\n", $total_qty / count($created_orders));

	// Product type distribution
	$type_counts = [];
	foreach ($created_orders as $order) {
		foreach ($order['products'] as $product_detail) {
			// Extract type from product detail string
			if (preg_match('/\(([^)]+)\)$/', $product_detail, $matches)) {
				$type = $matches[1];
				if (!isset($type_counts[$type])) {
					$type_counts[$type] = 0;
				}
				$type_counts[$type]++;
			}
		}
	}

	echo "\nProduct type distribution:\n";
	foreach ($type_counts as $type => $count) {
		echo sprintf("  - %s: %d items\n", $type, $count);
	}

	echo "\n✓ Test orders created successfully!\n";
	echo "\nNext steps:\n";
	echo "1. Check BOM generation for these orders\n";
	echo "2. Verify placeholder BOMs created where templates don't exist\n";
	echo "3. Check Required SKU backlog updates\n";
	echo "4. Test vendor comparison modal with generated candidates\n";

} else {
	echo "\n⚠️ No orders were created. Check error messages above.\n";
	exit(1);
}

exit(0);

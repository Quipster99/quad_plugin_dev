<?php
/**
 * Complete Order BOMs by extracting LED components from product pages
 *
 * This script:
 * 1. Finds all test order products that need BOMs
 * 2. Extracts LED component information from product custom fields
 * 3. Creates or updates BOMs with the correct LED components
 * 4. Marks BOMs as complete (is_incomplete = false)
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('WP_CLI') && !defined('ABSPATH')) {
	exit;
}

echo "=== Complete Order BOMs with LED Components ===\n\n";

// Step 1: Get all test orders
echo "Step 1: Finding test orders...\n";

$test_order_ids = range(274701, 274770, 2); // Our test orders
$orders_with_bom_products = [];

foreach ($test_order_ids as $order_id) {
	$order = wc_get_order($order_id);
	if (!$order || $order->get_status() !== 'process') {
		continue;
	}

	foreach ($order->get_items() as $item_id => $item) {
		$product = $item->get_product();
		if (!$product) {
			continue;
		}

		$product_type = $product->get_meta('product_type', true);

		// Only process BOM-eligible products
		if (in_array($product_type, ['led_module', 'color_mixer', 'special_order'], true)) {
			$orders_with_bom_products[] = [
				'order_id' => $order_id,
				'item_id' => $item_id,
				'product_id' => $product->get_id(),
				'sku' => $product->get_sku(),
				'product_type' => $product_type,
				'quantity' => $item->get_quantity(),
			];
		}
	}
}

echo sprintf("Found %d order items needing BOMs\n\n", count($orders_with_bom_products));

// Step 2: Extract LED component information from products
echo "Step 2: Extracting LED component data from products...\n\n";

$bom_data = [];

foreach ($orders_with_bom_products as $order_item) {
	$product_id = $order_item['product_id'];
	$sku = $order_item['sku'];

	// Get the LED component from product meta
	// The LED SKU is stored in 'led_used' meta field
	$led_component = get_post_meta($product_id, 'led_used', true);

	// Also get quantity of LEDs (usually 1, but check qty_leds field)
	$led_quantity = get_post_meta($product_id, 'qty_leds', true);
	if (empty($led_quantity) || !is_numeric($led_quantity)) {
		$led_quantity = 1; // Default to 1 LED per module
	} else {
		$led_quantity = (int) $led_quantity;
	}

	// Also check ACF fields if meta not found
	if (function_exists('get_field') && empty($led_component)) {
		$led_component = get_field('led_used', $product_id);

		if (empty($led_component)) {
			$led_component = get_field('led', $product_id);
		}
	}

	$components = [];

	if (!empty($led_component)) {
		// LED component found
		$led_sku = is_array($led_component) && isset($led_component['sku']) ? $led_component['sku'] : (string) $led_component;

		$components[] = [
			'sku' => $led_sku,
			'quantity' => $led_quantity,
			'type' => 'LED',
		];

		echo sprintf("  ✓ %s: Found LED: %s (qty: %d)\n",
			$sku,
			$led_sku,
			$led_quantity
		);
	} else {
		echo sprintf("  ⚠ %s: No LED component found, will create placeholder\n", $sku);
	}

	$bom_data[$order_item['order_id']][$order_item['item_id']] = [
		'sku' => $sku,
		'product_id' => $product_id,
		'product_type' => $order_item['product_type'],
		'quantity' => $order_item['quantity'],
		'components' => $components,
	];
}

echo "\n";

// Step 3: Create or update BOMs
echo "Step 3: Creating/updating BOMs...\n\n";

$created_count = 0;
$updated_count = 0;
$error_count = 0;

foreach ($bom_data as $order_id => $items) {
	$order = wc_get_order($order_id);
	if (!$order) {
		continue;
	}

	foreach ($items as $item_id => $bom_info) {
		try {
			// Check if BOM already exists
			$existing_boms = get_posts([
				'post_type' => 'quad_bom',
				'posts_per_page' => 1,
				'meta_query' => [
					'relation' => 'AND',
					[
						'key' => '_qpm_order_id',
						'value' => $order_id,
					],
					[
						'key' => '_qpm_item_id',
						'value' => $item_id,
					],
				],
			]);

			$bom_id = null;
			$is_new = false;

			if (!empty($existing_boms)) {
				// Update existing BOM
				$bom_id = $existing_boms[0]->ID;
			} else {
				// Create new BOM
				$bom_id = wp_insert_post([
					'post_type' => 'quad_bom',
					'post_status' => 'publish',
					'post_title' => sprintf('BOM for %s (Order #%d)', $bom_info['sku'], $order_id),
				]);

				if (is_wp_error($bom_id)) {
					throw new Exception($bom_id->get_error_message());
				}

				$is_new = true;
			}

			// Set BOM meta fields
			update_post_meta($bom_id, '_qpm_order_id', $order_id);
			update_post_meta($bom_id, '_qpm_item_id', $item_id);

			// Set ACF fields if function exists
			if (function_exists('update_field')) {
				// Basic fields
				update_field('product_sku', $bom_info['sku'], $bom_id);
				update_field('order_quantity', $bom_info['quantity'], $bom_id);

				// Set is_incomplete based on whether we have components
				$has_components = !empty($bom_info['components']);
				update_field('is_incomplete', !$has_components, $bom_id);

				// Set components if we have them
				if ($has_components) {
					// Format components for ACF repeater field
					$acf_components = [];
					foreach ($bom_info['components'] as $component) {
						$acf_components[] = [
							'component_sku' => $component['sku'],
							'quantity' => $component['quantity'],
						];
					}
					update_field('components', $acf_components, $bom_id);

					echo sprintf("  ✓ %s: %s #%d with %d component(s)\n",
						$is_new ? 'Created' : 'Updated',
						$bom_info['sku'],
						$bom_id,
						count($bom_info['components'])
					);

					if ($is_new) {
						$created_count++;
					} else {
						$updated_count++;
					}
				} else {
					// Create placeholder BOM
					update_field('components', [], $bom_id);

					echo sprintf("  ⚠ %s: %s #%d as placeholder (no components)\n",
						$is_new ? 'Created' : 'Updated',
						$bom_info['sku'],
						$bom_id
					);

					if ($is_new) {
						$created_count++;
					} else {
						$updated_count++;
					}
				}
			} else {
				echo sprintf("  ✗ ACF not available, cannot set fields for BOM #%d\n", $bom_id);
				$error_count++;
			}

		} catch (Exception $e) {
			echo sprintf("  ✗ Error processing %s: %s\n", $bom_info['sku'], $e->getMessage());
			$error_count++;
		}
	}

	echo "\n";
}

// Step 4: Summary
echo "=== Summary ===\n";
echo sprintf("BOMs created: %d\n", $created_count);
echo sprintf("BOMs updated: %d\n", $updated_count);
echo sprintf("Errors: %d\n", $error_count);

if ($created_count > 0 || $updated_count > 0) {
	echo "\n✓ BOMs have been created/updated!\n";
	echo "\nNext steps:\n";
	echo "1. Review BOMs in WordPress admin (BOM Templates menu)\n";
	echo "2. Manually complete any placeholder BOMs without LED data\n";
	echo "3. Check Required SKU backlog for component demand\n";
	echo "4. Generate PO candidates from Required SKUs\n";
	echo "5. Test vendor comparison modal\n";
}

exit(0);

<?php
/**
 * Sync BOM Components to Required SKU Backlog
 *
 * This script manually triggers Required SKU aggregation for existing BOMs
 * by firing the quadica_bom_modified action for each complete BOM.
 *
 * Use this when BOMs were created but didn't automatically update Required SKUs.
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('WP_CLI') && !defined('ABSPATH')) {
	exit;
}

echo "=== Sync BOMs to Required SKU Backlog ===\n\n";

// Step 1: Get all completed BOMs from test orders
echo "Step 1: Finding completed BOMs to sync...\n";

$test_order_ids = range(274701, 274770, 2); // Our test orders
$boms_to_sync = [];

foreach ($test_order_ids as $order_id) {
	$order = wc_get_order($order_id);
	if (!$order) {
		continue;
	}

	$boms = get_posts([
		'post_type' => 'quad_bom',
		'posts_per_page' => -1,
		'meta_query' => [
			[
				'key' => '_qpm_order_id',
				'value' => $order_id,
			],
		],
	]);

	foreach ($boms as $bom) {
		// Only sync complete BOMs with components
		$is_incomplete = get_field('is_incomplete', $bom->ID);
		$components = get_field('components', $bom->ID);

		if ($is_incomplete || empty($components)) {
			continue;
		}

		$boms_to_sync[] = [
			'bom_id' => $bom->ID,
			'order_id' => $order_id,
			'order' => $order,
			'components' => $components,
			'product_sku' => get_field('product_sku', $bom->ID),
			'order_quantity' => get_field('order_quantity', $bom->ID),
		];
	}
}

echo sprintf("Found %d complete BOMs to sync\n\n", count($boms_to_sync));

if (empty($boms_to_sync)) {
	echo "No BOMs to sync. Exiting.\n";
	exit(0);
}

// Step 2: Fire quadica_bom_modified action for each BOM
echo "Step 2: Triggering Required SKU aggregation...\n";

$synced_count = 0;
$error_count = 0;

foreach ($boms_to_sync as $bom_data) {
	try {
		$order = $bom_data['order'];
		$item_id = get_post_meta($bom_data['bom_id'], '_qpm_item_id', true);

		if (empty($item_id)) {
			echo sprintf("  ⚠ BOM #%d: No order item ID found\n", $bom_data['bom_id']);
			$error_count++;
			continue;
		}

		// Build BOM record structure for StockMonitor
		$normalized_components = [];
		foreach ($bom_data['components'] as $component) {
			$normalized_components[] = [
				'sku' => $component['component_sku'],
				'quantity' => (int) $component['quantity'],
			];
		}

		$bom_record = [
			'order_id' => $bom_data['order_id'],
			'order_item_id' => (int) $item_id,
			'sku' => $bom_data['product_sku'],
			'quantity' => (int) $bom_data['order_quantity'],
			'placeholder' => false,
			'warnings' => [],
			'components' => $normalized_components,
			'is_module' => true, // Mark as module so components are tracked
		];

		// Fire the action that StockMonitor listens to
		do_action('quadica_bom_modified', [$bom_record], $order);

		echo sprintf("  ✓ Synced BOM #%d: %s (order #%d, %d component(s))\n",
			$bom_data['bom_id'],
			$bom_data['product_sku'],
			$bom_data['order_id'],
			count($normalized_components)
		);

		$synced_count++;

	} catch (Exception $e) {
		echo sprintf("  ✗ Error syncing BOM #%d: %s\n", $bom_data['bom_id'], $e->getMessage());
		$error_count++;
	}
}

echo "\n";

// Step 3: Verify Required SKUs were created
echo "Step 3: Verifying Required SKU records...\n";

// Wait a moment for WordPress hooks to complete
sleep(2);

$required_skus = get_posts([
	'post_type' => 'quad_required_sku',
	'posts_per_page' => -1,
	'post_status' => 'publish',
	'meta_query' => [
		[
			'key' => 'sku',
			'compare' => 'EXISTS',
		],
	],
]);

echo sprintf("Total Required SKU records in system: %d\n\n", count($required_skus));

// Group by SKU
$sku_totals = [];
foreach ($required_skus as $req_sku) {
	$sku = get_field('sku', $req_sku->ID);
	$quantity = (int) get_field('quantity', $req_sku->ID);

	if (empty($sku)) {
		continue;
	}

	if (!isset($sku_totals[$sku])) {
		$sku_totals[$sku] = 0;
	}

	$sku_totals[$sku] += $quantity;
}

echo "Required SKUs by component:\n";
ksort($sku_totals);
foreach ($sku_totals as $sku => $total) {
	echo sprintf("  %s: %d units\n", $sku, $total);
}

echo "\n";

// Step 4: Summary
echo "=== Summary ===\n";
echo sprintf("BOMs synced: %d\n", $synced_count);
echo sprintf("Errors: %d\n", $error_count);
echo sprintf("Unique component SKUs tracked: %d\n", count($sku_totals));

if ($synced_count > 0) {
	echo "\n✓ BOM components have been synced to Required SKU backlog!\n";
	echo "\nNext Steps:\n";
	echo "1. Generate PO candidates from Required SKUs\n";
	echo "2. Test vendor comparison modal with real candidates\n";
	echo "3. Verify new scoring algorithm in action\n";
}

exit(0);

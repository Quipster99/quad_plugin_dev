<?php
/**
 * Manually trigger BOM generation for test orders
 *
 * This script diagnoses and fixes BOM generation issues for test orders.
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('WP_CLI') && !defined('ABSPATH')) {
	exit;
}

echo "=== BOM Generation Diagnostic and Trigger ===\n\n";

// Step 1: Check hook registration
echo "Step 1: Checking hook registration...\n";

global $wp_filter;
$hook_name = 'woocommerce_order_status_changed';

if (isset($wp_filter[$hook_name])) {
	echo "✓ Hook '$hook_name' is registered\n";
	echo "  Callbacks:\n";
	foreach ($wp_filter[$hook_name]->callbacks as $priority => $callbacks) {
		foreach ($callbacks as $callback) {
			if (is_array($callback['function']) && is_object($callback['function'][0])) {
				$class = get_class($callback['function'][0]);
				$method = $callback['function'][1];
				echo sprintf("    Priority %d: %s::%s\n", $priority, $class, $method);
			}
		}
	}
} else {
	echo "✗ Hook '$hook_name' has no callbacks registered\n";
}

echo "\n";

// Step 2: Check if OrderAutomation is instantiated
echo "Step 2: Checking OrderAutomation initialization...\n";

$order_automation_class = 'QuadicaPurchasingManagement\\Modules\\BOM\\Automation\\OrderAutomation';
$bom_generator_class = 'QuadicaPurchasingManagement\\Modules\\BOM\\Services\\BOMGenerator';
$bom_repository_class = 'QuadicaPurchasingManagement\\Modules\\BOM\\Services\\BOMRepository';

if (!class_exists($order_automation_class)) {
	echo "✗ OrderAutomation class not found\n";
	exit(1);
}

if (!class_exists($bom_generator_class)) {
	echo "✗ BOMGenerator class not found\n";
	exit(1);
}

if (!class_exists($bom_repository_class)) {
	echo "✗ BOMRepository class not found\n";
	exit(1);
}

echo "✓ Required classes exist\n\n";

// Step 3: Get test orders that need BOMs
echo "Step 3: Finding test orders without BOMs...\n";

$test_order_ids = range(274701, 274770, 2); // Odd numbers from our test creation
$orders_to_process = [];

foreach ($test_order_ids as $order_id) {
	$order = wc_get_order($order_id);
	if (!$order) {
		continue;
	}

	if ($order->get_status() !== 'process') {
		continue;
	}

	// Check if BOMs already exist
	$existing_boms = get_posts([
		'post_type' => 'quad_bom',
		'posts_per_page' => -1,
		'meta_query' => [
			[
				'key' => '_qpm_order_id',
				'value' => $order_id,
			],
		],
	]);

	if (empty($existing_boms)) {
		$orders_to_process[] = $order_id;
	}
}

echo sprintf("Found %d orders needing BOM generation\n", count($orders_to_process));

if (empty($orders_to_process)) {
	echo "No orders need processing.\n";
	exit(0);
}

echo "\n";

// Step 4: Manually trigger BOM generation
echo "Step 4: Triggering BOM generation...\n\n";

try {
	$bom_generator = new QuadicaPurchasingManagement\Modules\BOM\Services\BOMGenerator();
	$bom_repository = new QuadicaPurchasingManagement\Modules\BOM\Services\BOMRepository();
	$order_automation = new QuadicaPurchasingManagement\Modules\BOM\Automation\OrderAutomation(
		$bom_generator,
		$bom_repository
	);

	$success_count = 0;
	$error_count = 0;

	foreach ($orders_to_process as $order_id) {
		$order = wc_get_order($order_id);

		echo sprintf("Processing Order #%d...\n", $order_id);

		try {
			// Call the handler directly
			$order_automation->handle_order_status_changed($order_id, 'pending', 'process', $order);

			// Check if BOMs were created
			$created_boms = get_posts([
				'post_type' => 'quad_bom',
				'posts_per_page' => -1,
				'meta_query' => [
					[
						'key' => '_qpm_order_id',
						'value' => $order_id,
					],
				],
			]);

			if (!empty($created_boms)) {
				echo sprintf("  ✓ Created %d BOM(s)\n", count($created_boms));
				foreach ($created_boms as $bom) {
					$product_sku = get_field('product_sku', $bom->ID);
					$is_incomplete = get_field('is_incomplete', $bom->ID);
					echo sprintf("    - BOM #%d for SKU %s (%s)\n",
						$bom->ID,
						$product_sku,
						$is_incomplete ? 'incomplete' : 'complete'
					);
				}
				$success_count++;
			} else {
				echo "  ✗ No BOMs created\n";
				$error_count++;
			}

		} catch (Exception $e) {
			echo sprintf("  ✗ Error: %s\n", $e->getMessage());
			$error_count++;
		}

		echo "\n";
	}

	// Summary
	echo "=== Summary ===\n";
	echo sprintf("Orders processed: %d\n", count($orders_to_process));
	echo sprintf("Successful: %d\n", $success_count);
	echo sprintf("Errors: %d\n", $error_count);

	if ($success_count > 0) {
		echo "\n✓ BOM generation triggered successfully!\n";
		echo "\nNext: Check BOM Templates menu to see created BOMs\n";
	}

} catch (Exception $e) {
	echo "FATAL ERROR: " . $e->getMessage() . "\n";
	exit(1);
}

exit(0);

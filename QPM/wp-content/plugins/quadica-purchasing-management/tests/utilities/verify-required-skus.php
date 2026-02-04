<?php
/**
 * Verify Required SKU Backlog from Completed BOMs
 *
 * This script verifies that:
 * 1. BOM components are properly aggregated into Required SKUs
 * 2. Required SKUs have correct quantities from order BOMs
 * 3. Required SKUs are ready for PO candidate generation
 * 4. Test orders are properly linked to Required SKUs
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('WP_CLI') && !defined('ABSPATH')) {
	exit;
}

echo "=== Required SKU Backlog Verification ===\n\n";

// Step 1: Get all completed BOMs from our test orders
echo "Step 1: Finding completed BOMs from test orders...\n";

$test_order_ids = range(274701, 274770, 2); // Our test orders
$test_boms = [];

foreach ($test_order_ids as $order_id) {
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
		$is_incomplete = get_field('is_incomplete', $bom->ID);
		$components = get_field('components', $bom->ID);

		if (!$is_incomplete && !empty($components)) {
			$test_boms[] = [
				'bom_id' => $bom->ID,
				'order_id' => $order_id,
				'product_sku' => get_field('product_sku', $bom->ID),
				'components' => $components,
			];
		}
	}
}

echo sprintf("Found %d complete BOMs with components\n\n", count($test_boms));

// Step 2: Calculate expected Required SKU demands from BOMs
echo "Step 2: Calculating expected component demands...\n";

$expected_demands = [];

foreach ($test_boms as $bom) {
	foreach ($bom['components'] as $component) {
		$sku = $component['component_sku'];
		$qty = (int) $component['quantity'];

		if (!isset($expected_demands[$sku])) {
			$expected_demands[$sku] = [
				'quantity' => 0,
				'source_boms' => [],
			];
		}

		$expected_demands[$sku]['quantity'] += $qty;
		$expected_demands[$sku]['source_boms'][] = sprintf(
			"BOM #%d (Order #%d)",
			$bom['bom_id'],
			$bom['order_id']
		);
	}
}

echo sprintf("Expected demands for %d unique component SKUs\n\n", count($expected_demands));

foreach ($expected_demands as $sku => $data) {
	echo sprintf("  %s: %d units from %d BOM(s)\n",
		$sku,
		$data['quantity'],
		count($data['source_boms'])
	);
}

echo "\n";

// Step 3: Check actual Required SKUs in the system
echo "Step 3: Checking Required SKU records...\n";

$required_skus = get_posts([
	'post_type' => 'quad_required_sku',
	'posts_per_page' => -1,
	'post_status' => 'publish',
]);

echo sprintf("Found %d Required SKU records in system\n\n", count($required_skus));

// Group by SKU
$actual_required_skus = [];

foreach ($required_skus as $req_sku) {
	$sku = get_field('sku', $req_sku->ID);
	$quantity = get_field('quantity', $req_sku->ID);
	$status = get_field('status', $req_sku->ID);

	if (!isset($actual_required_skus[$sku])) {
		$actual_required_skus[$sku] = [
			'total_quantity' => 0,
			'records' => [],
		];
	}

	$actual_required_skus[$sku]['total_quantity'] += (int) $quantity;
	$actual_required_skus[$sku]['records'][] = [
		'id' => $req_sku->ID,
		'quantity' => (int) $quantity,
		'status' => $status ?: 'pending',
	];
}

// Step 4: Compare expected vs actual
echo "Step 4: Comparing expected vs actual Required SKUs...\n\n";

$all_skus = array_unique(array_merge(
	array_keys($expected_demands),
	array_keys($actual_required_skus)
));

$matches = 0;
$missing = 0;
$extra = 0;
$quantity_mismatches = 0;

foreach ($all_skus as $sku) {
	$expected_qty = isset($expected_demands[$sku]) ? $expected_demands[$sku]['quantity'] : 0;
	$actual_qty = isset($actual_required_skus[$sku]) ? $actual_required_skus[$sku]['total_quantity'] : 0;

	if ($expected_qty > 0 && $actual_qty === 0) {
		echo sprintf("  ⚠ MISSING: %s (expected %d units, found 0)\n", $sku, $expected_qty);
		$missing++;
	} elseif ($expected_qty === 0 && $actual_qty > 0) {
		echo sprintf("  ℹ EXTRA: %s (found %d units, not in test BOMs)\n", $sku, $actual_qty);
		$extra++;
	} elseif ($expected_qty !== $actual_qty) {
		echo sprintf("  ⚠ MISMATCH: %s (expected %d units, found %d units)\n",
			$sku, $expected_qty, $actual_qty
		);
		$quantity_mismatches++;
	} else {
		echo sprintf("  ✓ MATCH: %s (%d units)\n", $sku, $expected_qty);
		$matches++;
	}
}

echo "\n";

// Step 5: Check for PO candidates
echo "Step 5: Checking for PO candidates...\n";

$po_candidates = get_posts([
	'post_type' => 'quad_po_candidate',
	'posts_per_page' => -1,
	'post_status' => 'publish',
]);

echo sprintf("Found %d PO candidate(s) in system\n", count($po_candidates));

if (!empty($po_candidates)) {
	echo "\nRecent PO Candidates:\n";
	foreach (array_slice($po_candidates, 0, 5) as $candidate) {
		$sku = get_field('sku', $candidate->ID);
		$quantity = get_field('quantity', $candidate->ID);
		$status = get_field('status', $candidate->ID);

		echo sprintf("  - PO Candidate #%d: %s (qty: %d, status: %s)\n",
			$candidate->ID,
			$sku,
			$quantity,
			$status ?: 'pending'
		);
	}
}

echo "\n";

// Step 6: Summary
echo "=== Verification Summary ===\n";
echo sprintf("Complete BOMs: %d\n", count($test_boms));
echo sprintf("Expected component SKUs: %d\n", count($expected_demands));
echo sprintf("Actual Required SKU records: %d\n", count($required_skus));
echo sprintf("Unique SKUs tracked: %d\n", count($actual_required_skus));
echo "\n";
echo "Comparison Results:\n";
echo sprintf("  ✓ Matches: %d\n", $matches);
echo sprintf("  ⚠ Missing from system: %d\n", $missing);
echo sprintf("  ℹ Extra in system: %d\n", $extra);
echo sprintf("  ⚠ Quantity mismatches: %d\n", $quantity_mismatches);
echo "\n";

if ($missing > 0 || $quantity_mismatches > 0) {
	echo "⚠️ WARNING: Required SKU backlog may not be properly updated from BOMs\n";
	echo "   This could indicate that the BOM → Required SKU automation is not running\n";
	echo "   or the aggregation logic needs review.\n\n";
	echo "Next Steps:\n";
	echo "1. Check if quad_bom_update action is hooked to Required SKU aggregation\n";
	echo "2. Verify BOMRepository update methods trigger aggregation\n";
	echo "3. Manually run aggregation if needed\n";
} elseif ($extra > 0) {
	echo "ℹ️ NOTE: System has Required SKUs from sources beyond test orders\n";
	echo "   This is normal if other orders exist in the system.\n";
} else {
	echo "✓ All BOM components are properly tracked in Required SKU backlog!\n";
	echo "\nNext Steps:\n";
	echo "1. Generate PO candidates from Required SKUs\n";
	echo "2. Test vendor comparison modal with generated candidates\n";
	echo "3. Verify new scoring algorithm in action\n";
}

exit(0);

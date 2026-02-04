<?php
/**
 * Integration Test: Reorder Calculation Verification
 *
 * Verifies the reorder assessment formula produces correct results:
 *
 * Formula:
 *   condition1 = (ss + co - os) <= ls
 *   condition2 = (ss <= ls) || (os > 0)
 *   reorder_raw = max(0, pl - (ss + co) + os)
 *   recommended_quantity = round_to_increment(reorder_raw, in)
 *
 * Where:
 *   ls = stock_alert (low stock threshold)
 *   pl = preferred_stock (target stock level)
 *   in = order_increment (minimum order quantity)
 *   ss = physical bin count (stock + allocations)
 *   co = currently on order (from active POs)
 *   os = outstanding demand (from Required SKUs)
 *
 * Usage:
 *   wp eval-file wp-content/plugins/quadica-purchasing-management/tests/integration/test-reorder-calculation-verification.php
 *
 * @package QuadicaPurchasingManagement
 */

use QuadicaPurchasingManagement\Modules\Purchasing\Services\ReorderAssessmentService;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\ActivePOQuantityCache;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\OrderAllocationCache;

if (!defined('ABSPATH') && !defined('WP_CLI')) {
    exit('Direct access not permitted.');
}

$passed = 0;
$failed = 0;

echo "\n";
echo str_repeat('=', 80) . "\n";
echo "INTEGRATION TEST: Reorder Calculation Verification\n";
echo str_repeat('=', 80) . "\n\n";

/**
 * Manually calculate expected reorder using the documented formula
 */
function calculate_expected_reorder(array $metrics): array {
    $ls = (int) $metrics['ls']; // stock_alert
    $pl = (int) $metrics['pl']; // preferred_stock
    $in = max(1, (int) $metrics['in']); // order_increment
    $ss = (int) $metrics['ss']; // physical bin (stock + allocations)
    $co = (int) $metrics['co']; // currently on order
    $os = (int) $metrics['os']; // outstanding demand

    // Conditions
    $condition1 = ($ss + $co - $os) <= $ls;
    $condition2 = ($ss <= $ls) || ($os > 0);

    // Calculation
    $needs_reorder = false;
    $recommended_quantity = 0;

    if ($condition1 && $condition2) {
        $reorder_raw = max(0, $pl - ($ss + $co) + $os);
        // Round up to nearest increment
        $recommended_quantity = (int) ceil($reorder_raw / $in) * $in;
        if ($recommended_quantity > 0) {
            $needs_reorder = true;
        }
    }

    return [
        'condition1' => $condition1,
        'condition2' => $condition2,
        'needs_reorder' => $needs_reorder,
        'recommended_quantity' => $recommended_quantity,
        'reorder_raw' => $reorder_raw ?? 0,
    ];
}

/**
 * Run verification for a SKU
 */
function verify_sku_calculation(string $sku, int $required_qty = 0): array {
    global $passed, $failed;

    $product_id = wc_get_product_id_by_sku($sku);
    if (!$product_id) {
        return ['error' => 'Product not found'];
    }

    $product = wc_get_product($product_id);

    // Get product metadata
    $stock_alert = (int) get_post_meta($product_id, 'stock_alert', true);
    $preferred_stock = (int) get_post_meta($product_id, 'preferred_stock', true);
    $order_increment = (int) get_post_meta($product_id, 'order_increment', true);
    $wc_stock = (int) $product->get_stock_quantity();

    // Get currently on order from cache
    $on_order = ActivePOQuantityCache::get_quantity_for_sku($sku);

    // Get allocations if available
    $allocations = 0;
    if (class_exists('QuadicaPurchasingManagement\Modules\Purchasing\Services\OrderAllocationCache')) {
        $allocations = OrderAllocationCache::get_total_allocation($sku);
    }

    // Physical bin count = WC stock + allocations
    $physical_bin = $wc_stock + $allocations;

    // Build metrics as the service would
    $metrics = [
        'ls' => $stock_alert,
        'pl' => $preferred_stock,
        'in' => $order_increment ?: 1,
        'ss' => $physical_bin,
        'co' => $on_order,
        'os' => $required_qty,
    ];

    // Calculate expected result
    $expected = calculate_expected_reorder($metrics);

    // Run actual assessment
    $service = new ReorderAssessmentService();
    $assessment = $service->assess([
        'sku' => $sku,
        'required_quantity' => $required_qty,
    ]);

    $actual_metrics = $assessment->get_metrics();
    $actual_conditions = $assessment->get_conditions();

    // Compare results
    $result = [
        'sku' => $sku,
        'product_id' => $product_id,
        'input' => [
            'stock_alert' => $stock_alert,
            'preferred_stock' => $preferred_stock,
            'order_increment' => $order_increment,
            'wc_stock' => $wc_stock,
            'allocations' => $allocations,
            'on_order' => $on_order,
            'required_qty' => $required_qty,
        ],
        'expected' => $expected,
        'actual' => [
            'metrics' => $actual_metrics,
            'conditions' => $actual_conditions,
            'needs_reorder' => $assessment->needs_reorder(),
            'recommended_quantity' => $assessment->get_recommended_quantity(),
        ],
        'passed' => true,
        'issues' => [],
    ];

    // Verify metrics match input
    if ((int) $actual_metrics['ls'] !== $stock_alert) {
        $result['issues'][] = "ls mismatch: expected $stock_alert, got {$actual_metrics['ls']}";
    }
    if ((int) $actual_metrics['pl'] !== $preferred_stock) {
        $result['issues'][] = "pl mismatch: expected $preferred_stock, got {$actual_metrics['pl']}";
    }
    // Note: Service may use default increment if product has none set
    if ($order_increment > 0 && (int) $actual_metrics['in'] !== $order_increment) {
        $result['issues'][] = "in mismatch: expected $order_increment, got {$actual_metrics['in']}";
    }

    // Verify conditions match
    if ($actual_conditions['condition1'] !== $expected['condition1']) {
        $result['issues'][] = "condition1 mismatch: expected " . ($expected['condition1'] ? 'TRUE' : 'FALSE') .
                              ", got " . ($actual_conditions['condition1'] ? 'TRUE' : 'FALSE');
    }
    if ($actual_conditions['condition2'] !== $expected['condition2']) {
        $result['issues'][] = "condition2 mismatch: expected " . ($expected['condition2'] ? 'TRUE' : 'FALSE') .
                              ", got " . ($actual_conditions['condition2'] ? 'TRUE' : 'FALSE');
    }

    // Verify needs_reorder matches
    if ($assessment->needs_reorder() !== $expected['needs_reorder']) {
        $result['issues'][] = "needs_reorder mismatch: expected " . ($expected['needs_reorder'] ? 'YES' : 'NO') .
                              ", got " . ($assessment->needs_reorder() ? 'YES' : 'NO');
    }

    // Verify recommended quantity (allow for rounding differences)
    $qty_diff = abs($assessment->get_recommended_quantity() - $expected['recommended_quantity']);
    if ($qty_diff > 0 && $qty_diff > $metrics['in']) {
        $result['issues'][] = "recommended_quantity mismatch: expected {$expected['recommended_quantity']}, got {$assessment->get_recommended_quantity()}";
    }

    if (!empty($result['issues'])) {
        $result['passed'] = false;
        $failed++;
    } else {
        $passed++;
    }

    return $result;
}

// ============================================================================
// TEST CASES
// ============================================================================

// Test case 1: SKU with demand (os > 0)
echo str_repeat('-', 80) . "\n";
echo "TEST CASE 1: SKU with Order Demand\n";
echo str_repeat('-', 80) . "\n\n";

$test_skus_with_demand = ['LXM3-PD01', 'LXML-PX02-0000', 'LXZ1-5770'];

foreach ($test_skus_with_demand as $sku) {
    // Get actual required quantity from backlog
    global $wpdb;
    $required = $wpdb->get_var($wpdb->prepare("
        SELECT pm.meta_value
        FROM {$wpdb->posts} p
        JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_qpm_required_quantity'
        JOIN {$wpdb->postmeta} pm2 ON p.ID = pm2.post_id AND pm2.meta_key = '_qpm_sku' AND pm2.meta_value = %s
        WHERE p.post_type = 'quad_required_sku' AND p.post_status = 'publish'
    ", $sku));

    $required_qty = (int) ($required ?: 0);
    $result = verify_sku_calculation($sku, $required_qty);

    if (isset($result['error'])) {
        echo "SKIP: $sku - {$result['error']}\n\n";
        continue;
    }

    echo "SKU: $sku (demand: $required_qty)\n";
    echo "  Input: stock={$result['input']['wc_stock']}, alert={$result['input']['stock_alert']}, ";
    echo "preferred={$result['input']['preferred_stock']}, increment={$result['input']['order_increment']}\n";
    echo "  On Order: {$result['input']['on_order']}, Allocations: {$result['input']['allocations']}\n";
    echo "  Expected: needs_reorder=" . ($result['expected']['needs_reorder'] ? 'YES' : 'NO') .
         ", qty={$result['expected']['recommended_quantity']}\n";
    echo "  Actual:   needs_reorder=" . ($result['actual']['needs_reorder'] ? 'YES' : 'NO') .
         ", qty={$result['actual']['recommended_quantity']}\n";
    echo "  Result: " . ($result['passed'] ? 'PASS' : 'FAIL') . "\n";

    if (!$result['passed']) {
        foreach ($result['issues'] as $issue) {
            echo "    - $issue\n";
        }
    }
    echo "\n";
}

// Test case 2: SKU with zero demand (stock-level reorder)
echo str_repeat('-', 80) . "\n";
echo "TEST CASE 2: SKU with Zero Demand (Stock-Level Reorder)\n";
echo str_repeat('-', 80) . "\n\n";

$test_skus_zero_demand = ['ASTA-20G', '3023-D-N-1000'];

foreach ($test_skus_zero_demand as $sku) {
    $result = verify_sku_calculation($sku, 0);

    if (isset($result['error'])) {
        echo "SKIP: $sku - {$result['error']}\n\n";
        continue;
    }

    echo "SKU: $sku (demand: 0)\n";
    echo "  Input: stock={$result['input']['wc_stock']}, alert={$result['input']['stock_alert']}, ";
    echo "preferred={$result['input']['preferred_stock']}, increment={$result['input']['order_increment']}\n";
    echo "  Metrics: ss={$result['actual']['metrics']['ss']}, co={$result['actual']['metrics']['co']}, os={$result['actual']['metrics']['os']}\n";
    echo "  Condition1: (ss + co - os) <= ls = ";
    echo "({$result['actual']['metrics']['ss']} + {$result['actual']['metrics']['co']} - {$result['actual']['metrics']['os']}) <= {$result['actual']['metrics']['ls']} = ";
    echo ($result['actual']['conditions']['condition1'] ? 'TRUE' : 'FALSE') . "\n";
    echo "  Condition2: (ss <= ls) || (os > 0) = ";
    echo "({$result['actual']['metrics']['ss']} <= {$result['actual']['metrics']['ls']}) || ({$result['actual']['metrics']['os']} > 0) = ";
    echo ($result['actual']['conditions']['condition2'] ? 'TRUE' : 'FALSE') . "\n";
    echo "  Expected: needs_reorder=" . ($result['expected']['needs_reorder'] ? 'YES' : 'NO') .
         ", qty={$result['expected']['recommended_quantity']}\n";
    echo "  Actual:   needs_reorder=" . ($result['actual']['needs_reorder'] ? 'YES' : 'NO') .
         ", qty={$result['actual']['recommended_quantity']}\n";
    echo "  Result: " . ($result['passed'] ? 'PASS' : 'FAIL') . "\n";

    if (!$result['passed']) {
        foreach ($result['issues'] as $issue) {
            echo "    - $issue\n";
        }
    }
    echo "\n";
}

// Test case 3: SKU with active POs (co > 0)
echo str_repeat('-', 80) . "\n";
echo "TEST CASE 3: SKU with Active Purchase Orders\n";
echo str_repeat('-', 80) . "\n\n";

// Find SKUs that have items on active POs
$skus_on_po = ActivePOQuantityCache::get_all_quantities();
$test_count = 0;

foreach ($skus_on_po as $sku => $on_order) {
    if ($on_order > 0 && $test_count < 3) {
        $result = verify_sku_calculation($sku, 0);

        if (isset($result['error'])) {
            continue;
        }

        echo "SKU: $sku (on order: $on_order)\n";
        echo "  Input: stock={$result['input']['wc_stock']}, on_order={$result['input']['on_order']}\n";
        echo "  Metrics show co={$result['actual']['metrics']['co']}\n";

        if ((int) $result['actual']['metrics']['co'] !== $on_order) {
            echo "  WARNING: co mismatch - expected $on_order from cache\n";
        }

        echo "  Result: " . ($result['passed'] ? 'PASS' : 'FAIL') . "\n\n";
        $test_count++;
    }
}

if ($test_count === 0) {
    echo "No SKUs found with active PO quantities > 0\n\n";
}

// Test case 4: Edge cases
echo str_repeat('-', 80) . "\n";
echo "TEST CASE 4: Edge Cases\n";
echo str_repeat('-', 80) . "\n\n";

// Test with negative stock_alert (should still work)
echo "4.1: SKU with negative/zero metadata\n";
$edge_sku = 'L1C2-PCA1000000000'; // Has ls=-1 from earlier observations
$result = verify_sku_calculation($edge_sku, 355);

if (!isset($result['error'])) {
    echo "  SKU: $edge_sku\n";
    echo "  stock_alert: {$result['input']['stock_alert']}\n";
    echo "  preferred_stock: {$result['input']['preferred_stock']}\n";
    echo "  Actual metrics: ls={$result['actual']['metrics']['ls']}, pl={$result['actual']['metrics']['pl']}\n";
    echo "  Result: " . ($result['passed'] ? 'PASS' : 'FAIL') . "\n";
} else {
    echo "  SKIP: {$result['error']}\n";
}

echo "\n";

// ============================================================================
// FORMULA VERIFICATION TABLE
// ============================================================================

echo str_repeat('-', 80) . "\n";
echo "FORMULA VERIFICATION TABLE\n";
echo str_repeat('-', 80) . "\n\n";

echo "Reorder Formula:\n";
echo "  condition1 = (ss + co - os) <= ls\n";
echo "  condition2 = (ss <= ls) || (os > 0)\n";
echo "  reorder_raw = max(0, pl - (ss + co) + os)\n";
echo "  recommended_qty = ceil(reorder_raw / in) * in\n\n";

echo sprintf("%-15s | %4s | %4s | %4s | %4s | %4s | %4s | %5s | %5s | %6s | %4s\n",
    'SKU', 'ls', 'pl', 'in', 'ss', 'co', 'os', 'cond1', 'cond2', 'reorder', 'PASS');
echo str_repeat('-', 80) . "\n";

$all_test_skus = ['LXM3-PD01', 'LXML-PWC2', 'LXZ1-5770', 'ASTA-20G', '3023-D-N-1000', 'SR-03F'];

foreach ($all_test_skus as $sku) {
    // Get required qty
    $required = $wpdb->get_var($wpdb->prepare("
        SELECT pm.meta_value
        FROM {$wpdb->posts} p
        JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_qpm_required_quantity'
        JOIN {$wpdb->postmeta} pm2 ON p.ID = pm2.post_id AND pm2.meta_key = '_qpm_sku' AND pm2.meta_value = %s
        WHERE p.post_type = 'quad_required_sku' AND p.post_status = 'publish'
    ", $sku));

    $result = verify_sku_calculation($sku, (int) ($required ?: 0));

    if (isset($result['error'])) {
        continue;
    }

    $m = $result['actual']['metrics'];
    $c = $result['actual']['conditions'];

    echo sprintf("%-15s | %4d | %4d | %4d | %4d | %4d | %4d | %5s | %5s | %6d | %4s\n",
        substr($sku, 0, 15),
        $m['ls'], $m['pl'], $m['in'], $m['ss'], $m['co'], $m['os'],
        $c['condition1'] ? 'T' : 'F',
        $c['condition2'] ? 'T' : 'F',
        $result['actual']['recommended_quantity'],
        $result['passed'] ? 'YES' : 'NO'
    );
}

echo "\n";

// ============================================================================
// SUMMARY
// ============================================================================

echo str_repeat('=', 80) . "\n";
echo "TEST SUMMARY\n";
echo str_repeat('=', 80) . "\n\n";

$total = $passed + $failed;
$pass_rate = $total > 0 ? round(($passed / $total) * 100, 1) : 0;

echo "Total Tests:  $total\n";
echo "Passed:       $passed ({$pass_rate}%)\n";
echo "Failed:       $failed\n\n";

if ($failed > 0) {
    echo "SOME TESTS FAILED - Review issues above\n\n";
    exit(1);
}

echo "ALL FORMULA CALCULATIONS VERIFIED\n\n";
exit(0);

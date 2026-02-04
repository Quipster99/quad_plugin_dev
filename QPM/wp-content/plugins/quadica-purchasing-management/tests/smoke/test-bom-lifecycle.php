<?php
/**
 * Smoke Test: BOM Lifecycle - Phase 1 Critical Fix Verification
 *
 * Tests the complete BOM lifecycle to verify that BOMs:
 * 1. Are NOT created when order is in 'pending' status
 * 2. ARE created when order transitions to 'process' status
 * 3. ARE removed when order transitions from 'process' to any removal status
 *
 * This test verifies the fix for the critical bug where BOM removal was failing
 * due to ACF field key transformation (_order_id → field_bom_custom_order_id).
 *
 * Usage:
 *   wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-bom-lifecycle.php
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('ABSPATH') && !defined('WP_CLI')) {
    exit('Direct access not permitted.');
}

// Test results tracking
$tests = [];
$passed = 0;
$failed = 0;

/**
 * Helper: Find a product that requires BOM generation
 */
function find_bom_product() {
    // Product type values use underscores in database, but normalized to spaces in code
    $args = [
        'post_type' => 'product',
        'post_status' => 'publish',
        'posts_per_page' => 1,
        'fields' => 'ids',
        'meta_query' => [
            [
                'key' => 'product_type',
                'value' => ['led_module', 'color_mixer', 'special_order'],
                'compare' => 'IN',
            ],
        ],
    ];

    $products = get_posts($args);
    return !empty($products) ? wc_get_product($products[0]) : null;
}

/**
 * Helper: Create test order with BOM product
 */
function create_test_order($product, $status = 'pending') {
    $order = wc_create_order(['status' => $status]);
    $order->add_product($product, 1);
    $order->calculate_totals();
    $order->save();
    return $order;
}

/**
 * Helper: Count BOMs for an order
 */
function count_order_boms($order_id) {
    $args = [
        'post_type' => 'quad_order_bom',
        'post_status' => 'any',
        'posts_per_page' => -1,
        'fields' => 'ids',
        'meta_query' => [
            [
                'key' => '_qpm_order_id',
                'value' => $order_id,
                'compare' => '=',
            ],
        ],
    ];

    $boms = get_posts($args);
    return count($boms);
}

/**
 * Helper: Get BOM meta keys for verification
 */
function get_bom_meta($order_id) {
    $args = [
        'post_type' => 'quad_order_bom',
        'post_status' => 'any',
        'posts_per_page' => 1,
        'fields' => 'ids',
        'meta_query' => [
            [
                'key' => '_qpm_order_id',
                'value' => $order_id,
                'compare' => '=',
            ],
        ],
    ];

    $boms = get_posts($args);
    if (empty($boms)) {
        return null;
    }

    $bom_id = $boms[0];
    return [
        'bom_id' => $bom_id,
        '_qpm_order_id' => get_post_meta($bom_id, '_qpm_order_id', true),
        '_qpm_item_id' => get_post_meta($bom_id, '_qpm_item_id', true),
        '_order_id' => get_post_meta($bom_id, '_order_id', true),
        '_item_id' => get_post_meta($bom_id, '_item_id', true),
    ];
}

/**
 * Helper: Record test result
 */
function record_test($name, $passed, $message = '') {
    global $tests;
    $tests[] = [
        'name' => $name,
        'passed' => $passed,
        'message' => $message,
    ];
}

// Start tests
echo "\n=== BOM Lifecycle Test - Phase 1 Critical Fix ===\n\n";

// Find a BOM product
$product = find_bom_product();
if (!$product) {
    echo "ERROR: No BOM products found (product_type: led module, color mixer, or special order)\n";
    echo "Cannot run test without a BOM product.\n\n";
    exit(1);
}

echo "Using product: {$product->get_name()} (ID: {$product->get_id()}, SKU: {$product->get_sku()})\n\n";

// TEST 1: Pending order should NOT create BOMs
echo "TEST 1: Pending order should NOT create BOMs\n";
$order1 = create_test_order($product, 'pending');
$bom_count = count_order_boms($order1->get_id());
if ($bom_count === 0) {
    echo "  ✓ PASS: No BOMs created for pending order\n";
    record_test('Pending order - no BOMs', true);
    $passed++;
} else {
    echo "  ✗ FAIL: Expected 0 BOMs, found {$bom_count}\n";
    record_test('Pending order - no BOMs', false, "Found {$bom_count} BOMs");
    $failed++;
}
echo "\n";

// TEST 2: Transition pending → process should create BOMs
echo "TEST 2: Transition pending → process should create BOMs\n";
$order1->update_status('process');
$bom_count = count_order_boms($order1->get_id());
if ($bom_count === 1) {
    echo "  ✓ PASS: BOM created when transitioning to process\n";
    record_test('Process status - BOM created', true);
    $passed++;
} else {
    echo "  ✗ FAIL: Expected 1 BOM, found {$bom_count}\n";
    record_test('Process status - BOM created', false, "Found {$bom_count} BOMs");
    $failed++;
}
echo "\n";

// TEST 3: Verify new meta keys are present
echo "TEST 3: Verify _qpm_order_id and _qpm_item_id meta keys\n";
$bom_meta = get_bom_meta($order1->get_id());
if ($bom_meta && $bom_meta['_qpm_order_id'] && $bom_meta['_qpm_item_id']) {
    echo "  ✓ PASS: New meta keys present\n";
    echo "    _qpm_order_id: {$bom_meta['_qpm_order_id']}\n";
    echo "    _qpm_item_id: {$bom_meta['_qpm_item_id']}\n";
    record_test('Meta keys - _qpm_order_id and _qpm_item_id', true);
    $passed++;
} else {
    echo "  ✗ FAIL: New meta keys missing\n";
    if ($bom_meta) {
        echo "    _qpm_order_id: " . ($bom_meta['_qpm_order_id'] ?: 'MISSING') . "\n";
        echo "    _qpm_item_id: " . ($bom_meta['_qpm_item_id'] ?: 'MISSING') . "\n";
    }
    record_test('Meta keys - _qpm_order_id and _qpm_item_id', false, 'Meta keys missing');
    $failed++;
}
echo "\n";

// TEST 4: Transition process → cancelled should remove BOMs (CRITICAL FIX TEST)
echo "TEST 4: Transition process → cancelled should remove BOMs (CRITICAL FIX)\n";
$order1->update_status('cancelled');
$bom_count = count_order_boms($order1->get_id());
if ($bom_count === 0) {
    echo "  ✓ PASS: BOMs removed when transitioning to cancelled\n";
    record_test('Cancelled status - BOMs removed', true);
    $passed++;
} else {
    echo "  ✗ FAIL: Expected 0 BOMs, found {$bom_count} (BOM removal broken)\n";
    record_test('Cancelled status - BOMs removed', false, "Found {$bom_count} BOMs - removal failed");
    $failed++;
}
echo "\n";

// TEST 5: Transition process → on-hold should remove BOMs
echo "TEST 5: Transition process → on-hold should remove BOMs\n";
$order2 = create_test_order($product, 'process');
$bom_count = count_order_boms($order2->get_id());
echo "  BOMs after process: {$bom_count}\n";
$order2->update_status('on-hold');
$bom_count = count_order_boms($order2->get_id());
if ($bom_count === 0) {
    echo "  ✓ PASS: BOMs removed when transitioning to on-hold\n";
    record_test('On-hold status - BOMs removed', true);
    $passed++;
} else {
    echo "  ✗ FAIL: Expected 0 BOMs, found {$bom_count}\n";
    record_test('On-hold status - BOMs removed', false, "Found {$bom_count} BOMs");
    $failed++;
}
echo "\n";

// TEST 6: Transition process → refunded should remove BOMs
echo "TEST 6: Transition process → refunded should remove BOMs\n";
$order3 = create_test_order($product, 'process');
$bom_count = count_order_boms($order3->get_id());
echo "  BOMs after process: {$bom_count}\n";
$order3->update_status('refunded');
$bom_count = count_order_boms($order3->get_id());
if ($bom_count === 0) {
    echo "  ✓ PASS: BOMs removed when transitioning to refunded\n";
    record_test('Refunded status - BOMs removed', true);
    $passed++;
} else {
    echo "  ✗ FAIL: Expected 0 BOMs, found {$bom_count}\n";
    record_test('Refunded status - BOMs removed', false, "Found {$bom_count} BOMs");
    $failed++;
}
echo "\n";

// Cleanup test orders
echo "Cleaning up test orders...\n";
wp_delete_post($order1->get_id(), true);
wp_delete_post($order2->get_id(), true);
wp_delete_post($order3->get_id(), true);
echo "  ✓ Test orders deleted\n\n";

// Summary
echo "=== Test Summary ===\n";
echo sprintf("Total: %d | Passed: %d | Failed: %d\n\n", count($tests), $passed, $failed);

if ($failed > 0) {
    echo "Failed tests:\n";
    foreach ($tests as $test) {
        if (!$test['passed']) {
            echo "  ✗ {$test['name']}: {$test['message']}\n";
        }
    }
    echo "\n";
    exit(1);
}

echo "✓ All tests passed!\n";
echo "Phase 1 BOM lifecycle is working correctly.\n\n";
exit(0);

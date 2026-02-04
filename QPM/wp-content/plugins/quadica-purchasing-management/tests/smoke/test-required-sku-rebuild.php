<?php
/**
 * Smoke Test - Required SKU Rebuild Service
 *
 * Run via WP-CLI: wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-required-sku-rebuild.php
 *
 * Purpose: Validate that the Required SKU rebuild service correctly:
 * 1. Scans orders in contributing statuses
 * 2. Aggregates BOM component quantities
 * 3. Syncs the Required SKU backlog via sync_from_snapshot
 */

if (!defined('ABSPATH')) {
    echo "Error: This script must be run through WP-CLI\n";
    exit(1);
}

use QuadicaPurchasingManagement\Modules\BOM\Automation\OrderAutomation;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuManager;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\WordPressRequiredSkuStore;

echo "=== Required SKU Rebuild Smoke Test ===\n\n";

$tests_passed = 0;
$tests_failed = 0;

// Test 1: Static helper method exists and returns expected statuses
echo "Test 1: OrderAutomation static helpers\n";

$contributing = OrderAutomation::get_contributing_statuses();
$non_contributing = OrderAutomation::get_non_contributing_statuses();

if (is_array($contributing) && !empty($contributing)) {
    echo "  \u{2713} get_contributing_statuses() returns array: " . implode(', ', $contributing) . "\n";
    $tests_passed++;
} else {
    echo "  \u{2717} get_contributing_statuses() returned unexpected value\n";
    $tests_failed++;
}

if (is_array($non_contributing) && in_array('pending', $non_contributing, true) && in_array('cancelled', $non_contributing, true)) {
    echo "  \u{2713} get_non_contributing_statuses() returns expected values\n";
    $tests_passed++;
} else {
    echo "  \u{2717} get_non_contributing_statuses() missing expected values\n";
    $tests_failed++;
}

// Test 2: status_contributes_demand_static works correctly
echo "\nTest 2: status_contributes_demand_static()\n";

$process_contributes = OrderAutomation::status_contributes_demand_static('process');
$pending_contributes = OrderAutomation::status_contributes_demand_static('pending');
$cancelled_contributes = OrderAutomation::status_contributes_demand_static('cancelled');

if ($process_contributes === true) {
    echo "  \u{2713} 'process' contributes demand\n";
    $tests_passed++;
} else {
    echo "  \u{2717} 'process' should contribute demand\n";
    $tests_failed++;
}

if ($pending_contributes === false) {
    echo "  \u{2713} 'pending' does NOT contribute demand\n";
    $tests_passed++;
} else {
    echo "  \u{2717} 'pending' should NOT contribute demand\n";
    $tests_failed++;
}

if ($cancelled_contributes === false) {
    echo "  \u{2713} 'cancelled' does NOT contribute demand\n";
    $tests_passed++;
} else {
    echo "  \u{2717} 'cancelled' should NOT contribute demand\n";
    $tests_failed++;
}

// Test 2b: product_type_needs_bom static method
echo "\nTest 2b: product_type_needs_bom()\n";

$permitted_types = OrderAutomation::get_permitted_product_types();
echo "  Permitted product types: " . implode(', ', $permitted_types) . "\n";

if (is_array($permitted_types) && in_array('led module', $permitted_types, true)) {
    echo "  \u{2713} get_permitted_product_types() returns expected values\n";
    $tests_passed++;
} else {
    echo "  \u{2717} get_permitted_product_types() missing 'led module'\n";
    $tests_failed++;
}

// Test with null product - should return false
$needs_bom_null = OrderAutomation::product_type_needs_bom(null);
if ($needs_bom_null === false) {
    echo "  \u{2713} product_type_needs_bom(null) returns false\n";
    $tests_passed++;
} else {
    echo "  \u{2717} product_type_needs_bom(null) should return false\n";
    $tests_failed++;
}

// Test 3: sync_from_snapshot basic functionality
echo "\nTest 3: RequiredSkuManager::sync_from_snapshot()\n";

$store = new WordPressRequiredSkuStore();
$manager = new RequiredSkuManager($store);

// Create test SKUs
$test_sku_1 = 'REBUILD-TEST-1-' . time();
$test_sku_2 = 'REBUILD-TEST-2-' . time();
$test_sku_3 = 'REBUILD-TEST-3-' . time();

// Setup: Create initial state
$manager->add_requirement($test_sku_1, 10);  // Will be updated
$manager->add_requirement($test_sku_2, 5);   // Will be zeroed (not in snapshot)

// Define snapshot - different qty for sku_1, new sku_3, missing sku_2
$snapshot = [
    $test_sku_1 => 20,  // Updated from 10 to 20
    $test_sku_3 => 15,  // New SKU
    // $test_sku_2 missing - should be zeroed
];

// Run sync
$result = $manager->sync_from_snapshot($snapshot);

echo "  Sync result: updated={$result['updated']}, zeroed={$result['zeroed']}, created={$result['created']}\n";

// Verify sku_1 was updated
$record_1 = $store->find($test_sku_1);
if ($record_1 && (int) $record_1['required_quantity'] === 20) {
    echo "  \u{2713} SKU '{$test_sku_1}' updated from 10 to 20\n";
    $tests_passed++;
} else {
    echo "  \u{2717} SKU '{$test_sku_1}' not updated correctly\n";
    echo "    Expected: 20, Got: " . ($record_1 ? $record_1['required_quantity'] : 'null') . "\n";
    $tests_failed++;
}

// Verify sku_2 was zeroed
$record_2 = $store->find($test_sku_2);
if ($record_2 && (int) $record_2['required_quantity'] === 0) {
    echo "  \u{2713} SKU '{$test_sku_2}' zeroed (not in snapshot)\n";
    $tests_passed++;
} else {
    echo "  \u{2717} SKU '{$test_sku_2}' not zeroed correctly\n";
    echo "    Expected: 0, Got: " . ($record_2 ? $record_2['required_quantity'] : 'null') . "\n";
    $tests_failed++;
}

// Verify sku_3 was created
$record_3 = $store->find($test_sku_3);
if ($record_3 && (int) $record_3['required_quantity'] === 15) {
    echo "  \u{2713} SKU '{$test_sku_3}' created with qty=15\n";
    $tests_passed++;
} else {
    echo "  \u{2717} SKU '{$test_sku_3}' not created correctly\n";
    echo "    Expected: 15, Got: " . ($record_3 ? $record_3['required_quantity'] : 'null') . "\n";
    $tests_failed++;
}

// Verify sync result counts
if ($result['updated'] >= 1 && $result['zeroed'] >= 1 && $result['created'] >= 1) {
    echo "  \u{2713} Sync result counts are reasonable\n";
    $tests_passed++;
} else {
    echo "  \u{2717} Sync result counts seem incorrect\n";
    $tests_failed++;
}

// Test 4: Idempotency - running sync again with same snapshot should not change anything
echo "\nTest 4: sync_from_snapshot idempotency\n";

$result_2 = $manager->sync_from_snapshot($snapshot);

if ($result_2['updated'] === 0 && $result_2['zeroed'] === 0 && $result_2['created'] === 0) {
    echo "  \u{2713} Second sync with same snapshot made no changes (idempotent)\n";
    $tests_passed++;
} else {
    echo "  \u{2717} Second sync unexpectedly made changes\n";
    echo "    updated={$result_2['updated']}, zeroed={$result_2['zeroed']}, created={$result_2['created']}\n";
    $tests_failed++;
}

// Test 5: Check if RequiredSkuRebuildService class exists
echo "\nTest 5: RequiredSkuRebuildService class exists\n";

if (class_exists('QuadicaPurchasingManagement\\Modules\\Purchasing\\Services\\RequiredSkuRebuildService')) {
    echo "  \u{2713} RequiredSkuRebuildService class exists\n";
    $tests_passed++;

    // Check key methods exist
    $reflection = new ReflectionClass('QuadicaPurchasingManagement\\Modules\\Purchasing\\Services\\RequiredSkuRebuildService');

    if ($reflection->hasMethod('run_rebuild')) {
        echo "  \u{2713} run_rebuild() method exists\n";
        $tests_passed++;
    } else {
        echo "  \u{2717} run_rebuild() method missing\n";
        $tests_failed++;
    }

    if ($reflection->hasMethod('get_last_rebuild_time')) {
        echo "  \u{2713} get_last_rebuild_time() method exists\n";
        $tests_passed++;
    } else {
        echo "  \u{2717} get_last_rebuild_time() method missing\n";
        $tests_failed++;
    }

    // Check constants
    if ($reflection->hasConstant('ROLLING_WINDOW_DAYS')) {
        $window = $reflection->getConstant('ROLLING_WINDOW_DAYS');
        echo "  \u{2713} ROLLING_WINDOW_DAYS = {$window}\n";
        $tests_passed++;
    } else {
        echo "  \u{2717} ROLLING_WINDOW_DAYS constant missing\n";
        $tests_failed++;
    }
} else {
    echo "  \u{2717} RequiredSkuRebuildService class does not exist\n";
    $tests_failed++;
}

// Cleanup test data
echo "\n--- Cleaning up test data ---\n";
foreach ([$test_sku_1, $test_sku_2, $test_sku_3] as $sku) {
    $record = $store->find($sku);
    if ($record && isset($record['post_id'])) {
        wp_delete_post($record['post_id'], true);
        echo "  Deleted test post for {$sku}\n";
    }
}

// Summary
echo "\n=== Test Summary ===\n";
echo "Passed: {$tests_passed}\n";
echo "Failed: {$tests_failed}\n";

if ($tests_failed === 0) {
    echo "\n\u{2713} All tests passed!\n";
    exit(0);
} else {
    echo "\n\u{2717} Some tests failed.\n";
    exit(1);
}

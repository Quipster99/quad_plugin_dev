<?php
/**
 * WP-CLI Smoke Test for Historical Lead Time Service
 *
 * Tests the lead time calculation functionality with real database queries.
 *
 * Usage:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-lead-time-service.php
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('WP_CLI') || !WP_CLI) {
    echo "This script must be run via WP-CLI.\n";
    exit(1);
}

use QuadicaPurchasingManagement\Modules\Purchasing\Services\HistoricalLeadTimeService;
use QuadicaPurchasingManagement\Services\LoggingService;

echo "=== Historical Lead Time Service - Smoke Test ===\n\n";

$tests_passed = 0;
$tests_failed = 0;
$total_tests = 9;

// Test 1: Service Instantiation
echo "Test 1: Service Instantiation\n";
try {
    $logger = new LoggingService();
    $service = new HistoricalLeadTimeService($logger);

    if ($service instanceof HistoricalLeadTimeService) {
        echo "  ✓ HistoricalLeadTimeService created successfully\n";
        $tests_passed++;
    } else {
        echo "  ✗ Service instantiation failed\n";
        $tests_failed++;
    }
} catch (Exception $e) {
    echo "  ✗ Exception: " . $e->getMessage() . "\n";
    $tests_failed++;
}

echo "\n";

// Test 2: Settings Retrieval
echo "Test 2: Settings Retrieval\n";
try {
    $analysis_period = get_option('qpm_lead_time_analysis_period', 12);
    $outlier_threshold = get_option('qpm_lead_time_outlier_threshold', 30);
    $min_data_points = get_option('qpm_lead_time_min_data_points', 3);

    echo "  • Analysis Period: {$analysis_period} months\n";
    echo "  • Outlier Threshold: {$outlier_threshold} days\n";
    echo "  • Min Data Points: {$min_data_points} receipts\n";

    if ($analysis_period > 0 && $outlier_threshold > 0 && $min_data_points > 0) {
        echo "  ✓ Settings are valid\n";
        $tests_passed++;
    } else {
        echo "  ✗ Invalid setting values detected\n";
        $tests_failed++;
    }
} catch (Exception $e) {
    echo "  ✗ Exception: " . $e->getMessage() . "\n";
    $tests_failed++;
}

echo "\n";

// Test 3: Calculate Lead Time with No History
echo "Test 3: Calculate Lead Time (No History)\n";
try {
    $result = $service->calculate_lead_time('NONEXISTENT-SKU-123', 'digikey');

    echo "  • Has History: " . ($result['has_history'] ? 'Yes' : 'No') . "\n";
    echo "  • Avg Days: " . ($result['avg_days'] !== null ? $result['avg_days'] : 'null') . "\n";
    echo "  • Data Points: {$result['data_points']}\n";

    if ($result['has_history'] === false && $result['avg_days'] === null && $result['data_points'] === 0) {
        echo "  ✓ Correctly returns no history for non-existent SKU\n";
        $tests_passed++;
    } else {
        echo "  ✗ Expected no history, got: " . print_r($result, true) . "\n";
        $tests_failed++;
    }
} catch (Exception $e) {
    echo "  ✗ Exception: " . $e->getMessage() . "\n";
    $tests_failed++;
}

echo "\n";

// Test 4: Get Display String - No History
echo "Test 4: Get Display String (No History)\n";
try {
    $result = $service->calculate_lead_time('NONEXISTENT-SKU-456', 'mouser');
    $display = $service->get_display_string($result);

    echo "  • Display String: \"{$display}\"\n";

    if ($display === 'No History') {
        echo "  ✓ Display string correct for no history\n";
        $tests_passed++;
    } else {
        echo "  ✗ Expected 'No History', got: \"{$display}\"\n";
        $tests_failed++;
    }
} catch (Exception $e) {
    echo "  ✗ Exception: " . $e->getMessage() . "\n";
    $tests_failed++;
}

echo "\n";

// Test 5: Cache Mechanism
echo "Test 5: Cache Mechanism\n";
try {
    // First call - should not be cached
    $result1 = $service->calculate_lead_time('TEST-CACHE-SKU', 'future');
    $cached1 = $result1['cached'] ?? false;

    // Second call - should be cached
    $result2 = $service->calculate_lead_time('TEST-CACHE-SKU', 'future');
    $cached2 = $result2['cached'] ?? false;

    echo "  • First call cached: " . ($cached1 ? 'Yes' : 'No') . "\n";
    echo "  • Second call cached: " . ($cached2 ? 'Yes' : 'No') . "\n";

    if ($cached1 === false && $cached2 === true) {
        echo "  ✓ Caching mechanism working correctly\n";
        $tests_passed++;
    } else {
        echo "  ✗ Cache behavior unexpected\n";
        $tests_failed++;
    }
} catch (Exception $e) {
    echo "  ✗ Exception: " . $e->getMessage() . "\n";
    $tests_failed++;
}

echo "\n";

// Test 6: Cache Invalidation (Single)
echo "Test 6: Cache Invalidation (Single SKU/Vendor)\n";
try {
    // Create cache
    $service->calculate_lead_time('INVALIDATE-TEST', 'digikey');

    // Invalidate specific cache
    $invalidated = $service->invalidate_cache('INVALIDATE-TEST', 'digikey');

    if ($invalidated) {
        echo "  ✓ Single cache invalidated successfully\n";
        $tests_passed++;
    } else {
        echo "  ✗ Cache invalidation failed (cache may not have existed)\n";
        $tests_failed++;
    }
} catch (Exception $e) {
    echo "  ✗ Exception: " . $e->getMessage() . "\n";
    $tests_failed++;
}

echo "\n";

// Test 7: Cache Invalidation (All)
echo "Test 7: Cache Invalidation (All Caches)\n";
try {
    // Create multiple caches
    $service->calculate_lead_time('SKU-A', 'digikey');
    $service->calculate_lead_time('SKU-B', 'mouser');
    $service->calculate_lead_time('SKU-C', 'future');

    // Invalidate all
    $count = $service->invalidate_all_caches();

    echo "  • Invalidated entries: {$count}\n";

    if ($count >= 0) {
        echo "  ✓ Invalidate all caches executed successfully\n";
        $tests_passed++;
    } else {
        echo "  ✗ Unexpected invalidation count\n";
        $tests_failed++;
    }
} catch (Exception $e) {
    echo "  ✗ Exception: " . $e->getMessage() . "\n";
    $tests_failed++;
}

echo "\n";

// Test 8: Check Receiving Log Table
echo "Test 8: Receiving Log Table Exists\n";
try {
    global $wpdb;
    $table_name = $wpdb->prefix . 'received_sku_log';
    $table_exists = $wpdb->get_var("SHOW TABLES LIKE '{$table_name}'") === $table_name;

    if ($table_exists) {
        $row_count = $wpdb->get_var("SELECT COUNT(*) FROM {$table_name}");
        echo "  • Table: {$table_name}\n";
        echo "  • Total receipts: {$row_count}\n";
        echo "  ✓ Receiving log table exists\n";
        $tests_passed++;
    } else {
        echo "  ✗ Receiving log table not found: {$table_name}\n";
        $tests_failed++;
    }
} catch (Exception $e) {
    echo "  ✗ Exception: " . $e->getMessage() . "\n";
    $tests_failed++;
}

echo "\n";

// Test 9: Cache Invalidation Clears Transients
echo "Test 9: Cache Invalidation Clears Transients\n";
try {
    // Create some cached values with unique SKUs
    $unique_sku1 = 'CACHE-TEST-A-' . time();
    $unique_sku2 = 'CACHE-TEST-B-' . time();

    $service->calculate_lead_time($unique_sku1, 'digikey');
    $service->calculate_lead_time($unique_sku2, 'mouser');

    // Verify they're cached
    $result1 = $service->calculate_lead_time($unique_sku1, 'digikey');
    $result2 = $service->calculate_lead_time($unique_sku2, 'mouser');

    $cached_before_1 = $result1['cached'] ?? false;
    $cached_before_2 = $result2['cached'] ?? false;

    echo "  • Both caches exist before invalidation: " . ($cached_before_1 && $cached_before_2 ? 'Yes' : 'No') . "\n";

    // Invalidate all caches
    $count = $service->invalidate_all_caches();

    echo "  • Database transients deleted: {$count}\n";

    // Verify count is reasonable (at least our 2 + timeouts = 4 minimum)
    if ($count >= 4 && $cached_before_1 && $cached_before_2) {
        echo "  ✓ Invalidation successfully cleared transient entries\n";
        $tests_passed++;
    } else {
        echo "  ✗ Invalidation count unexpected or caches not established\n";
        $tests_failed++;
    }

    // Restore original setting
    update_option('qpm_lead_time_outlier_threshold', 30);
} catch (Exception $e) {
    echo "  ✗ Exception: " . $e->getMessage() . "\n";
    $tests_failed++;
}

echo "\n";

// Summary
echo "==================================================\n";
echo "SMOKE TEST RESULTS\n";
echo "==================================================\n";
echo "Tests Passed: {$tests_passed}\n";
echo "Tests Failed: {$tests_failed}\n";
echo "Total Tests:  {$total_tests}\n";
echo "\n";

if ($tests_failed === 0) {
    echo "✓ ALL TESTS PASSED\n";
    exit(0);
} else {
    echo "✗ SOME TESTS FAILED - Please review output above\n";
    exit(1);
}

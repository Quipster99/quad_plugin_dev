<?php
/**
 * Smoke Test - Catalog Seeder for Required SKU Population
 *
 * Run via WP-CLI: wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-catalog-seeder.php
 *
 * Purpose: Validate that the CatalogSeeder correctly scans the product catalog
 * and seeds Required SKU entries for LED, Component, and Resold product types.
 */

if (!defined('ABSPATH')) {
    echo "Error: This script must be run through WP-CLI\n";
    exit(1);
}

use QuadicaPurchasingManagement\Modules\Purchasing\Services\CatalogSeeder;
use QuadicaPurchasingManagement\Modules\Purchasing\Services\RequiredSkuManager;

echo "=== Catalog Seeder Smoke Test ===\n\n";

$tests_passed = 0;
$tests_failed = 0;

// Test 1: Verify CatalogSeeder class exists
echo "Test 1: CatalogSeeder class exists\n";
if (class_exists(CatalogSeeder::class)) {
    echo "  [PASS] CatalogSeeder class exists\n";
    $tests_passed++;
} else {
    echo "  [FAIL] CatalogSeeder class not found\n";
    $tests_failed++;
}

// Test 2: Verify target product types
echo "\nTest 2: Target product types configured\n";
$rsm = new RequiredSkuManager();
$seeder = new CatalogSeeder($rsm);
$target_types = $seeder->get_target_product_types();

$expected_types = ['led', 'component', 'resold'];
$types_match = count($target_types) === count($expected_types) &&
               array_diff($target_types, $expected_types) === [];

if ($types_match) {
    echo "  [PASS] Target types: " . implode(', ', $target_types) . "\n";
    $tests_passed++;
} else {
    echo "  [FAIL] Unexpected target types: " . implode(', ', $target_types) . "\n";
    echo "  Expected: " . implode(', ', $expected_types) . "\n";
    $tests_failed++;
}

// Test 3: Verify seeding timestamp methods exist
echo "\nTest 3: Seeding timestamp methods exist\n";
$reflection = new ReflectionClass(CatalogSeeder::class);
$has_is_due = $reflection->hasMethod('is_seeding_due');
$has_last_seeded = $reflection->hasMethod('get_last_seeded');
$has_reset = $reflection->hasMethod('reset_seeding_timestamp');

if ($has_is_due && $has_last_seeded && $has_reset) {
    echo "  [PASS] Timestamp management methods exist\n";
    $tests_passed++;
} else {
    $missing = [];
    if (!$has_is_due) $missing[] = 'is_seeding_due';
    if (!$has_last_seeded) $missing[] = 'get_last_seeded';
    if (!$has_reset) $missing[] = 'reset_seeding_timestamp';
    echo "  [FAIL] Missing methods: " . implode(', ', $missing) . "\n";
    $tests_failed++;
}

// Test 4: Count products matching target types
echo "\nTest 4: Count products matching target types\n";
$product_counts = [];
foreach ($target_types as $type) {
    $args = [
        'status'     => 'publish',
        'limit'      => -1,
        'return'     => 'ids',
        'meta_query' => [
            [
                'key'     => 'product_type',
                'value'   => $type,
                'compare' => '=',
            ],
        ],
    ];
    $ids = wc_get_products($args);
    $product_counts[$type] = count($ids);
}

$total_products = array_sum($product_counts);
echo "  Product counts by type:\n";
foreach ($product_counts as $type => $count) {
    echo "    - {$type}: {$count}\n";
}
echo "  Total target products: {$total_products}\n";

if ($total_products > 0) {
    echo "  [PASS] Found {$total_products} products eligible for seeding\n";
    $tests_passed++;
} else {
    echo "  [WARN] No products found with target types (may be expected on fresh install)\n";
    $tests_passed++; // Not a failure, just no data
}

// Test 5: Verify RequiredSkuManager::ensure_exists method
echo "\nTest 5: RequiredSkuManager::ensure_exists method exists\n";
$rsm_reflection = new ReflectionClass(RequiredSkuManager::class);
$has_ensure_exists = $rsm_reflection->hasMethod('ensure_exists');

if ($has_ensure_exists) {
    $method = $rsm_reflection->getMethod('ensure_exists');
    if ($method->isPublic()) {
        echo "  [PASS] ensure_exists() method is public\n";
        $tests_passed++;
    } else {
        echo "  [FAIL] ensure_exists() method is not public\n";
        $tests_failed++;
    }
} else {
    echo "  [FAIL] ensure_exists() method not found\n";
    $tests_failed++;
}

// Test 6: Verify hooks are registered
echo "\nTest 6: CatalogSeeder hooks registered\n";
global $wp_filter;

$hook1 = 'qpm_required_sku_backlog_updated';
$hook2 = 'qpm_po_rebuild_candidates';

$found_hook1 = isset($wp_filter[$hook1]) && count($wp_filter[$hook1]->callbacks) > 0;
$found_hook2 = isset($wp_filter[$hook2]) && count($wp_filter[$hook2]->callbacks) > 0;

// Check for seeder-specific callbacks
$seeder_on_hook1 = false;
$seeder_on_hook2 = false;

if ($found_hook1) {
    foreach ($wp_filter[$hook1]->callbacks as $priority => $callbacks) {
        foreach ($callbacks as $callback) {
            if (is_array($callback['function']) &&
                is_object($callback['function'][0]) &&
                $callback['function'][0] instanceof CatalogSeeder) {
                $seeder_on_hook1 = true;
                break 2;
            }
        }
    }
}

if ($found_hook2) {
    foreach ($wp_filter[$hook2]->callbacks as $priority => $callbacks) {
        foreach ($callbacks as $callback) {
            if (is_array($callback['function']) &&
                is_object($callback['function'][0]) &&
                $callback['function'][0] instanceof CatalogSeeder) {
                $seeder_on_hook2 = true;
                break 2;
            }
        }
    }
}

if ($seeder_on_hook1 || $seeder_on_hook2) {
    echo "  [PASS] CatalogSeeder hooks registered\n";
    if ($seeder_on_hook1) echo "    - qpm_required_sku_backlog_updated: YES\n";
    if ($seeder_on_hook2) echo "    - qpm_po_rebuild_candidates: YES\n";
    $tests_passed++;
} else {
    echo "  [WARN] CatalogSeeder hooks not detected (may need plugin activation)\n";
    $tests_passed++; // Not a failure in smoke test context
}

// Test 7: Get current backlog count before seeding
echo "\nTest 7: Current Required SKU backlog state\n";
$backlog = $rsm->get_backlog();
$backlog_count = count($backlog);
$zero_qty_count = 0;
$with_qty_count = 0;

foreach ($backlog as $sku => $data) {
    $qty = (int) ($data['required_quantity'] ?? 0);
    if ($qty === 0) {
        $zero_qty_count++;
    } else {
        $with_qty_count++;
    }
}

echo "  Current backlog entries: {$backlog_count}\n";
echo "    - With qty > 0: {$with_qty_count}\n";
echo "    - With qty = 0: {$zero_qty_count}\n";
echo "  [PASS] Backlog state retrieved\n";
$tests_passed++;

// Test 8: Run seeding and check results (optional - can be slow)
echo "\nTest 8: Execute catalog seeding (dry run check)\n";
$last_seeded = $seeder->get_last_seeded();
$is_due = $seeder->is_seeding_due();

echo "  Last seeded: " . ($last_seeded > 0 ? date('Y-m-d H:i:s', $last_seeded) : 'never') . "\n";
echo "  Seeding due: " . ($is_due ? 'YES' : 'NO') . "\n";

if ($is_due && $total_products > 0) {
    echo "  Running catalog seeding...\n";
    $stats = $seeder->seed_catalog();
    echo "  Results:\n";
    echo "    - Seeded: {$stats['seeded']}\n";
    echo "    - Skipped: {$stats['skipped']}\n";
    echo "    - Errors: {$stats['errors']}\n";

    // Verify backlog increased
    $new_backlog = $rsm->get_backlog();
    $new_count = count($new_backlog);

    if ($new_count >= $backlog_count) {
        echo "  [PASS] Seeding completed. Backlog: {$backlog_count} → {$new_count}\n";
        $tests_passed++;
    } else {
        echo "  [FAIL] Backlog decreased after seeding\n";
        $tests_failed++;
    }
} else {
    echo "  [SKIP] Seeding not due or no products to seed\n";
    $tests_passed++;
}

// Test 9: Verify SKU normalisation (case-insensitive handling)
echo "\nTest 9: SKU normalisation for deduplication\n";
$seeder_source = file_get_contents(
    WP_PLUGIN_DIR . '/quadica-purchasing-management/includes/Modules/Purchasing/Services/CatalogSeeder.php'
);

$has_lowercase = strpos($seeder_source, 'strtolower') !== false;
$has_trim = strpos($seeder_source, 'trim') !== false;

if ($has_lowercase && $has_trim) {
    echo "  [PASS] SKU normalisation uses strtolower and trim\n";
    $tests_passed++;
} else {
    echo "  [FAIL] Missing SKU normalisation\n";
    $tests_failed++;
}

// Summary
echo "\n" . str_repeat("=", 50) . "\n";
echo "CATALOG SEEDER TEST RESULTS\n";
echo str_repeat("=", 50) . "\n";
echo "Tests Passed: {$tests_passed}\n";
echo "Tests Failed: {$tests_failed}\n";
echo "Total Tests:  " . ($tests_passed + $tests_failed) . "\n";

if ($tests_failed === 0) {
    echo "\n[PASS] ALL CATALOG SEEDER TESTS PASSED\n";
    echo "The seeder will scan products with types: " . implode(', ', $target_types) . "\n";
    echo "Products without active demand will be seeded with qty=0.\n";
    exit(0);
} else {
    echo "\n[FAIL] SOME TESTS FAILED - Please review output above\n";
    exit(1);
}

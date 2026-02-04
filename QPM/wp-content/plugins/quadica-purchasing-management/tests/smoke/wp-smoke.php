<?php
/**
 * Smoke Test - Basic Plugin Functionality Check
 *
 * Run via WP-CLI: wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/wp-smoke.php
 *
 * Purpose: Quick validation that plugin is active and core functionality is working
 */

if (!defined('ABSPATH')) {
    echo "Error: This script must be run through WP-CLI\n";
    exit(1);
}

echo "=== Quadica Purchasing Management - Smoke Test ===\n\n";

$tests_passed = 0;
$tests_failed = 0;

// Test 1: Plugin is active
echo "Test 1: Plugin Active Check\n";
if (is_plugin_active('quadica-purchasing-management/quadica-purchasing-management.php')) {
    echo "  ✓ Plugin is active\n";
    $tests_passed++;
} else {
    echo "  ✗ Plugin is NOT active\n";
    $tests_failed++;
}

// Test 2: Custom Post Types registered
echo "\nTest 2: Custom Post Types Registration\n";
$expected_cpts = [
    'quad_bom_template',
    'quad_order_bom',
    'quad_organization',
    'quad_po',
    'quad_po_candidate',
    'quad_required_sku',
    'quad_component',
    'quad_vendor_sku'
];

$registered_cpts = get_post_types(['_builtin' => false], 'names');
$qpm_cpts = array_filter($registered_cpts, function($cpt) {
    return strpos($cpt, 'quad_') === 0;
});

$missing_cpts = array_diff($expected_cpts, $qpm_cpts);

if (empty($missing_cpts)) {
    echo "  ✓ All " . count($expected_cpts) . " CPTs registered correctly\n";
    $tests_passed++;
} else {
    echo "  ✗ Missing CPTs: " . implode(', ', $missing_cpts) . "\n";
    echo "  ✓ Registered: " . count($qpm_cpts) . "/" . count($expected_cpts) . " CPTs\n";
    $tests_failed++;
}

// Test 3: Database tables exist
echo "\nTest 3: Database Tables\n";
global $wpdb;
$table_name = $wpdb->prefix . 'received_sku_log';
$table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name;

if ($table_exists) {
    echo "  ✓ Table '{$table_name}' exists\n";
    $tests_passed++;
} else {
    echo "  ✗ Table '{$table_name}' does not exist\n";
    $tests_failed++;
}

// Test 4: ACF field groups loaded
echo "\nTest 4: ACF Field Groups\n";
if (function_exists('acf_get_field_groups')) {
    $field_groups = acf_get_field_groups();
    $qpm_groups = array_filter($field_groups, function($group) {
        return strpos($group['title'], 'QPM') !== false ||
               strpos($group['title'], 'BOM') !== false ||
               strpos($group['title'], 'Organization') !== false ||
               strpos($group['title'], 'Purchase Order') !== false;
    });

    if (count($qpm_groups) > 0) {
        echo "  ✓ Found " . count($qpm_groups) . " QPM-related ACF field groups\n";
        $tests_passed++;
    } else {
        echo "  ✗ No QPM ACF field groups found\n";
        $tests_failed++;
    }
} else {
    echo "  ✗ ACF not available (function acf_get_field_groups does not exist)\n";
    $tests_failed++;
}

// Test 5: Main plugin class exists
echo "\nTest 5: Plugin Class Structure\n";
if (class_exists('Quadica\\PurchasingManagement\\Core\\Plugin')) {
    echo "  ✓ Main Plugin class exists\n";
    $tests_passed++;
} else {
    echo "  ✗ Main Plugin class not found\n";
    $tests_failed++;
}

// Test 6: WordPress version check
echo "\nTest 6: WordPress Version\n";
global $wp_version;
$min_version = '6.8';
if (version_compare($wp_version, $min_version, '>=')) {
    echo "  ✓ WordPress version {$wp_version} meets minimum requirement ({$min_version}+)\n";
    $tests_passed++;
} else {
    echo "  ✗ WordPress version {$wp_version} is below minimum requirement ({$min_version}+)\n";
    $tests_failed++;
}

// Test 7: WooCommerce active and version check
echo "\nTest 7: WooCommerce Dependency\n";
if (class_exists('WooCommerce')) {
    $wc_version = WC()->version;
    $min_wc_version = '9.9';
    if (version_compare($wc_version, $min_wc_version, '>=')) {
        echo "  ✓ WooCommerce version {$wc_version} meets minimum requirement ({$min_wc_version}+)\n";
        $tests_passed++;
    } else {
        echo "  ⚠ WooCommerce version {$wc_version} is below recommended ({$min_wc_version}+)\n";
        $tests_passed++;
    }
} else {
    echo "  ✗ WooCommerce is not active (required dependency)\n";
    $tests_failed++;
}

// Summary
echo "\n" . str_repeat("=", 50) . "\n";
echo "SMOKE TEST RESULTS\n";
echo str_repeat("=", 50) . "\n";
echo "Tests Passed: {$tests_passed}\n";
echo "Tests Failed: {$tests_failed}\n";
echo "Total Tests:  " . ($tests_passed + $tests_failed) . "\n";

if ($tests_failed === 0) {
    echo "\n✓ ALL SMOKE TESTS PASSED\n";
    exit(0);
} else {
    echo "\n✗ SOME TESTS FAILED - Please review output above\n";
    exit(1);
}

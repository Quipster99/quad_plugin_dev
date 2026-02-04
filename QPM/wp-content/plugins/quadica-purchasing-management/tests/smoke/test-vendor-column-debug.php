<?php
/**
 * Debug test for vendor column rendering
 *
 * Run via WP-CLI:
 * wp --path=/www/luxeonstarleds_546/public eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-vendor-column-debug.php
 *
 * @package QuadicaPurchasingManagement\Tests\Smoke
 */

// Ensure we're in WP-CLI context
if (!defined('WP_CLI') || !WP_CLI) {
    echo "Error: This script must be run via WP-CLI.\n";
    exit(1);
}

WP_CLI::line('Starting vendor column rendering debug test...');

$passed = 0;
$failed = 0;

// Test candidate ID
$test_candidate_id = 277065;

// Test 1: Check if candidate exists
$post = get_post($test_candidate_id);
if (!$post || $post->post_type !== 'quad_po_candidate') {
    WP_CLI::error("Candidate $test_candidate_id not found!", false);
    $failed++;
} else {
    WP_CLI::success("Candidate $test_candidate_id exists (SKU: " . get_field('our_sku', $test_candidate_id) . ")");
    $passed++;
}

// Test 2: Check stored API vendor meta
$stored_alias = get_post_meta($test_candidate_id, '_qpm_candidate_api_vendor', true);
if ($stored_alias === 'mouser') {
    WP_CLI::success("Stored API vendor alias is 'mouser'");
    $passed++;
} else {
    WP_CLI::error("Expected stored alias 'mouser', got: '" . $stored_alias . "'", false);
    $failed++;
}

// Test 3: Check vendor field value
$vendor_value = get_field('vendor', $test_candidate_id);
WP_CLI::line("Vendor field value: " . var_export($vendor_value, true));

// Test 4: Check if PurchaseOrderAdmin instance exists
$plugin = \QuadicaPurchasingManagement\Core\Plugin::get_instance();
if ($plugin) {
    WP_CLI::success("Plugin instance exists");
    $passed++;
} else {
    WP_CLI::error("Plugin instance not found", false);
    $failed++;
}

// Test 5: Check if admin hooks are registered
global $wp_filter;
$hook_name = 'manage_quad_po_candidate_posts_custom_column';
$found_vendor_column_callback = false;

if (isset($wp_filter[$hook_name])) {
    foreach ($wp_filter[$hook_name]->callbacks as $priority => $callbacks) {
        foreach ($callbacks as $callback) {
            if (is_array($callback['function']) &&
                is_object($callback['function'][0]) &&
                method_exists($callback['function'][0], 'render_candidate_vendor_column')) {
                $found_vendor_column_callback = true;
                WP_CLI::success("Found render_candidate_vendor_column callback at priority $priority");
                $passed++;
                break 2;
            }
        }
    }
}

if (!$found_vendor_column_callback) {
    WP_CLI::error("render_candidate_vendor_column callback not found", false);
    $failed++;
}

// Test 6: Manually trigger the column rendering to see output
WP_CLI::line('');
WP_CLI::line('Attempting to simulate vendor column rendering...');

// Get the PurchaseOrderAdmin instance from the hook
if (isset($wp_filter[$hook_name]->callbacks[5])) {
    foreach ($wp_filter[$hook_name]->callbacks[5] as $callback) {
        if (is_array($callback['function']) &&
            is_object($callback['function'][0]) &&
            method_exists($callback['function'][0], 'render_candidate_vendor_column')) {

            $admin_instance = $callback['function'][0];

            // Start output buffering to capture what the method outputs
            ob_start();

            // Call the method with 'vendor' column
            $admin_instance->render_candidate_vendor_column('vendor', $test_candidate_id);

            $output = ob_get_clean();

            WP_CLI::line('Vendor column output for candidate ' . $test_candidate_id . ':');
            WP_CLI::line('---');
            WP_CLI::line($output);
            WP_CLI::line('---');

            // Check if button HTML is in the output
            if (strpos($output, 'qpm-compare-vendors-button') !== false) {
                WP_CLI::success('Button HTML found in output!');
                $passed++;
            } else {
                WP_CLI::error('Button HTML NOT found in output', false);
                $failed++;
            }

            break;
        }
    }
}

// Test 7: Check ACF field configuration
if (function_exists('acf_get_field')) {
    $vendor_field = acf_get_field('field_candidate_vendor');
    if ($vendor_field) {
        WP_CLI::line('ACF Vendor field configuration:');
        WP_CLI::line('  Key: ' . $vendor_field['key']);
        WP_CLI::line('  Name: ' . $vendor_field['name']);
        WP_CLI::line('  Type: ' . $vendor_field['type']);
        $passed++;
    } else {
        WP_CLI::error('ACF vendor field not found', false);
        $failed++;
    }
} else {
    WP_CLI::error('ACF functions not available', false);
    $failed++;
}

// Summary
WP_CLI::line('');
WP_CLI::line('Test Results:');
WP_CLI::line("  Passed: $passed");
WP_CLI::line("  Failed: $failed");

if ($failed > 0) {
    WP_CLI::error("$failed test(s) failed!");
} else {
    WP_CLI::success('All debug tests passed!');
}

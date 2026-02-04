<?php
/**
 * Test Vendor Column with Admin Columns Pro
 *
 * Simulates the full column rendering pipeline including ACP
 * Usage: wp eval-file test_vendor_column_with_acp.php
 */

echo "=== Testing Vendor Column with Admin Columns Pro ===" . PHP_EOL . PHP_EOL;

// Get candidates with vendors
$candidates = get_posts([
    'post_type' => 'quad_po_candidate',
    'posts_per_page' => 5,
    'post_status' => 'publish',
]);

if (empty($candidates)) {
    echo "No candidates found" . PHP_EOL;
    exit;
}

$tested = 0;
foreach ($candidates as $candidate) {
    $vendor = get_field('vendor', $candidate->ID);
    if (empty($vendor)) {
        continue;
    }

    echo "Candidate ID: {$candidate->ID}" . PHP_EOL;
    echo "Vendor: '$vendor'" . PHP_EOL;

    // Test 1: Check if ACP filter is registered
    global $wp_filter;
    if (isset($wp_filter['ac/column/value'])) {
        echo "✓ ac/column/value filter is registered" . PHP_EOL;

        // Check if our filter is there
        $found = false;
        foreach ($wp_filter['ac/column/value']->callbacks as $priority => $callbacks) {
            foreach ($callbacks as $callback) {
                if (is_array($callback['function'])
                    && is_object($callback['function'][0])
                    && get_class($callback['function'][0]) === 'QuadicaPurchasingManagement\\Modules\\Purchasing\\Admin\\PurchaseOrderAdmin'
                    && $callback['function'][1] === 'disable_acp_vendor_column_for_candidates') {
                    $found = true;
                    echo "✓ Our ACP filter is registered at priority $priority" . PHP_EOL;
                    break 2;
                }
            }
        }

        if (!$found) {
            echo "✗ Our ACP filter NOT found!" . PHP_EOL;
        }
    } else {
        echo "⚠️  ac/column/value filter not registered (ACP might not be active)" . PHP_EOL;
    }

    // Test 2: Simulate column rendering with the hash column ID
    echo "Rendering column with ID '110fbb0a85e354'..." . PHP_EOL;
    ob_start();
    do_action('manage_quad_po_candidate_posts_custom_column', '110fbb0a85e354', $candidate->ID);
    $custom_output = ob_get_clean();

    echo "Custom render output: " . trim($custom_output) . PHP_EOL;

    // Test 3: Test the ACP filter directly if ACP is available
    if (class_exists('AC\Column')) {
        echo "Testing ACP filter..." . PHP_EOL;

        // Create a mock column object
        $mock_column = new stdClass();
        $mock_column->name = 'field_candidate_vendor';

        // Apply the filter
        $acp_value = apply_filters('ac/column/value', $vendor, $candidate->ID, $mock_column);

        echo "ACP filter result: '$acp_value'" . PHP_EOL;

        if ($acp_value === '') {
            echo "✓ ACP filter returned empty string (correct)" . PHP_EOL;
        } else {
            echo "✗ ACP filter returned value (should be empty!)" . PHP_EOL;
        }
    } else {
        echo "⚠️  Admin Columns Pro classes not available" . PHP_EOL;
    }

    // Check for duplication in combined output
    $vendor_count = substr_count($custom_output, $vendor);
    echo "Vendor appears $vendor_count time(s) in custom output" . PHP_EOL;

    if ($vendor_count === 1) {
        echo "✓ PASS" . PHP_EOL;
    } elseif ($vendor_count > 1) {
        echo "✗ FAIL: Duplication detected" . PHP_EOL;
    }

    echo PHP_EOL . str_repeat('-', 60) . PHP_EOL . PHP_EOL;

    $tested++;
    if ($tested >= 3) {
        break;
    }
}

if ($tested === 0) {
    echo "No candidates with vendor values for testing" . PHP_EOL;
}

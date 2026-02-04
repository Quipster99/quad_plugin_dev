<?php
/**
 * Test Vendor Column Fix
 *
 * Verify that vendor column only displays once
 * Usage: wp eval-file test_vendor_column_fix.php
 */

echo "=== Testing Vendor Column Rendering ===" . PHP_EOL . PHP_EOL;

// Get a candidate with a vendor value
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

    echo "Testing Candidate ID: {$candidate->ID}" . PHP_EOL;
    echo "Vendor value: '$vendor'" . PHP_EOL;

    // Simulate the column rendering
    ob_start();
    do_action('manage_quad_po_candidate_posts_custom_column', '110fbb0a85e354', $candidate->ID);
    $output = ob_get_clean();

    // Count occurrences
    $vendor_count = substr_count($output, $vendor);

    echo "Output: $output" . PHP_EOL;
    echo "Vendor appears: $vendor_count time(s)" . PHP_EOL;

    if ($vendor_count === 1) {
        echo "✓ PASS: Vendor displayed exactly once" . PHP_EOL;
    } elseif ($vendor_count > 1) {
        echo "✗ FAIL: Vendor duplicated!" . PHP_EOL;
    } else {
        echo "⚠️  WARNING: Vendor not found in output" . PHP_EOL;
    }

    echo PHP_EOL;
    $tested++;

    if ($tested >= 3) {
        break;
    }
}

if ($tested === 0) {
    echo "No candidates with vendor values found for testing" . PHP_EOL;
}

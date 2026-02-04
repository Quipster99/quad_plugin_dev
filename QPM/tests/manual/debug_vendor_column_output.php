<?php
/**
 * Debug Vendor Column Output
 *
 * Capture actual HTML output in the vendor column
 * Usage: wp eval-file debug_vendor_column_output.php
 */

// Get a candidate with a vendor value
$candidates = get_posts([
    'post_type' => 'quad_po_candidate',
    'posts_per_page' => 20,
    'post_status' => 'publish',
    'meta_query' => [
        [
            'key' => '_qpm_candidate_vendor',
            'compare' => 'EXISTS',
        ],
    ],
]);

if (empty($candidates)) {
    echo "No candidates with vendor found" . PHP_EOL;
    exit;
}

$candidate = $candidates[0];
$vendor = get_post_meta($candidate->ID, '_qpm_candidate_vendor', true);

echo "Testing candidate ID: {$candidate->ID}" . PHP_EOL;
echo "Vendor value: '$vendor'" . PHP_EOL . PHP_EOL;

// Simulate the column rendering
echo "=== Simulating column render ===" . PHP_EOL;

// Capture output
ob_start();

// Trigger the action
do_action('manage_quad_po_candidate_posts_custom_column', 'vendor', $candidate->ID);

$output = ob_get_clean();

echo "Captured output:" . PHP_EOL;
echo "---" . PHP_EOL;
echo $output . PHP_EOL;
echo "---" . PHP_EOL;

// Check length and look for duplication
$vendor_count = substr_count($output, $vendor);
echo PHP_EOL . "Vendor string '$vendor' appears $vendor_count time(s) in output" . PHP_EOL;

if ($vendor_count > 1) {
    echo "⚠️  DUPLICATION DETECTED!" . PHP_EOL;
} else {
    echo "✓ No duplication detected" . PHP_EOL;
}

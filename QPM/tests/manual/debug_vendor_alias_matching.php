<?php
/**
 * Debug Vendor Alias Matching
 *
 * Check if vendor names are being matched to API aliases
 * Usage: wp eval-file debug_vendor_alias_matching.php
 */

echo "=== Debug Vendor Alias Matching ===" . PHP_EOL . PHP_EOL;

// Get candidates with vendor values
$candidates = get_posts([
    'post_type' => 'quad_po_candidate',
    'posts_per_page' => 10,
    'post_status' => 'publish',
]);

if (empty($candidates)) {
    echo "No candidates found" . PHP_EOL;
    exit;
}

echo "Testing vendor alias matching:" . PHP_EOL . PHP_EOL;

foreach ($candidates as $candidate) {
    $vendor = get_field('vendor', $candidate->ID);

    if (empty($vendor)) {
        continue;
    }

    $stored_alias = get_post_meta($candidate->ID, '_qpm_candidate_api_vendor', true);
    $manual_selection_at = get_post_meta($candidate->ID, '_qpm_candidate_vendor_selected_at', true);

    echo "Candidate ID: {$candidate->ID}" . PHP_EOL;
    echo "  Vendor field: '$vendor'" . PHP_EOL;
    echo "  Stored alias: '$stored_alias'" . PHP_EOL;
    echo "  Manual selection timestamp: " . ($manual_selection_at ? date('Y-m-d H:i:s', $manual_selection_at) : 'none') . PHP_EOL;

    // Test the matching function
    // Since we can't access the private method directly, let's replicate the logic
    $vendor_string = trim((string) $vendor);
    $needle = strtolower($vendor_string);

    $api_vendors = [
        [
            'value' => 'digikey',
            'aliases' => ['digikey', 'digi-key'],
        ],
        [
            'value' => 'mouser',
            'aliases' => ['mouser'],
        ],
        [
            'value' => 'future',
            'aliases' => ['future', 'future electronics'],
        ],
    ];

    $matched_alias = '';
    foreach ($api_vendors as $definition) {
        foreach ($definition['aliases'] as $alias) {
            if (strpos($needle, strtolower($alias)) !== false) {
                $matched_alias = $definition['value'];
                break 2;
            }
        }
    }

    echo "  Computed alias: '$matched_alias'" . PHP_EOL;

    if ($matched_alias !== '') {
        echo "  ✓ Should show Compare Vendors button" . PHP_EOL;
    } else {
        echo "  ✗ No API vendor match - button won't show" . PHP_EOL;
    }

    echo PHP_EOL;
}

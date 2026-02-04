<?php
/**
 * Find Candidates with API Vendors
 *
 * Usage: wp eval-file find_api_vendors.php
 */

echo "=== Finding Candidates with API Vendors ===" . PHP_EOL . PHP_EOL;

// Search for candidates with API vendor aliases stored
$candidates_with_alias = get_posts([
    'post_type' => 'quad_po_candidate',
    'posts_per_page' => 50,
    'post_status' => 'publish',
    'meta_query' => [
        [
            'key' => '_qpm_candidate_api_vendor',
            'compare' => 'EXISTS',
        ],
    ],
]);

echo "Candidates with _qpm_candidate_api_vendor meta:" . PHP_EOL;
if (empty($candidates_with_alias)) {
    echo "  None found" . PHP_EOL;
} else {
    foreach ($candidates_with_alias as $candidate) {
        $vendor = get_field('vendor', $candidate->ID);
        $alias = get_post_meta($candidate->ID, '_qpm_candidate_api_vendor', true);
        if ($alias) {
            echo "  ID {$candidate->ID}: vendor='$vendor', alias='$alias'" . PHP_EOL;
        }
    }
}

echo PHP_EOL;

// Also search by vendor field content
$all_candidates = get_posts([
    'post_type' => 'quad_po_candidate',
    'posts_per_page' => 100,
    'post_status' => 'publish',
]);

echo "Searching all candidates for API vendor names:" . PHP_EOL;
$found = 0;
foreach ($all_candidates as $candidate) {
    $vendor = get_field('vendor', $candidate->ID);
    if (empty($vendor)) {
        continue;
    }

    $vendor_lower = strtolower($vendor);
    if (strpos($vendor_lower, 'digikey') !== false ||
        strpos($vendor_lower, 'digi-key') !== false ||
        strpos($vendor_lower, 'mouser') !== false ||
        strpos($vendor_lower, 'future') !== false) {

        echo "  ID {$candidate->ID}: '$vendor'" . PHP_EOL;
        $found++;
    }
}

if ($found === 0) {
    echo "  None found" . PHP_EOL;
}

<?php
/**
 * Test script to check vendor comparison button rendering logic
 *
 * This script creates a test PO candidate with API vendor offers to verify
 * that the "Compare Vendors" button appears correctly in the list table.
 */

// Find or create a test candidate with API vendor offers
$test_candidate_id = null;

// Check if test candidate already exists
$existing = get_posts([
    'post_type' => 'quad_po_candidate',
    'meta_query' => [
        [
            'key' => '_test_vendor_button',
            'value' => '1',
        ],
    ],
    'posts_per_page' => 1,
]);

if (!empty($existing)) {
    $test_candidate_id = $existing[0]->ID;
    echo "Found existing test candidate: {$test_candidate_id}\n";
} else {
    // Create new test candidate
    $test_candidate_id = wp_insert_post([
        'post_type' => 'quad_po_candidate',
        'post_title' => 'Test Vendor Button Rendering',
        'post_status' => 'publish',
    ]);

    if (is_wp_error($test_candidate_id)) {
        echo "ERROR: Failed to create test candidate\n";
        exit(1);
    }

    echo "Created new test candidate: {$test_candidate_id}\n";

    // Mark as test candidate
    update_post_meta($test_candidate_id, '_test_vendor_button', '1');
}

// Create mock vendor offers with API vendors
$mock_offers = [
    [
        'vendor' => 'digikey',
        'sku' => 'TEST-DIGI-001',
        'unit_price' => 1.50,
        'quantity_available' => 100,
        'lead_time_days' => 5,
        'score' => 85,
    ],
    [
        'vendor' => 'mouser',
        'sku' => 'TEST-MOUS-001',
        'unit_price' => 1.75,
        'quantity_available' => 50,
        'lead_time_days' => 7,
        'score' => 70,
    ],
    [
        'vendor' => 'future',
        'sku' => 'TEST-FUTR-001',
        'unit_price' => 1.60,
        'quantity_available' => 75,
        'lead_time_days' => 10,
        'score' => 65,
    ],
];

// Set candidate items with offers
$candidate_items = [
    [
        'sku' => 'TEST-SKU-001',
        'required_quantity' => 10,
        'priority' => 50,
        'po_candidate_id' => $test_candidate_id,
        'offers' => $mock_offers,
        'vendor' => 'digikey', // Selected vendor
        'vendor_sku' => 'TEST-DIGI-001',
        'product_description' => 'Test Product for Vendor Button Rendering',
        'include_on_po' => false,
        'vendor_price' => 1.50,
        'line_total' => 15.00,
    ],
];

update_post_meta($test_candidate_id, '_qpm_candidate_items', $candidate_items);
update_post_meta($test_candidate_id, '_qpm_candidate_vendor', 'digikey');
update_post_meta($test_candidate_id, '_qpm_candidate_sku', 'TEST-SKU-001');

// Also set ACF fields
update_field('vendor', 'digikey', $test_candidate_id);
update_field('field_candidates_our_sku', 'TEST-SKU-001', $test_candidate_id);
update_field('field_candidates_vendor_sku', 'TEST-DIGI-001', $test_candidate_id);
update_field('field_candidate_product_description', 'Test Product for Vendor Button Rendering', $test_candidate_id);
update_field('field_candidates_reorder_qty', 10, $test_candidate_id);
update_field('field_candidate_vendor_price', 1.50, $test_candidate_id);
update_field('field_candidate_line_total', 15.00, $test_candidate_id);

echo "\n=== Test Candidate Created ===\n";
echo "ID: {$test_candidate_id}\n";
echo "Edit URL: " . admin_url("post.php?post={$test_candidate_id}&action=edit") . "\n";
echo "List URL: " . admin_url("edit.php?post_type=quad_po_candidate") . "\n";

echo "\n=== Vendor Column Rendering Test ===\n";

// Test the vendor matching logic
$vendor_value = get_field('vendor', $test_candidate_id);
echo "ACF vendor field: " . var_export($vendor_value, true) . "\n";

// Test meta value
$meta_vendor = get_post_meta($test_candidate_id, '_qpm_candidate_vendor', true);
echo "Meta vendor value: {$meta_vendor}\n";

// Test items/offers
$items = get_post_meta($test_candidate_id, '_qpm_candidate_items', true);
echo "Offers count: " . count($items[0]['offers'] ?? []) . "\n";

if (!empty($items[0]['offers'])) {
    echo "First offer vendor: " . ($items[0]['offers'][0]['vendor'] ?? 'N/A') . "\n";
}

echo "\n=== Expected Behavior ===\n";
echo "1. The vendor column should display: digikey\n";
echo "2. The span should have: data-qpm-api-vendor=\"digikey\"\n";
echo "3. The JavaScript should inject a 'Compare Vendors' button\n";
echo "4. Clicking the button should open the vendor comparison modal\n";

echo "\n=== Next Steps ===\n";
echo "1. Visit the candidate list page in your browser\n";
echo "2. Look for the test candidate in the list\n";
echo "3. Check if the 'Compare Vendors' button appears in the vendor column\n";
echo "4. Open browser console to check for JavaScript errors\n";
echo "5. Verify data-qpm-api-vendor attribute is set correctly\n";

echo "\nDONE\n";

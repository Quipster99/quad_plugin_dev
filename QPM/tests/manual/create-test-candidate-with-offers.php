<?php
/**
 * Create test PO candidate with vendor offers for modal testing
 */

// Check if test candidate already exists
$existing = get_posts([
    'post_type' => 'quad_po_candidate',
    'meta_key' => '_qpm_test_modal_candidate',
    'meta_value' => '1',
    'posts_per_page' => 1,
]);

if (!empty($existing)) {
    $test_id = $existing[0]->ID;
    echo "Found existing test candidate: {$test_id}\n";

    // Delete it and recreate
    wp_delete_post($test_id, true);
    echo "Deleted existing test candidate\n";
}

// Create new test candidate
$test_id = wp_insert_post([
    'post_type' => 'quad_po_candidate',
    'post_title' => 'TEST MODAL - Resistor 10K',
    'post_status' => 'publish',
]);

if (is_wp_error($test_id)) {
    echo "ERROR: Failed to create test candidate\n";
    exit(1);
}

echo "Created test candidate: {$test_id}\n";

// Mark as test
update_post_meta($test_id, '_qpm_test_modal_candidate', '1');

// Create mock vendor offers with complete data
$mock_offers = [
    [
        'vendor' => 'digikey',
        'sku' => 'RES-10K-DIGI',
        'part_number' => 'RES-10K-DIGI',
        'unit_price' => 0.15,
        'quantity_available' => 5000,
        'lead_time_days' => 3,
        'score' => 90,
    ],
    [
        'vendor' => 'mouser',
        'sku' => 'RES-10K-MOUS',
        'part_number' => 'RES-10K-MOUS',
        'unit_price' => 0.18,
        'quantity_available' => 3000,
        'lead_time_days' => 5,
        'score' => 75,
    ],
    [
        'vendor' => 'future',
        'sku' => 'RES-10K-FUTR',
        'part_number' => 'RES-10K-FUTR',
        'unit_price' => 0.12,
        'quantity_available' => 10000,
        'lead_time_days' => 7,
        'score' => 85,
    ],
];

// Set candidate items with offers
$candidate_items = [
    [
        'sku' => 'RES-10K-OHM',
        'required_quantity' => 100,
        'priority' => 75,
        'po_candidate_id' => $test_id,
        'offers' => $mock_offers,
        'vendor' => 'digikey', // Auto-selected
        'vendor_sku' => 'RES-10K-DIGI',
        'product_description' => '10K Ohm Resistor 1/4W 1%',
        'include_on_po' => false,
        'vendor_price' => 0.15,
        'line_total' => 15.00,
    ],
];

update_post_meta($test_id, '_qpm_candidate_items', $candidate_items);
update_post_meta($test_id, '_qpm_candidate_vendor', 'digikey');
update_post_meta($test_id, '_qpm_candidate_sku', 'RES-10K-OHM');

// Update ACF fields
if (function_exists('update_field')) {
    update_field('vendor', 'digikey', $test_id);
    update_field('field_candidates_our_sku', 'RES-10K-OHM', $test_id);
    update_field('field_candidates_vendor_sku', 'RES-10K-DIGI', $test_id);
    update_field('field_candidate_product_description', '10K Ohm Resistor 1/4W 1%', $test_id);
    update_field('field_candidates_reorder_qty', 100, $test_id);
    update_field('field_candidate_vendor_price', 0.15, $test_id);
    update_field('field_candidate_line_total', 15.00, $test_id);
}

echo "\n✅ Test candidate created successfully!\n\n";
echo "ID: {$test_id}\n";
echo "Title: TEST MODAL - Resistor 10K\n";
echo "SKU: RES-10K-OHM\n";
echo "Vendor: digikey (auto-selected)\n";
echo "Offers: 3 (digikey, mouser, future)\n";
echo "\n";
echo "Edit URL: " . admin_url("post.php?post={$test_id}&action=edit") . "\n";
echo "List URL: " . admin_url("edit.php?post_type=quad_po_candidate") . "\n";
echo "\nThe 'Compare Vendors' button should appear in the vendor column for this candidate.\n";

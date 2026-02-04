<?php
/**
 * Test: Verify Compare Vendors button shows for candidates with API vendors
 * (without requiring offers array)
 */

echo "=== Testing API Vendor Button Rendering ===\n\n";

// Test 1: Create candidate with DigiKey vendor
$test1_id = wp_insert_post([
    'post_type' => 'quad_po_candidate',
    'post_title' => 'Test DigiKey Vendor',
    'post_status' => 'publish',
]);

if (!is_wp_error($test1_id)) {
    update_post_meta($test1_id, '_qpm_candidate_vendor', 'digikey');
    update_post_meta($test1_id, '_qpm_candidate_sku', 'TEST-DK-001');
    update_field('vendor', 'digikey', $test1_id);
    update_field('field_candidates_our_sku', 'TEST-DK-001', $test1_id);

    echo "✓ Test 1: Created candidate {$test1_id} with vendor='digikey'\n";
    echo "  Expected: Button SHOULD appear\n\n";
}

// Test 2: Create candidate with Mouser vendor
$test2_id = wp_insert_post([
    'post_type' => 'quad_po_candidate',
    'post_title' => 'Test Mouser Vendor',
    'post_status' => 'publish',
]);

if (!is_wp_error($test2_id)) {
    update_post_meta($test2_id, '_qpm_candidate_vendor', 'mouser');
    update_post_meta($test2_id, '_qpm_candidate_sku', 'TEST-MS-001');
    update_field('vendor', 'mouser', $test2_id);
    update_field('field_candidates_our_sku', 'TEST-MS-001', $test2_id);

    echo "✓ Test 2: Created candidate {$test2_id} with vendor='mouser'\n";
    echo "  Expected: Button SHOULD appear\n\n";
}

// Test 3: Create candidate with Future Electronics vendor
$test3_id = wp_insert_post([
    'post_type' => 'quad_po_candidate',
    'post_title' => 'Test Future Vendor',
    'post_status' => 'publish',
]);

if (!is_wp_error($test3_id)) {
    update_post_meta($test3_id, '_qpm_candidate_vendor', 'future');
    update_post_meta($test3_id, '_qpm_candidate_sku', 'TEST-FT-001');
    update_field('vendor', 'future', $test3_id);
    update_field('field_candidates_our_sku', 'TEST-FT-001', $test3_id);

    echo "✓ Test 3: Created candidate {$test3_id} with vendor='future'\n";
    echo "  Expected: Button SHOULD appear\n\n";
}

// Test 4: Create candidate with manual vendor
$test4_id = wp_insert_post([
    'post_type' => 'quad_po_candidate',
    'post_title' => 'Test Manual Vendor',
    'post_status' => 'publish',
]);

if (!is_wp_error($test4_id)) {
    update_post_meta($test4_id, '_qpm_candidate_vendor', 'manual');
    update_post_meta($test4_id, '_qpm_candidate_sku', 'TEST-MN-001');
    update_field('vendor', 'manual', $test4_id);
    update_field('field_candidates_our_sku', 'TEST-MN-001', $test4_id);

    echo "✓ Test 4: Created candidate {$test4_id} with vendor='manual'\n";
    echo "  Expected: Button should NOT appear\n\n";
}

// Test 5: Create candidate with non-API vendor
$test5_id = wp_insert_post([
    'post_type' => 'quad_po_candidate',
    'post_title' => 'Test Custom Vendor',
    'post_status' => 'publish',
]);

if (!is_wp_error($test5_id)) {
    update_post_meta($test5_id, '_qpm_candidate_vendor', 'ADURA LED Solutions');
    update_post_meta($test5_id, '_qpm_candidate_sku', 'TEST-AD-001');
    update_field('vendor', 'ADURA LED Solutions', $test5_id);
    update_field('field_candidates_our_sku', 'TEST-AD-001', $test5_id);

    echo "✓ Test 5: Created candidate {$test5_id} with vendor='ADURA LED Solutions'\n";
    echo "  Expected: Button should NOT appear\n\n";
}

echo "=== Summary ===\n";
echo "Created 5 test candidates:\n";
echo "  - 3 with API vendors (digikey, mouser, future) → button SHOULD show\n";
echo "  - 2 with non-API vendors (manual, ADURA) → button should NOT show\n\n";

echo "Visit: " . admin_url('edit.php?post_type=quad_po_candidate') . "\n\n";

echo "✓ Test complete - Check the candidate list page in your browser\n";

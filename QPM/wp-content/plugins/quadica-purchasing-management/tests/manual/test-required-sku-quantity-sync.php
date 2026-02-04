<?php
/**
 * Test Required SKU Quantity Sync
 *
 * This script tests the sync between ACF quantity field and _qpm_required_quantity meta.
 *
 * Run via WP-CLI:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/test-required-sku-quantity-sync.php
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    die( 'This script must be run via WP-CLI' );
}

echo "=== Testing Required SKU Quantity Sync ===\n\n";

// Find a test Required SKU
$test_skus = get_posts( [
    'post_type'      => 'quad_required_sku',
    'posts_per_page' => 1,
    'post_status'    => 'publish',
    'fields'         => 'ids',
] );

if ( empty( $test_skus ) ) {
    echo "❌ No Required SKUs found to test\n";
    exit;
}

$test_id = $test_skus[0];
$sku = get_post_meta( $test_id, 'sku', true );

echo "Test SKU ID: $test_id\n";
echo "SKU: $sku\n\n";

// Get current values
$quantity_acf = get_post_meta( $test_id, 'quantity', true );
$quantity_internal = get_post_meta( $test_id, '_qpm_required_quantity', true );

echo "BEFORE UPDATE:\n";
echo "  quantity (ACF): $quantity_acf\n";
echo "  _qpm_required_quantity: $quantity_internal\n\n";

// Simulate an admin edit by updating the ACF field
$new_quantity = intval( $quantity_acf ) + 100;

echo "Updating ACF quantity to: $new_quantity\n\n";

// Update the ACF field
update_post_meta( $test_id, 'quantity', $new_quantity );

// Manually trigger the sync hook (simulating ACF save)
$_POST['acf'] = true; // Simulate ACF form submission
do_action( 'acf/save_post', $test_id );
unset( $_POST['acf'] );

// Get values after sync
$quantity_acf_after = get_post_meta( $test_id, 'quantity', true );
$quantity_internal_after = get_post_meta( $test_id, '_qpm_required_quantity', true );

echo "AFTER UPDATE:\n";
echo "  quantity (ACF): $quantity_acf_after\n";
echo "  _qpm_required_quantity: $quantity_internal_after\n\n";

// Verify sync worked
if ( intval( $quantity_acf_after ) === intval( $quantity_internal_after ) ) {
    echo "✅ SUCCESS: Quantity fields are in sync!\n";
} else {
    echo "❌ FAILED: Quantity fields are NOT in sync\n";
    echo "   Expected _qpm_required_quantity to be: $quantity_acf_after\n";
    echo "   Got: $quantity_internal_after\n";
}

echo "\n=== Testing PO Candidate Rebuild ===\n\n";

// Rebuild candidates to see if new quantity is picked up
echo "Rebuilding PO candidates from backlog...\n";

// Get the purchasing module and trigger rebuild
$container = \QuadicaPurchasingManagement\Container::get_instance();
$purchasing_module = $container->get( 'purchasing_module' );

if ( method_exists( $purchasing_module, 'get_po_manager' ) ) {
    $po_manager = $purchasing_module->get_po_manager();
    $po_manager->rebuild_from_backlog( 'cli_test' );
    echo "✅ Rebuild completed\n\n";
} else {
    echo "⚠️  Could not access PO manager\n\n";
}

// Check if candidate was updated
$candidate_id = get_post_meta( $test_id, '_qpm_po_candidate_id', true );

if ( $candidate_id ) {
    echo "Checking PO Candidate #$candidate_id...\n";

    $candidate_qty = get_post_meta( $candidate_id, 'required_quantity', true );

    echo "  Candidate required_quantity: $candidate_qty\n";

    if ( intval( $candidate_qty ) === intval( $new_quantity ) ) {
        echo "  ✅ SUCCESS: Candidate has updated quantity!\n";
    } else {
        echo "  ⚠️  WARNING: Candidate quantity doesn't match Required SKU\n";
        echo "     Expected: $new_quantity\n";
        echo "     Got: $candidate_qty\n";
    }
} else {
    echo "⚠️  No PO candidate linked to this Required SKU\n";
}

echo "\n=== Test Complete ===\n";
echo "Reverting test changes...\n";

// Revert the test change
update_post_meta( $test_id, 'quantity', $quantity_acf );
update_post_meta( $test_id, '_qpm_required_quantity', $quantity_internal );

echo "✅ Reverted\n";

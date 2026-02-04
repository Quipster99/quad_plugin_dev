<?php
/**
 * Reproduction test for PO deletion issue
 * Creates a test PO with 1 SKU, then removes it to reproduce the bug
 *
 * Run via WP-CLI:
 * wp --path=/www/luxeonstarleds_546/public eval-file /www/luxeonstarleds_546/public/wp-content/plugins/quadica-purchasing-management/tests/smoke/test-po-deletion-reproduce.php
 *
 * @package QuadicaPurchasingManagement\Tests\Smoke
 */

// Ensure we're in WP-CLI context
if (!defined('WP_CLI') || !WP_CLI) {
    echo "Error: This script must be run via WP-CLI.\n";
    exit(1);
}

WP_CLI::line('=== Reproducing PO Deletion Bug ===');

$test_sku = 'TEST-PO-DELETE-' . time();

// Step 1: Create a Required SKU entry
WP_CLI::line('');
WP_CLI::line('Step 1: Creating Required SKU entry...');

$required_sku_id = wp_insert_post(array(
    'post_type' => 'quad_required_sku',
    'post_status' => 'publish',
    'post_title' => $test_sku,
));

if (!$required_sku_id) {
    WP_CLI::error('Failed to create Required SKU');
    exit(1);
}

update_field('sku', $test_sku, $required_sku_id);
update_field('quantity', 500, $required_sku_id);

WP_CLI::success("Created Required SKU #$required_sku_id with qty 500");

// Step 2: Create a test PO with this SKU
WP_CLI::line('');
WP_CLI::line('Step 2: Creating test PO...');

$po_id = wp_insert_post(array(
    'post_type' => 'quad_purchase_order',
    'post_status' => 'publish',
    'post_title' => 'Test PO - ' . date('Y-m-d H:i:s'),
));

if (!$po_id) {
    WP_CLI::error('Failed to create PO');
    exit(1);
}

// Add PO metadata
update_field('po', '999999', $po_id);
update_field('vendor', 'Test Vendor', $po_id);

// Add SKU row
$sku_row = array(
    array(
        'sku' => $test_sku,
        'product_description' => 'Test Product',
        'order_qty' => 500,
        'vendor_price' => 1.00,
        'line_total' => 500.00,
    )
);

update_field('skus', $sku_row, $po_id);

WP_CLI::success("Created test PO #$po_id");

// Step 3: Verify the SKU was removed from backlog
WP_CLI::line('');
WP_CLI::line('Step 3: Checking backlog after PO creation...');

$check_query = new WP_Query(array(
    'post_type' => 'quad_required_sku',
    'post_status' => 'publish',
    'meta_query' => array(
        array(
            'key' => 'sku',
            'value' => $test_sku,
            'compare' => '='
        )
    )
));

$remaining_qty = 0;
if ($check_query->have_posts()) {
    $check_query->the_post();
    $remaining_qty = (int) get_field('quantity', get_the_ID());
    wp_reset_postdata();
}

WP_CLI::line("Backlog quantity: $remaining_qty");

if ($remaining_qty === 0) {
    WP_CLI::success('Backlog correctly reduced to 0');
} else {
    WP_CLI::warning("Expected 0, got $remaining_qty");
}

// Step 4: Now simulate removing the last SKU row
WP_CLI::line('');
WP_CLI::line('Step 4: Removing last SKU row from PO...');

// Clear the ACF field (this is what happens when user removes all rows)
update_field('skus', array(), $po_id);

// Give hooks time to fire
sleep(1);

// Step 5: Check what happened
WP_CLI::line('');
WP_CLI::line('Step 5: Checking results...');

// Check PO status
$po_post = get_post($po_id);
if (!$po_post) {
    WP_CLI::success('PO was deleted (expected behavior)');
    $po_deleted = true;
} else {
    WP_CLI::warning("PO still exists with status: {$po_post->post_status}");
    WP_CLI::line("  - Expected: Post to be force deleted");
    WP_CLI::line("  - Actual: Post status is {$po_post->post_status}");
    $po_deleted = false;
}

// Check if SKU returned to backlog
$backlog_query = new WP_Query(array(
    'post_type' => 'quad_required_sku',
    'post_status' => 'publish',
    'meta_query' => array(
        array(
            'key' => 'sku',
            'value' => $test_sku,
            'compare' => '='
        )
    )
));

$backlog_qty = 0;
if ($backlog_query->have_posts()) {
    $backlog_query->the_post();
    $backlog_qty = (int) get_field('quantity', get_the_ID());
    wp_reset_postdata();
}

WP_CLI::line('');
WP_CLI::line("Backlog quantity after deletion: $backlog_qty");

if ($backlog_qty === 500) {
    WP_CLI::success('SKU correctly returned to backlog');
} else {
    WP_CLI::error("Expected 500, got $backlog_qty (BUG REPRODUCED!)", false);
}

// Step 6: Check legacy meta
if (!$po_deleted) {
    WP_CLI::line('');
    WP_CLI::line('Step 6: Checking data sources...');

    $acf_skus = get_field('skus', $po_id, false);
    $legacy_meta = get_post_meta($po_id, '_qpm_po_items', true);

    WP_CLI::line('ACF skus field:');
    WP_CLI::line('  Type: ' . gettype($acf_skus));
    WP_CLI::line('  Count: ' . (is_array($acf_skus) ? count($acf_skus) : 0));

    WP_CLI::line('Legacy _qpm_po_items meta:');
    WP_CLI::line('  Type: ' . gettype($legacy_meta));
    WP_CLI::line('  Count: ' . (is_array($legacy_meta) ? count($legacy_meta) : 0));

    if (is_array($legacy_meta) && !empty($legacy_meta)) {
        WP_CLI::warning('BUG CONFIRMED: Legacy meta still contains stale data!');
        WP_CLI::line('  This causes both capture and sync to read the SAME data.');
        WP_CLI::line('  Result: old_map == new_map, so no backlog sync occurs.');
    }
}

// Cleanup
WP_CLI::line('');
WP_CLI::line('Cleanup: Removing test data...');

if (!$po_deleted && $po_post) {
    wp_delete_post($po_id, true);
    WP_CLI::line("Deleted test PO #$po_id");
}

wp_delete_post($required_sku_id, true);
WP_CLI::line("Deleted test Required SKU #$required_sku_id");

WP_CLI::line('');
WP_CLI::line('=== Test Summary ===');
WP_CLI::line('');
if (!$po_deleted && $backlog_qty !== 500) {
    WP_CLI::error('BUG REPRODUCED: PO not deleted, SKU not returned to backlog');
} else {
    WP_CLI::success('Bug not reproduced - service worked correctly');
}

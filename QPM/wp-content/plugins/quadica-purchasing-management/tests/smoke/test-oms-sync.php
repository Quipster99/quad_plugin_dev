<?php
/**
 * Smoke test for OMS Purchase Order Sync.
 *
 * Tests that QPM POs can be synced to the legacy oms_po and oms_po_items tables.
 *
 * Usage: wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-oms-sync.php
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('ABSPATH')) {
    echo "This script must be run via WP-CLI.\n";
    exit(1);
}

use QuadicaPurchasingManagement\Modules\Purchasing\Services\OmsPurchaseOrderSync;

echo "=== OMS Purchase Order Sync Test ===\n\n";

global $wpdb;

// Check oms_po table exists
$table_exists = $wpdb->get_var("SHOW TABLES LIKE 'oms_po'");
if (!$table_exists) {
    echo "ERROR: oms_po table does not exist\n";
    exit(1);
}
echo "✓ oms_po table exists\n";

// Check oms_po_items table exists
$table_exists = $wpdb->get_var("SHOW TABLES LIKE 'oms_po_items'");
if (!$table_exists) {
    echo "ERROR: oms_po_items table does not exist\n";
    exit(1);
}
echo "✓ oms_po_items table exists\n";

// Find a QPM PO to test with
$po_post = get_posts([
    'post_type' => 'quad_purchase_order',
    'post_status' => 'publish',
    'numberposts' => 1,
    'orderby' => 'date',
    'order' => 'DESC',
]);

if (empty($po_post)) {
    echo "ERROR: No QPM purchase orders found\n";
    exit(1);
}

$po_id = $po_post[0]->ID;
echo "✓ Found QPM PO: #{$po_id} - {$po_post[0]->post_title}\n";

// Get PO items
$items = get_post_meta($po_id, '_qpm_po_items', true);
if (!is_array($items)) {
    $items = [];
}
echo "✓ PO has " . count($items) . " line items\n";

// Get vendor
$vendor = get_post_meta($po_id, '_qpm_po_vendor', true);
if (!$vendor && function_exists('get_field')) {
    $vendor = get_field('vendor', $po_id);
}
echo "✓ Vendor: " . ($vendor ?: '(not set)') . "\n";

// Check if already synced
$existing_ponum = get_post_meta($po_id, '_qpm_oms_ponum', true);
echo "✓ Existing OMS ponum: " . ($existing_ponum ?: '(none)') . "\n";

// Create sync service
$sync = new OmsPurchaseOrderSync();

echo "\n--- Running sync for PO #{$po_id} ---\n";

$result = $sync->sync_purchase_order($po_id);

if ($result) {
    echo "✓ Sync successful!\n";

    // Get the OMS ponum
    $oms_ponum = get_post_meta($po_id, '_qpm_oms_ponum', true);
    echo "✓ OMS ponum: {$oms_ponum}\n";

    // Verify record in oms_po
    $oms_record = $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM oms_po WHERE ponum = %d",
        $oms_ponum
    ));

    if ($oms_record) {
        echo "✓ oms_po record found:\n";
        echo "  - ponum: {$oms_record->ponum}\n";
        echo "  - status: {$oms_record->status}\n";
        echo "  - vendor_id: {$oms_record->vendor_id}\n";
        echo "  - po_date: {$oms_record->po_date}\n";
        echo "  - internal_note: {$oms_record->internal_note}\n";
    } else {
        echo "ERROR: oms_po record not found\n";
    }

    // Count items in oms_po_items
    $item_count = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM oms_po_items WHERE ponum = %d",
        $oms_ponum
    ));
    echo "✓ oms_po_items records: {$item_count}\n";

    // Show some items
    $oms_items = $wpdb->get_results($wpdb->prepare(
        "SELECT sku, order_qty, qty_received FROM oms_po_items WHERE ponum = %d LIMIT 5",
        $oms_ponum
    ));

    if (!empty($oms_items)) {
        echo "\n  Sample items:\n";
        foreach ($oms_items as $item) {
            echo "  - {$item->sku}: ordered={$item->order_qty}, received={$item->qty_received}\n";
        }
    }
} else {
    echo "ERROR: Sync failed\n";
    exit(1);
}

echo "\n=== Test Complete ===\n";

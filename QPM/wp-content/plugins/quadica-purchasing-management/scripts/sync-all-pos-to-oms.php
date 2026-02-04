<?php
/**
 * Sync all existing QPM Purchase Orders to the legacy OMS tables.
 *
 * This one-time script ensures all existing QPM POs appear in the Order Status Report.
 *
 * Usage: wp eval-file wp-content/plugins/quadica-purchasing-management/scripts/sync-all-pos-to-oms.php
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('ABSPATH')) {
    echo "This script must be run via WP-CLI.\n";
    exit(1);
}

use QuadicaPurchasingManagement\Modules\Purchasing\Services\OmsPurchaseOrderSync;

echo "=== Sync All QPM POs to OMS ===\n\n";

// Get all published QPM POs
$po_posts = get_posts([
    'post_type' => 'quad_purchase_order',
    'post_status' => 'publish',
    'numberposts' => -1,
    'orderby' => 'date',
    'order' => 'ASC',
]);

$total = count($po_posts);
echo "Found {$total} QPM Purchase Orders\n\n";

if ($total === 0) {
    echo "No POs to sync.\n";
    exit(0);
}

$sync = new OmsPurchaseOrderSync();
$synced = 0;
$skipped = 0;
$errors = 0;

foreach ($po_posts as $index => $po) {
    $num = $index + 1;
    $title = $po->post_title;

    // Check if already synced
    $existing_ponum = get_post_meta($po->ID, '_qpm_oms_ponum', true);

    echo "[{$num}/{$total}] #{$po->ID} - {$title}";

    if ($existing_ponum) {
        echo " - Already synced (OMS #{$existing_ponum})\n";
        $skipped++;
        continue;
    }

    $result = $sync->sync_purchase_order($po->ID);

    if ($result) {
        $oms_ponum = get_post_meta($po->ID, '_qpm_oms_ponum', true);
        echo " - Synced to OMS #{$oms_ponum}\n";
        $synced++;
    } else {
        echo " - FAILED\n";
        $errors++;
    }
}

echo "\n=== Summary ===\n";
echo "Total: {$total}\n";
echo "Synced: {$synced}\n";
echo "Already synced: {$skipped}\n";
echo "Errors: {$errors}\n";

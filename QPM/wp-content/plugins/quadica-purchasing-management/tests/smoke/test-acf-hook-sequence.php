<?php
/**
 * Test ACF hook sequence when removing all repeater rows
 *
 * Run via WP-CLI:
 * wp --path=/www/luxeonstarleds_546/public eval-file /www/luxeonstarleds_546/public/wp-content/plugins/quadica-purchasing-management/tests/smoke/test-acf-hook-sequence.php
 *
 * @package QuadicaPurchasingManagement\Tests\Smoke
 */

// Ensure we're in WP-CLI context
if (!defined('WP_CLI') || !WP_CLI) {
    echo "Error: This script must be run via WP-CLI.\n";
    exit(1);
}

WP_CLI::line('=== Testing ACF Hook Sequence for PO #278652 ===');

$post_id = 278652;
$post = get_post($post_id);

if (!$post) {
    WP_CLI::error('PO #278652 not found!');
    exit(1);
}

WP_CLI::line('');
WP_CLI::line('Simulating what BacklogSync service would see...');
WP_CLI::line('');

// Simulate capture_original_quantities (priority 6)
WP_CLI::line('=== Priority 6: capture_original_quantities ===');

$rows_at_6 = get_field('skus', $post_id, false);
if (!is_array($rows_at_6)) {
    WP_CLI::line('ACF get_field() returned: ' . gettype($rows_at_6));
    WP_CLI::line('Falling back to _qpm_po_items meta...');
    $rows_at_6 = get_post_meta($post_id, '_qpm_po_items', true);
    if (!is_array($rows_at_6)) {
        $rows_at_6 = array();
    }
}

WP_CLI::line('Rows captured: ' . count($rows_at_6));
if (!empty($rows_at_6)) {
    foreach ($rows_at_6 as $row) {
        $sku = $row['sku'] ?? 'unknown';
        $qty = $row['order_qty'] ?? $row['required_quantity'] ?? $row['quantity'] ?? 0;
        WP_CLI::line("  - $sku => $qty");
    }
}

$old_map = array();
foreach ($rows_at_6 as $row) {
    if (!is_array($row)) continue;
    $sku = $row['sku'] ?? ($row['field_po_details_sku'] ?? '');
    if (empty($sku)) continue;
    $qty = $row['order_qty'] ?? $row['required_quantity'] ?? $row['quantity'] ?? 0;
    if ($qty <= 0) continue;
    if (!isset($old_map[$sku])) {
        $old_map[$sku] = 0;
    }
    $old_map[$sku] += $qty;
}

WP_CLI::line('');
WP_CLI::line('Old map built:');
foreach ($old_map as $sku => $qty) {
    WP_CLI::line("  $sku => $qty");
}

// Simulate sync_backlog_on_save (priority 26)
WP_CLI::line('');
WP_CLI::line('=== Priority 26: sync_backlog_on_save ===');

$rows_at_26 = get_field('skus', $post_id, false);
if (!is_array($rows_at_26)) {
    WP_CLI::line('ACF get_field() returned: ' . gettype($rows_at_26));
    WP_CLI::line('Falling back to _qpm_po_items meta...');
    $rows_at_26 = get_post_meta($post_id, '_qpm_po_items', true);
    if (!is_array($rows_at_26)) {
        $rows_at_26 = array();
    }
}

WP_CLI::line('Rows read: ' . count($rows_at_26));
if (!empty($rows_at_26)) {
    foreach ($rows_at_26 as $row) {
        $sku = $row['sku'] ?? 'unknown';
        $qty = $row['order_qty'] ?? $row['required_quantity'] ?? $row['quantity'] ?? 0;
        WP_CLI::line("  - $sku => $qty");
    }
}

$new_map = array();
foreach ($rows_at_26 as $row) {
    if (!is_array($row)) continue;
    $sku = $row['sku'] ?? ($row['field_po_details_sku'] ?? '');
    if (empty($sku)) continue;
    $qty = $row['order_qty'] ?? $row['required_quantity'] ?? $row['quantity'] ?? 0;
    if ($qty <= 0) continue;
    if (!isset($new_map[$sku])) {
        $new_map[$sku] = 0;
    }
    $new_map[$sku] += $qty;
}

WP_CLI::line('');
WP_CLI::line('New map built:');
if (empty($new_map)) {
    WP_CLI::line('  (empty)');
} else {
    foreach ($new_map as $sku => $qty) {
        WP_CLI::line("  $sku => $qty");
    }
}

// Compare
WP_CLI::line('');
WP_CLI::line('=== Comparison ===');
WP_CLI::line('old_map count: ' . count($old_map));
WP_CLI::line('new_map count: ' . count($new_map));
WP_CLI::line('');

if ($old_map === $new_map) {
    WP_CLI::error('MAPS ARE IDENTICAL! No sync would occur.', false);
    WP_CLI::line('This is the bug - both capture and sync read the SAME stale data.');
} else {
    WP_CLI::line('Maps are different - sync would occur:');
    $all_skus = array_unique(array_merge(array_keys($old_map), array_keys($new_map)));
    foreach ($all_skus as $sku) {
        $old_qty = $old_map[$sku] ?? 0;
        $new_qty = $new_map[$sku] ?? 0;
        if ($old_qty !== $new_qty) {
            if ($new_qty < $old_qty) {
                $diff = $old_qty - $new_qty;
                WP_CLI::line("  $sku: Would ADD $diff to backlog (decreased from $old_qty to $new_qty)");
            } else {
                $diff = $new_qty - $old_qty;
                WP_CLI::line("  $sku: Would REDUCE $diff from backlog (increased from $old_qty to $new_qty)");
            }
        }
    }
}

// Check maybe_delete_purchase_order logic
WP_CLI::line('');
WP_CLI::line('=== maybe_delete_purchase_order Logic ===');
WP_CLI::line('Condition: empty($old_map) || !empty($new_map)');
WP_CLI::line('  empty($old_map) = ' . (empty($old_map) ? 'TRUE' : 'FALSE'));
WP_CLI::line('  !empty($new_map) = ' . (!empty($new_map) ? 'TRUE' : 'FALSE'));
WP_CLI::line('');

if (empty($old_map) || !empty($new_map)) {
    WP_CLI::error('Would RETURN EARLY - PO would NOT be deleted!', false);
    WP_CLI::line('');
    WP_CLI::line('Explanation:');
    if (empty($old_map)) {
        WP_CLI::line('  - old_map is empty, so function returns early');
        WP_CLI::line('  - This prevents deleting a PO that had no items');
    }
    if (!empty($new_map)) {
        WP_CLI::line('  - new_map is not empty, so function returns early');
        WP_CLI::line('  - This prevents deleting a PO that still has items');
    }
} else {
    WP_CLI::success('Would DELETE PO - conditions passed');
}

WP_CLI::line('');
WP_CLI::line('=== ROOT CAUSE IDENTIFIED ===');
WP_CLI::line('');
WP_CLI::line('When ACF repeater is cleared:');
WP_CLI::line('  1. ACF deletes the repeater field value');
WP_CLI::line('  2. BUT _qpm_po_items legacy meta is NOT updated by ACF');
WP_CLI::line('  3. At priority 6, service reads from legacy meta (ACF returns false)');
WP_CLI::line('  4. At priority 26, service reads SAME data from legacy meta');
WP_CLI::line('  5. old_map == new_map, so no backlog changes are made');
WP_CLI::line('  6. !empty($new_map) = TRUE, so PO deletion is skipped');
WP_CLI::line('');
WP_CLI::line('The bug only occurs if:');
WP_CLI::line('  - Legacy _qpm_po_items meta exists (old PO)');
WP_CLI::line('  - ACF repeater is cleared (not just reduced)');
WP_CLI::line('  - ACF does not clean up legacy meta on its own');

WP_CLI::success('Analysis complete');

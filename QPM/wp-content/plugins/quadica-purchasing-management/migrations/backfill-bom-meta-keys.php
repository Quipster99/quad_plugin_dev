<?php
/**
 * Migration: Backfill _qpm_order_id and _qpm_item_id meta keys for existing quad_order_bom posts
 *
 * PROBLEM:
 * BOM removal fails because get_order_bom() and get_order_boms() look for _order_id meta,
 * but the actual meta being saved ends up as field_bom_custom_order_id (the ACF field key).
 *
 * SOLUTION:
 * Store order_id and item_id in dedicated non-ACF meta keys (_qpm_order_id, _qpm_item_id)
 * that won't be affected by ACF's field key transformation.
 *
 * This script backfills the new meta keys for all existing quad_order_bom posts.
 *
 * Usage:
 *   wp eval-file wp-content/plugins/quadica-purchasing-management/migrations/backfill-bom-meta-keys.php
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('ABSPATH') && !defined('WP_CLI')) {
    exit('Direct access not permitted.');
}

/**
 * Backfill _qpm_order_id and _qpm_item_id for all quad_order_bom posts.
 *
 * @return array Migration results with counts and details.
 */
function qpm_backfill_bom_meta_keys(): array {
    $results = [
        'total_boms' => 0,
        'updated' => 0,
        'skipped' => 0,
        'errors' => 0,
        'details' => [],
    ];

    // Get all quad_order_bom posts
    $query = new WP_Query([
        'post_type' => 'quad_order_bom',
        'post_status' => 'any',
        'posts_per_page' => -1,
        'fields' => 'ids',
        'orderby' => 'ID',
        'order' => 'ASC',
    ]);

    $bom_ids = $query->posts;
    $results['total_boms'] = count($bom_ids);

    if (empty($bom_ids)) {
        $results['details'][] = 'No quad_order_bom posts found.';
        return $results;
    }

    foreach ($bom_ids as $bom_id) {
        // Check if already has the new meta keys
        $existing_order_id = get_post_meta($bom_id, '_qpm_order_id', true);
        $existing_item_id = get_post_meta($bom_id, '_qpm_item_id', true);

        if ($existing_order_id && $existing_item_id) {
            $results['skipped']++;
            continue;
        }

        // Try to get values from legacy _order_id and _item_id keys first
        $order_id = get_post_meta($bom_id, '_order_id', true);
        $item_id = get_post_meta($bom_id, '_item_id', true);

        // If not found in legacy keys, this BOM might be corrupted or created differently
        if (!$order_id || !$item_id) {
            $results['errors']++;
            $results['details'][] = sprintf(
                'BOM %d: Missing _order_id or _item_id. Cannot backfill.',
                $bom_id
            );
            continue;
        }

        // Validate that they're numeric
        $order_id = absint($order_id);
        $item_id = absint($item_id);

        if ($order_id <= 0 || $item_id <= 0) {
            $results['errors']++;
            $results['details'][] = sprintf(
                'BOM %d: Invalid order_id (%s) or item_id (%s).',
                $bom_id,
                $order_id,
                $item_id
            );
            continue;
        }

        // Update with new meta keys
        update_post_meta($bom_id, '_qpm_order_id', $order_id);
        update_post_meta($bom_id, '_qpm_item_id', $item_id);

        $results['updated']++;
        $results['details'][] = sprintf(
            'BOM %d: Backfilled _qpm_order_id=%d, _qpm_item_id=%d',
            $bom_id,
            $order_id,
            $item_id
        );
    }

    return $results;
}

// Run the migration
$results = qpm_backfill_bom_meta_keys();

// Output results
echo "\n=== BOM Meta Keys Backfill Migration ===\n\n";
echo sprintf("Total BOMs found: %d\n", $results['total_boms']);
echo sprintf("Updated: %d\n", $results['updated']);
echo sprintf("Skipped (already had new keys): %d\n", $results['skipped']);
echo sprintf("Errors: %d\n", $results['errors']);
echo "\n";

if (!empty($results['details'])) {
    echo "Details:\n";
    foreach ($results['details'] as $detail) {
        echo "  - {$detail}\n";
    }
}

echo "\n=== Migration Complete ===\n";

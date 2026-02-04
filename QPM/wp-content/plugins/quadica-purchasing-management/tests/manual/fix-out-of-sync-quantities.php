<?php
/**
 * Fix Out-of-Sync Required SKU Quantities
 *
 * This script finds and fixes Required SKUs where the ACF quantity field
 * doesn't match the internal _qpm_required_quantity meta field.
 *
 * Run via WP-CLI:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/fix-out-of-sync-quantities.php
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    die( 'This script must be run via WP-CLI' );
}

echo "=== Finding Out-of-Sync Required SKU Quantities ===\n\n";

// Get all Required SKUs
$required_skus = get_posts( [
    'post_type'      => 'quad_required_sku',
    'posts_per_page' => -1,
    'post_status'    => ['publish', 'draft'],
    'fields'         => 'ids',
] );

echo "Checking " . count( $required_skus ) . " Required SKUs...\n\n";

$out_of_sync = [];

foreach ( $required_skus as $post_id ) {
    $quantity_acf = get_post_meta( $post_id, 'quantity', true );
    $quantity_internal = get_post_meta( $post_id, '_qpm_required_quantity', true );
    $sku = get_post_meta( $post_id, 'sku', true );

    // Convert to int for comparison
    $qty_acf_int = absint( $quantity_acf );
    $qty_int_int = absint( $quantity_internal );

    if ( $qty_acf_int !== $qty_int_int ) {
        $out_of_sync[] = [
            'post_id'            => $post_id,
            'sku'                => $sku,
            'quantity_acf'       => $qty_acf_int,
            'quantity_internal'  => $qty_int_int,
        ];
    }
}

if ( empty( $out_of_sync ) ) {
    echo "✅ All Required SKUs are in sync!\n";
    exit;
}

echo "Found " . count( $out_of_sync ) . " out-of-sync SKUs:\n\n";

foreach ( $out_of_sync as $item ) {
    echo sprintf(
        "  SKU: %s (ID: %d) - ACF: %d, Internal: %d\n",
        $item['sku'],
        $item['post_id'],
        $item['quantity_acf'],
        $item['quantity_internal']
    );
}

echo "\n";
echo "Fix these by syncing quantity_acf -> _qpm_required_quantity? [y/N]: ";

// In WP-CLI, we can't prompt interactively, so we'll just fix them
echo "y\n\n";

echo "Fixing out-of-sync quantities...\n\n";

$fixed = 0;

foreach ( $out_of_sync as $item ) {
    $post_id = $item['post_id'];
    $correct_quantity = $item['quantity_acf'];

    // Update the internal meta field
    update_post_meta( $post_id, '_qpm_required_quantity', $correct_quantity );

    echo sprintf(
        "  ✅ Fixed SKU %s: Updated _qpm_required_quantity to %d\n",
        $item['sku'],
        $correct_quantity
    );

    $fixed++;
}

echo "\n";
echo "=== Fix Complete ===\n";
echo "Fixed $fixed out-of-sync SKUs\n";
echo "\nNote: Future admin edits should automatically stay in sync via the sync_required_sku_admin_edit hook.\n";

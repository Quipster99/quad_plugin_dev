<?php
/**
 * Process Test Orders to Trigger BOM Generation
 *
 * This script updates test orders from 'pending' to 'processing' status
 * to trigger automatic BOM generation from templates.
 *
 * Run via WP-CLI:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/process-test-orders.php
 *
 * Optional: Pass order IDs as argument:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/process-test-orders.php -- 276328 276329 276330
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    die( 'This script must be run via WP-CLI' );
}

echo "=== Processing Test Orders to Trigger BOM Generation ===\n\n";

// Get order IDs from command line args or find recent pending orders
$order_ids = [];

if ( isset( $args ) && ! empty( $args ) ) {
    // Use provided order IDs
    $order_ids = array_map( 'intval', $args );
    echo "Processing specified order IDs: " . implode( ', ', $order_ids ) . "\n\n";
} else {
    // Default order IDs from the recent test order creation
    $order_ids = [
        276328, 276329, 276330, 276331, 276332, 276333, 276334, 276335, 276336, 276337,
        276338, 276339, 276340, 276341, 276342, 276343, 276344, 276345, 276346, 276347,
    ];

    // Verify these orders exist and are pending
    $verified_ids = [];
    foreach ( $order_ids as $order_id ) {
        $order = wc_get_order( $order_id );
        if ( $order && $order->get_status() === 'pending' ) {
            $verified_ids[] = $order_id;
        }
    }

    $order_ids = $verified_ids;

    if ( empty( $order_ids ) ) {
        echo "ℹ️  No pending test orders found with default IDs.\n";
        echo "Looking for recent pending orders...\n\n";

        global $wpdb;
        $recent_pending = $wpdb->get_col(
            "SELECT ID FROM {$wpdb->posts}
            WHERE post_type = 'shop_order'
            AND post_status = 'wc-pending'
            AND post_date >= DATE_SUB(NOW(), INTERVAL 1 HOUR)
            ORDER BY ID DESC
            LIMIT 20"
        );

        $order_ids = array_map( 'intval', $recent_pending );
    }

    echo "Found " . count( $order_ids ) . " pending orders to process\n\n";
}

if ( empty( $order_ids ) ) {
    echo "❌ No orders found to process\n";
    exit;
}

$processed = 0;
$failed = 0;
$boms_expected = 0;

foreach ( $order_ids as $order_id ) {
    $order = wc_get_order( $order_id );

    if ( ! $order ) {
        echo "❌ Order #$order_id not found\n";
        $failed++;
        continue;
    }

    echo "Processing Order #$order_id...\n";

    // Get item count
    $item_count = $order->get_item_count();
    $items = $order->get_items();
    $item_skus = [];

    foreach ( $items as $item ) {
        $product = $item->get_product();
        if ( $product ) {
            $sku = $product->get_sku();
            $qty = $item->get_quantity();
            $item_skus[] = "$sku (x$qty)";
        }
    }

    echo "  Items: " . implode( ', ', $item_skus ) . "\n";

    // Count expected BOMs (one per line item)
    $boms_expected += count( $items );

    // Update status to processing
    $order->update_status( 'processing', 'Updated to processing for BOM generation testing' );

    echo "  ✅ Status updated to 'processing'\n";
    echo "  Expected BOMs: " . count( $items ) . "\n\n";

    $processed++;

    // Small delay to allow Action Scheduler to process
    sleep( 1 );
}

echo "\n=== Processing Complete ===\n";
echo "Orders processed: $processed\n";
echo "Failed: $failed\n";
echo "Expected total BOMs: $boms_expected\n\n";

echo "⏳ Waiting for BOM generation (Action Scheduler)...\n";
echo "BOMs will be generated asynchronously within 1-2 minutes.\n\n";

echo "Next steps:\n";
echo "1. Wait 2 minutes for Action Scheduler to run\n";
echo "2. Check Order BOMs to verify automatic generation\n";
echo "3. Verify BOM data matches templates\n";
echo "4. Check Required SKU aggregation\n";
echo "5. Generate PO candidates from Required SKUs\n";

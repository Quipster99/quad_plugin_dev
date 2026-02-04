<?php
/**
 * Manually Trigger BOM Generation for Test Orders
 *
 * This script manually triggers the BOM generation by calling the status change hook.
 *
 * Run via WP-CLI:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/trigger-bom-generation.php
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    die( 'This script must be run via WP-CLI' );
}

echo "=== Manually Triggering BOM Generation ===\n\n";

$test_order_ids = [
    276328, 276329, 276330, 276331, 276332, 276333, 276334, 276335, 276336, 276337,
    276338, 276339, 276340, 276341, 276342, 276343, 276344, 276345, 276346, 276347,
];

$triggered = 0;

foreach ( $test_order_ids as $order_id ) {
    $order = wc_get_order( $order_id );

    if ( ! $order ) {
        echo "⚠️  Order #$order_id not found\n";
        continue;
    }

    echo "Triggering BOM generation for Order #$order_id...\n";

    // Manually fire the status changed hook
    // Old status = 'pending', New status = 'process'
    do_action( 'woocommerce_order_status_changed', $order_id, 'pending', 'process', $order );

    $triggered++;
}

echo "\n=== Trigger Complete ===\n";
echo "Triggered BOM generation for $triggered orders\n\n";

echo "Waiting 5 seconds for synchronous processing...\n";
sleep( 5 );

echo "\nNext step: Run verification script to check results\n";
echo "wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/verify-test-order-boms.php\n";

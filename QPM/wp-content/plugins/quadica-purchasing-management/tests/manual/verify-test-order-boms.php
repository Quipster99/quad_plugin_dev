<?php
/**
 * Verify Test Order BOM Generation
 *
 * This script verifies that BOMs were automatically generated for test orders.
 *
 * Run via WP-CLI:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/verify-test-order-boms.php
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    die( 'This script must be run via WP-CLI' );
}

echo "=== Verifying Test Order BOM Generation ===\n\n";

// Test order IDs
$test_order_ids = [
    276328, 276329, 276330, 276331, 276332, 276333, 276334, 276335, 276336, 276337,
    276338, 276339, 276340, 276341, 276342, 276343, 276344, 276345, 276346, 276347,
];

$total_orders = count( $test_order_ids );
$orders_with_boms = 0;
$total_boms_found = 0;
$total_boms_expected = 0;
$complete_boms = 0;
$incomplete_boms = 0;

foreach ( $test_order_ids as $order_id ) {
    $order = wc_get_order( $order_id );

    if ( ! $order ) {
        echo "⚠️  Order #$order_id not found\n";
        continue;
    }

    // Get order items
    $items = $order->get_items();
    $item_count = count( $items );
    $total_boms_expected += $item_count;

    // Find BOMs for this order
    $order_boms = get_posts( [
        'post_type'      => 'quad_order_bom',
        'posts_per_page' => -1,
        'meta_query'     => [
            [
                'key'   => 'order_id',
                'value' => $order_id,
            ],
        ],
    ] );

    $bom_count = count( $order_boms );
    $total_boms_found += $bom_count;

    if ( $bom_count > 0 ) {
        $orders_with_boms++;
    }

    $status_icon = $bom_count === $item_count ? '✅' : '⚠️';

    echo sprintf(
        "%s Order #%d: %d/%d BOMs found\n",
        $status_icon,
        $order_id,
        $bom_count,
        $item_count
    );

    // Check BOM completeness
    foreach ( $order_boms as $bom ) {
        $bom_id = $bom->ID;
        $sku = get_post_meta( $bom_id, 'sku', true );
        $components = get_post_meta( $bom_id, 'non_led_components', true );
        $leds = get_post_meta( $bom_id, 'leds_and_positions', true );
        $is_incomplete = get_post_meta( $bom_id, 'is_incomplete', true );

        if ( ! empty( $components ) && ! empty( $leds ) && $is_incomplete !== '1' ) {
            $complete_boms++;
            echo "  ✅ BOM #$bom_id ($sku): Complete - $components components, $leds LEDs\n";
        } else {
            $incomplete_boms++;
            $comp_str = empty( $components ) ? 'no components' : "$components components";
            $led_str = empty( $leds ) ? 'no LEDs' : "$leds LEDs";
            $incomplete_str = $is_incomplete === '1' ? ', marked incomplete' : '';
            echo "  ⚠️  BOM #$bom_id ($sku): Incomplete - $comp_str, $led_str$incomplete_str\n";
        }
    }

    echo "\n";
}

echo "=== Verification Summary ===\n";
echo "Total test orders: $total_orders\n";
echo "Orders with BOMs: $orders_with_boms\n";
echo "Expected BOMs: $total_boms_expected\n";
echo "BOMs found: $total_boms_found\n";
echo "Complete BOMs: $complete_boms\n";
echo "Incomplete BOMs: $incomplete_boms\n\n";

if ( $total_boms_found === $total_boms_expected ) {
    echo "✅ SUCCESS: All expected BOMs were generated!\n";
} else {
    $missing = $total_boms_expected - $total_boms_found;
    echo "⚠️  WARNING: $missing BOM(s) missing\n";
}

if ( $incomplete_boms > 0 ) {
    echo "⚠️  WARNING: $incomplete_boms BOM(s) are incomplete or placeholders\n";
    echo "   This is expected if products don't have BOM templates\n";
}

echo "\nNext steps:\n";
echo "1. Review incomplete BOMs and ensure templates exist\n";
echo "2. Check Required SKU aggregation: wp post list --post_type=quad_required_sku\n";
echo "3. Generate PO candidates from Required SKUs\n";
echo "4. Test vendor comparison and PO generation\n";

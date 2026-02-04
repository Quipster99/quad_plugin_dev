<?php
/**
 * Verify BOM Population Results
 *
 * This script verifies that all BOMs have been properly populated with component and LED data.
 *
 * Run via WP-CLI:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/verify-bom-population.php
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    die( 'This script must be run via WP-CLI' );
}

echo "=== BOM Population Verification Report ===\n\n";

// Get all order BOMs
$boms = get_posts( [
    'post_type'      => 'quad_order_bom',
    'posts_per_page' => -1,
    'post_status'    => 'any',
    'orderby'        => 'ID',
    'order'          => 'DESC',
] );

echo "Total BOMs: " . count( $boms ) . "\n\n";

$complete_boms = 0;
$empty_boms = 0;
$partial_boms = 0;

$component_summary = [];
$led_summary = [];

foreach ( $boms as $bom ) {
    $bom_id = $bom->ID;
    $sku = get_post_meta( $bom_id, 'sku', true );
    $components_count = get_post_meta( $bom_id, 'non_led_components', true );
    $leds_count = get_post_meta( $bom_id, 'leds_and_positions', true );

    if ( ! empty( $components_count ) && ! empty( $leds_count ) ) {
        $complete_boms++;

        // Track component usage
        $component_sku = get_post_meta( $bom_id, 'non_led_components_0_component_sku', true );
        if ( ! isset( $component_summary[ $component_sku ] ) ) {
            $component_summary[ $component_sku ] = 0;
        }
        $component_summary[ $component_sku ]++;

        // Track LED usage
        $led_sku = get_post_meta( $bom_id, 'leds_and_positions_0_led_sku', true );
        if ( ! empty( $led_sku ) ) {
            if ( ! isset( $led_summary[ $led_sku ] ) ) {
                $led_summary[ $led_sku ] = 0;
            }
            $led_summary[ $led_sku ] += intval( $leds_count );
        }

    } elseif ( ! empty( $components_count ) || ! empty( $leds_count ) ) {
        $partial_boms++;
        echo "⚠️  BOM #$bom_id ($sku): Partial data - Components: $components_count, LEDs: $leds_count\n";
    } else {
        $empty_boms++;
        echo "❌ BOM #$bom_id ($sku): Empty - No component or LED data\n";
    }
}

echo "\n=== Summary ===\n";
echo "Complete BOMs (components + LEDs): $complete_boms\n";
echo "Partial BOMs (missing data): $partial_boms\n";
echo "Empty BOMs: $empty_boms\n";

echo "\n=== Base Component Usage ===\n";
arsort( $component_summary );
foreach ( $component_summary as $component => $count ) {
    echo sprintf( "  %s: %d BOMs\n", $component, $count );
}

echo "\n=== LED Usage Summary ===\n";
arsort( $led_summary );
$top_10_leds = array_slice( $led_summary, 0, 10, true );
foreach ( $top_10_leds as $led => $count ) {
    echo sprintf( "  %s: %d units\n", $led, $count );
}

if ( count( $led_summary ) > 10 ) {
    echo "  ... and " . ( count( $led_summary ) - 10 ) . " more LED SKUs\n";
}

echo "\n=== Verification Complete ===\n";

if ( $empty_boms > 0 || $partial_boms > 0 ) {
    echo "⚠️  WARNING: Some BOMs have incomplete data\n";
} else {
    echo "✅ SUCCESS: All BOMs have complete component and LED data\n";
}

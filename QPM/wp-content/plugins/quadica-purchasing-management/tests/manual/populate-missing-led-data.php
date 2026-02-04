<?php
/**
 * Populate Missing LED Data for Partial BOMs
 *
 * This script handles BOMs that have base components but no LED data
 * (typically products without led_used metadata).
 * For testing purposes, we'll use generic LED SKUs based on the product description.
 *
 * Run via WP-CLI:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/populate-missing-led-data.php
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    die( 'This script must be run via WP-CLI' );
}

echo "=== Populating Missing LED Data ===\n\n";

// BOMs that need LED data (from verification report)
$partial_bom_ids = [ 274768, 274760, 274758, 274753, 274728, 274720, 274712, 274708, 274704 ];

$success_count = 0;

foreach ( $partial_bom_ids as $bom_id ) {
    $sku = get_post_meta( $bom_id, 'sku', true );
    $description = get_post_meta( $bom_id, 'sku_description', true );

    echo "Processing BOM #$bom_id: $sku\n";
    echo "  Description: $description\n";

    // Get product to find LED metadata
    $product_id = wc_get_product_id_by_sku( $sku );
    if ( ! $product_id ) {
        echo "  ❌ Product not found\n\n";
        continue;
    }

    // Try to extract LED from product attributes or taxonomy
    $led_used = get_post_meta( $product_id, 'led_used', true );

    if ( empty( $led_used ) ) {
        // Try taxonomy term
        $led_terms = wp_get_post_terms( $product_id, 'pa_led-used' );
        if ( ! empty( $led_terms ) && ! is_wp_error( $led_terms ) ) {
            $led_used = $led_terms[0]->name;
        }
    }

    if ( empty( $led_used ) ) {
        echo "  ⚠️  No LED data found in metadata or taxonomy\n";
        echo "  ℹ️  Creating generic LED placeholder based on description\n";

        // Create a generic LED entry based on description
        $led_used = 'LED-GENERIC';
        $led_description = $description ?: 'LED Component';
    } else {
        echo "  ✅ Found LED: $led_used\n";

        // Try to get LED description
        $led_product_id = wc_get_product_id_by_sku( $led_used );
        if ( $led_product_id ) {
            $led_product = wc_get_product( $led_product_id );
            $led_description = $led_product ? $led_product->get_name() : $description;
        } else {
            $led_description = $description;
        }
    }

    // Determine LED quantity from product SKU
    $led_quantity = 1;

    if ( preg_match( '/SW-08-/', $sku ) ) {
        $led_quantity = 4;
    } elseif ( preg_match( '/SW-13-/', $sku ) ) {
        $led_quantity = 3;
    } elseif ( preg_match( '/SW-03-/', $sku ) ) {
        $led_quantity = 3;
    } elseif ( preg_match( '/SW-05-/', $sku ) ) {
        $led_quantity = 5;
    } elseif ( preg_match( '/SP-02-/', $sku ) ) {
        $led_quantity = 2;
    }

    echo "  Adding $led_quantity LED(s)\n";

    // Populate LEDs
    for ( $i = 0; $i < $led_quantity; $i++ ) {
        $position = $i + 1;

        update_post_meta( $bom_id, "leds_and_positions_{$i}_led_sku", $led_used );
        update_post_meta( $bom_id, "_leds_and_positions_{$i}_led_sku", 'field_bom_custom_led_sku' );
        update_post_meta( $bom_id, "leds_and_positions_{$i}_position", $position );
        update_post_meta( $bom_id, "_leds_and_positions_{$i}_position", 'field_bom_custom_led_position' );
        update_post_meta( $bom_id, "leds_and_positions_{$i}_description", $led_description );
        update_post_meta( $bom_id, "_leds_and_positions_{$i}_description", 'field_bom_custom_led_desc' );
    }

    update_post_meta( $bom_id, 'leds_and_positions', $led_quantity );
    update_post_meta( $bom_id, '_leds_and_positions', 'field_bom_custom_leds' );

    echo "  ✅ Successfully populated LED data\n\n";
    $success_count++;
}

echo "=== Population Complete ===\n";
echo "Successfully populated: $success_count BOMs\n";

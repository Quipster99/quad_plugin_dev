<?php
/**
 * Populate BOM Component and LED Data from Product Metadata
 *
 * This script:
 * 1. Finds all placeholder BOMs (empty component/LED data)
 * 2. Gets the product data for each SKU
 * 3. Extracts LED SKU from product metadata (led_used field)
 * 4. Determines base component from product SKU pattern
 * 5. Populates BOM repeater fields (non_led_components and leds_and_positions)
 *
 * Run via WP-CLI:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/populate-bom-components.php
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    die( 'This script must be run via WP-CLI' );
}

echo "=== Populating BOM Component and LED Data ===\n\n";

// Base component mapping based on SKU patterns
$base_component_map = [
    'SP-01' => [ 'sku' => 'SP-01A', 'desc' => 'SinkPAD II Star Base', 'qty' => 1 ],
    'SP-02' => [ 'sku' => 'SP-02A', 'desc' => 'SinkPAD II Duo Star Base', 'qty' => 1 ],
    'SP-03' => [ 'sku' => 'SP-03A', 'desc' => 'SinkPAD II Tri-Star Base', 'qty' => 1 ],
    'SP-04' => [ 'sku' => 'SP-04A', 'desc' => 'SinkPAD II with Side Emitting Optic', 'qty' => 1 ],
    'SP-05' => [ 'sku' => 'SP-05A', 'desc' => 'SinkPAD II Quad Star Base', 'qty' => 1 ],
    'SR-01' => [ 'sku' => 'SR-01A', 'desc' => '20mm Star CoolBase', 'qty' => 1 ],
    'SR-03' => [ 'sku' => 'SR-03A', 'desc' => '20mm Tri-Star CoolBase', 'qty' => 1 ],
    'SR-08' => [ 'sku' => 'SR-08A', 'desc' => '25mm Round CoolBase', 'qty' => 1 ],
    'SR-12' => [ 'sku' => 'SR-12A', 'desc' => '32mm Round CoolBase', 'qty' => 1 ],
    'SM-01' => [ 'sku' => 'SM-01A', 'desc' => 'Saber Micro-Z1 5mm Square Base', 'qty' => 1 ],
    'SZ-01' => [ 'sku' => 'SZ-01A', 'desc' => 'Saber Z1 10mm Square Base', 'qty' => 1 ],
    'SZ-05' => [ 'sku' => 'SZ-05A', 'desc' => 'Saber Z5 20mm Base', 'qty' => 1 ],
    'SW-01' => [ 'sku' => 'SW-01A', 'desc' => 'SABER 2 Star Base', 'qty' => 1 ],
    'SW-03' => [ 'sku' => 'SW-03A', 'desc' => 'SABER 2 Tri-Star Base', 'qty' => 1 ],
    'SW-04' => [ 'sku' => 'SW-04A', 'desc' => 'SABER 2 Quad Base', 'qty' => 1 ],
    'SW-05' => [ 'sku' => 'SW-05A', 'desc' => 'SABER 2 Penta Base', 'qty' => 1 ],
    'SW-08' => [ 'sku' => 'SW-08A', 'desc' => 'SABER 2 Quad 25mm Round Base', 'qty' => 1 ],
    'SW-13' => [ 'sku' => 'SW-13A', 'desc' => 'SABER 2 Tri-Star Base (Series-Connected)', 'qty' => 1 ],
    'MR-' => [ 'sku' => 'MR-BASE', 'desc' => '20mm Star Saber Base', 'qty' => 1 ],
    'APEX-' => [ 'sku' => 'APEX-BASE', 'desc' => 'APEX LED Assembly Base', 'qty' => 1 ],
];

// Get LED descriptions from WooCommerce product catalog
function get_led_description( $led_sku ) {
    if ( empty( $led_sku ) ) {
        return '';
    }

    $product_id = wc_get_product_id_by_sku( $led_sku );
    if ( ! $product_id ) {
        return '';
    }

    $product = wc_get_product( $product_id );
    if ( ! $product ) {
        return '';
    }

    return $product->get_name();
}

// Determine base component from product SKU
function get_base_component_from_sku( $product_sku, $base_component_map ) {
    foreach ( $base_component_map as $prefix => $component ) {
        if ( strpos( $product_sku, $prefix ) === 0 ) {
            return $component;
        }
    }
    return null;
}

// Parse LED quantity from product SKU or description
function parse_led_quantity( $product_sku, $product_name ) {
    // Check for series-connected patterns in SKU
    if ( preg_match( '/SZ-05-/', $product_sku ) ) {
        return 4; // Saber Z5 has 4 series-connected LEDs
    }
    if ( preg_match( '/SW-13-/', $product_sku ) ) {
        return 3; // SABER 2 Tri-Star Series-Connected has 3 LEDs
    }
    if ( preg_match( '/SW-08-/', $product_sku ) ) {
        return 4; // SABER 2 Quad has 4 LEDs
    }
    if ( preg_match( '/SW-04-/', $product_sku ) || preg_match( '/SP-05-/', $product_sku ) ) {
        return 4; // Quad bases have 4 LEDs
    }
    if ( preg_match( '/SW-05-/', $product_sku ) ) {
        return 5; // SABER 2 Penta has 5 LEDs
    }
    if ( preg_match( '/SW-03-/', $product_sku ) || preg_match( '/SP-03-/', $product_sku ) || preg_match( '/SR-03-/', $product_sku ) ) {
        return 3; // Tri-Star bases have 3 LEDs
    }
    if ( preg_match( '/SP-02-/', $product_sku ) ) {
        return 2; // Duo Star bases have 2 LEDs
    }
    if ( preg_match( '/SR-08-/', $product_sku ) ) {
        return 8; // SR-08 25mm Round has 8 LEDs
    }
    if ( preg_match( '/SR-12-/', $product_sku ) ) {
        return 12; // SR-12 32mm Round has 12 LEDs
    }

    // Check product name for LED quantity
    if ( preg_match( '/(\d+)\s+Series\s+Connected/i', $product_name, $matches ) ) {
        return (int) $matches[1];
    }

    // Default to 1 LED
    return 1;
}

// Get all order BOMs
$boms = get_posts( [
    'post_type'      => 'quad_order_bom',
    'posts_per_page' => -1,
    'post_status'    => 'any',
    'orderby'        => 'ID',
    'order'          => 'DESC',
] );

echo "Found " . count( $boms ) . " total BOMs\n\n";

$placeholder_boms = [];

foreach ( $boms as $bom ) {
    $bom_id = $bom->ID;
    $components_count = get_post_meta( $bom_id, 'non_led_components', true );
    $leds_count = get_post_meta( $bom_id, 'leds_and_positions', true );

    if ( empty( $components_count ) && empty( $leds_count ) ) {
        $placeholder_boms[] = $bom_id;
    }
}

echo "Found " . count( $placeholder_boms ) . " placeholder BOMs to populate\n\n";

$success_count = 0;
$skip_count = 0;
$error_count = 0;

foreach ( $placeholder_boms as $bom_id ) {
    $sku = get_post_meta( $bom_id, 'sku', true );
    $sku_description = get_post_meta( $bom_id, 'sku_description', true );

    echo "Processing BOM #$bom_id: $sku\n";

    if ( empty( $sku ) ) {
        echo "  ⚠️  Skipping - No SKU found\n";
        $skip_count++;
        continue;
    }

    // Find the product by SKU
    $product_id = wc_get_product_id_by_sku( $sku );

    if ( ! $product_id ) {
        echo "  ❌ Error - Product not found for SKU: $sku\n";
        $error_count++;
        continue;
    }

    $product = wc_get_product( $product_id );

    if ( ! $product ) {
        echo "  ❌ Error - Could not load product #$product_id\n";
        $error_count++;
        continue;
    }

    // Get LED SKU from product metadata
    $led_sku = get_post_meta( $product_id, 'led_used', true );

    if ( empty( $led_sku ) ) {
        echo "  ⚠️  Warning - No led_used metadata found for product #$product_id\n";
        // Continue anyway - we'll populate base component only
    }

    // Determine base component
    $base_component = get_base_component_from_sku( $sku, $base_component_map );

    if ( ! $base_component ) {
        echo "  ❌ Error - Could not determine base component for SKU: $sku\n";
        $error_count++;
        continue;
    }

    // Get LED description
    $led_description = '';
    if ( ! empty( $led_sku ) ) {
        $led_description = get_led_description( $led_sku );
        if ( empty( $led_description ) && ! empty( $sku_description ) ) {
            // Fall back to product description if LED product not found
            $led_description = $sku_description;
        }
    }

    // Parse LED quantity
    $led_quantity = parse_led_quantity( $sku, $product->get_name() );

    echo "  Base: {$base_component['sku']} - {$base_component['desc']}\n";

    if ( ! empty( $led_sku ) ) {
        echo "  LED: $led_sku x $led_quantity";
        if ( ! empty( $led_description ) ) {
            echo " - $led_description";
        }
        echo "\n";
    }

    // Populate non-LED components (base)
    update_post_meta( $bom_id, 'non_led_components_0_component_sku', $base_component['sku'] );
    update_post_meta( $bom_id, '_non_led_components_0_component_sku', 'field_bom_custom_component_sku' );
    update_post_meta( $bom_id, 'non_led_components_0_qty', $base_component['qty'] );
    update_post_meta( $bom_id, '_non_led_components_0_qty', 'field_bom_custom_component_qty' );
    update_post_meta( $bom_id, 'non_led_components_0_description', $base_component['desc'] );
    update_post_meta( $bom_id, '_non_led_components_0_description', 'field_bom_custom_component_desc' );
    update_post_meta( $bom_id, 'non_led_components', 1 );
    update_post_meta( $bom_id, '_non_led_components', 'field_bom_custom_components' );

    // Populate LEDs
    if ( ! empty( $led_sku ) ) {
        // For multiple LEDs, create one entry per LED
        for ( $i = 0; $i < $led_quantity; $i++ ) {
            $position = $i + 1;

            update_post_meta( $bom_id, "leds_and_positions_{$i}_led_sku", $led_sku );
            update_post_meta( $bom_id, "_leds_and_positions_{$i}_led_sku", 'field_bom_custom_led_sku' );
            update_post_meta( $bom_id, "leds_and_positions_{$i}_position", $position );
            update_post_meta( $bom_id, "_leds_and_positions_{$i}_position", 'field_bom_custom_led_position' );
            update_post_meta( $bom_id, "leds_and_positions_{$i}_description", $led_description );
            update_post_meta( $bom_id, "_leds_and_positions_{$i}_description", 'field_bom_custom_led_desc' );
        }

        update_post_meta( $bom_id, 'leds_and_positions', $led_quantity );
        update_post_meta( $bom_id, '_leds_and_positions', 'field_bom_custom_leds' );
    }

    // Mark as complete (no longer incomplete)
    update_post_meta( $bom_id, 'is_incomplete', '0' );

    echo "  ✅ Successfully populated BOM #$bom_id\n\n";
    $success_count++;
}

echo "\n=== Population Complete ===\n";
echo "Successfully populated: $success_count BOMs\n";
echo "Skipped (no SKU): $skip_count BOMs\n";
echo "Errors: $error_count BOMs\n";
echo "\nNext step: Verify the data in WordPress admin\n";

<?php
/**
 * Analyze Placeholder BOMs and Extract Product Component Data
 *
 * This script:
 * 1. Finds all placeholder BOMs (empty component/LED data)
 * 2. Gets the product data for each SKU
 * 3. Extracts component and LED information from product metadata
 * 4. Generates a report showing what data is available
 *
 * Run via WP-CLI:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/analyze-placeholder-boms.php
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    die( 'This script must be run via WP-CLI' );
}

echo "=== Analyzing Placeholder BOMs for Component Data ===\n\n";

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
$complete_boms = [];

foreach ( $boms as $bom ) {
    $bom_id = $bom->ID;
    $sku = get_post_meta( $bom_id, 'sku', true );

    // Check if component/LED data exists
    $components_count = get_post_meta( $bom_id, 'non_led_components', true );
    $leds_count = get_post_meta( $bom_id, 'leds_and_positions', true );

    if ( empty( $components_count ) && empty( $leds_count ) ) {
        $placeholder_boms[] = [
            'bom_id' => $bom_id,
            'title'  => $bom->post_title,
            'sku'    => $sku,
        ];
    } else {
        $complete_boms[] = [
            'bom_id' => $bom_id,
            'title'  => $bom->post_title,
            'sku'    => $sku,
            'components' => $components_count,
            'leds' => $leds_count,
        ];
    }
}

echo "Placeholder BOMs (empty data): " . count( $placeholder_boms ) . "\n";
echo "Complete BOMs (has data): " . count( $complete_boms ) . "\n\n";

echo "--- Complete BOMs (for reference) ---\n";
foreach ( $complete_boms as $bom ) {
    echo sprintf(
        "BOM #%d: %s (SKU: %s) - %s components, %s LEDs\n",
        $bom['bom_id'],
        $bom['title'],
        $bom['sku'],
        $bom['components'] ?: '0',
        $bom['leds'] ?: '0'
    );
}

echo "\n--- Placeholder BOMs (need data) ---\n";

$product_data = [];

foreach ( $placeholder_boms as $bom ) {
    $sku = $bom['sku'];

    echo sprintf(
        "\nBOM #%d: %s\n  SKU: %s\n",
        $bom['bom_id'],
        $bom['title'],
        $sku
    );

    if ( empty( $sku ) ) {
        echo "  ⚠️  No SKU found\n";
        continue;
    }

    // Find the product by SKU
    $product_id = wc_get_product_id_by_sku( $sku );

    if ( ! $product_id ) {
        echo "  ❌ Product not found for SKU: $sku\n";
        continue;
    }

    $product = wc_get_product( $product_id );

    if ( ! $product ) {
        echo "  ❌ Could not load product #$product_id\n";
        continue;
    }

    echo "  ✅ Found Product #$product_id: " . $product->get_name() . "\n";

    // Extract component data from product metadata
    // Check various possible meta fields
    $meta_keys_to_check = [
        'led_used',
        'base_used',
        'optic_used',
        'components',
        'bom_components',
        'non_led_components',
        'leds_and_positions',
        '_product_attributes',
    ];

    $found_data = [];

    foreach ( $meta_keys_to_check as $meta_key ) {
        $value = get_post_meta( $product_id, $meta_key, true );
        if ( ! empty( $value ) ) {
            $found_data[ $meta_key ] = $value;
        }
    }

    if ( empty( $found_data ) ) {
        echo "  ⚠️  No component metadata found\n";
    } else {
        echo "  📦 Found metadata:\n";
        foreach ( $found_data as $key => $value ) {
            if ( is_array( $value ) ) {
                echo "    - $key: " . json_encode( $value ) . "\n";
            } else {
                echo "    - $key: $value\n";
            }
        }
    }

    // Store for later processing
    if ( ! isset( $product_data[ $sku ] ) ) {
        $product_data[ $sku ] = [
            'product_id' => $product_id,
            'product_name' => $product->get_name(),
            'metadata' => $found_data,
            'bom_ids' => [],
        ];
    }

    $product_data[ $sku ]['bom_ids'][] = $bom['bom_id'];
}

echo "\n\n=== Summary by SKU ===\n\n";

foreach ( $product_data as $sku => $data ) {
    echo "SKU: $sku\n";
    echo "  Product: #{$data['product_id']} - {$data['product_name']}\n";
    echo "  Used in " . count( $data['bom_ids'] ) . " BOMs: " . implode( ', ', $data['bom_ids'] ) . "\n";

    if ( ! empty( $data['metadata'] ) ) {
        echo "  Available metadata:\n";
        foreach ( $data['metadata'] as $key => $value ) {
            echo "    - $key\n";
        }
    } else {
        echo "  ⚠️  No metadata available - may need manual entry\n";
    }

    echo "\n";
}

echo "\n=== Analysis Complete ===\n";
echo "Next steps:\n";
echo "1. Review the metadata available for each SKU\n";
echo "2. Create a script to populate BOM component/LED data from product metadata\n";
echo "3. Run the population script\n";
echo "4. Verify the data in WordPress admin\n";

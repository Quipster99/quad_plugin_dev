<?php
/**
 * Backfill BOM Product Description Script
 *
 * Populates the product_description field for existing Order BOMs
 * by looking up the linked product via SKU and extracting its short description.
 *
 * Usage:
 *   wp eval-file wp-content/plugins/quadica-purchasing-management/scripts/backfill-bom-product-description.php
 *   DRY_RUN=1 wp eval-file wp-content/plugins/quadica-purchasing-management/scripts/backfill-bom-product-description.php
 *
 * @package QuadicaPurchasingManagement
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Check for dry-run flag via environment variable
$dry_run = ! empty( getenv( 'DRY_RUN' ) ) || ( defined( 'DRY_RUN' ) && DRY_RUN );

if ( $dry_run ) {
    WP_CLI::log( 'DRY RUN MODE - No changes will be made.' );
}

// Batch settings
$batch_size     = 100;
$offset         = 0;
$updated        = 0;
$skipped_empty  = 0;
$skipped_exists = 0;
$no_product     = 0;
$errors         = 0;

WP_CLI::log( 'Starting BOM product_description backfill...' );

/**
 * Get product description for BOM display.
 *
 * Uses product title (name) for concise, standardized descriptions.
 *
 * @param WC_Product $product Product instance.
 * @return string Plain text description.
 */
function qpm_get_product_description( WC_Product $product ): string {
    return trim( $product->get_name() );
}

do {
    $bom_ids = get_posts( [
        'post_type'      => 'quad_order_bom',
        'post_status'    => 'any',
        'posts_per_page' => $batch_size,
        'offset'         => $offset,
        'fields'         => 'ids',
        'orderby'        => 'ID',
        'order'          => 'ASC',
    ] );

    if ( empty( $bom_ids ) ) {
        break;
    }

    foreach ( $bom_ids as $bom_id ) {
        // Check if product_description already exists - skip to avoid overwriting admin edits
        $existing_description = get_field( 'product_description', $bom_id );
        if ( ! empty( $existing_description ) ) {
            $skipped_exists++;
            continue;
        }

        // Get SKU from BOM
        $sku = get_field( 'sku', $bom_id );
        if ( empty( $sku ) ) {
            WP_CLI::warning( sprintf( 'BOM %d: No SKU found, skipping.', $bom_id ) );
            $skipped_empty++;
            continue;
        }

        // Find product by SKU
        $product_id = wc_get_product_id_by_sku( $sku );
        if ( ! $product_id ) {
            WP_CLI::warning( sprintf( 'BOM %d: No product found for SKU "%s", skipping.', $bom_id, $sku ) );
            $no_product++;
            continue;
        }

        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            WP_CLI::warning( sprintf( 'BOM %d: Could not load product %d, skipping.', $bom_id, $product_id ) );
            $no_product++;
            continue;
        }

        $description = qpm_get_product_description( $product );

        if ( empty( $description ) ) {
            WP_CLI::warning( sprintf( 'BOM %d: Product %d has no description, skipping.', $bom_id, $product_id ) );
            $skipped_empty++;
            continue;
        }

        if ( $dry_run ) {
            // Truncate for display
            $display_desc = strlen( $description ) > 80 ? substr( $description, 0, 80 ) . '...' : $description;
            WP_CLI::log( sprintf(
                'BOM %d (SKU: %s): Would set product_description="%s"',
                $bom_id,
                $sku,
                $display_desc
            ) );
            $updated++;
        } else {
            if ( function_exists( 'update_field' ) ) {
                update_field( 'product_description', $description, $bom_id );
                $updated++;
            } else {
                WP_CLI::error( 'ACF update_field() function not available.' );
                $errors++;
            }
        }
    }

    $offset += $batch_size;

    // Progress indicator
    WP_CLI::log( sprintf( 'Processed %d BOMs so far...', $offset ) );

} while ( count( $bom_ids ) === $batch_size );

WP_CLI::success( sprintf(
    'Backfill complete. Updated: %d, Skipped (already exists): %d, Skipped (no SKU/description): %d, No product found: %d, Errors: %d',
    $updated,
    $skipped_exists,
    $skipped_empty,
    $no_product,
    $errors
) );

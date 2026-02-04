<?php
/**
 * Backfill BOM Order Fields Script
 *
 * Populates billing_name, shipping_name, and company fields for existing BOMs
 * by looking up the linked WooCommerce order.
 *
 * Usage:
 *   wp eval-file wp-content/plugins/quadica-purchasing-management/scripts/backfill-bom-order-fields.php
 *   DRY_RUN=1 wp eval-file wp-content/plugins/quadica-purchasing-management/scripts/backfill-bom-order-fields.php
 *
 * @package QuadicaPurchasingManagement
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Check for dry-run flag via environment variable
// Usage: DRY_RUN=1 wp eval-file ...
$dry_run = ! empty( getenv( 'DRY_RUN' ) ) || ( defined( 'DRY_RUN' ) && DRY_RUN );

if ( $dry_run ) {
    WP_CLI::log( 'DRY RUN MODE - No changes will be made.' );
}

// Batch settings
$batch_size = 100;
$offset     = 0;
$updated    = 0;
$skipped    = 0;
$errors     = 0;

WP_CLI::log( 'Starting BOM order fields backfill...' );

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
        // Get linked order ID (prefer _qpm_order_id, fallback to _order_id)
        $order_id = get_post_meta( $bom_id, '_qpm_order_id', true );
        if ( ! $order_id ) {
            $order_id = get_post_meta( $bom_id, '_order_id', true );
        }

        if ( ! $order_id ) {
            WP_CLI::warning( sprintf( 'BOM %d: No order ID found, skipping.', $bom_id ) );
            $skipped++;
            continue;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            WP_CLI::warning( sprintf( 'BOM %d: Order %d not found, skipping.', $bom_id, $order_id ) );
            $skipped++;
            continue;
        }

        // Build field values using same logic as sync_order_context()
        $billing_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );

        $shipping_name = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
        if ( $shipping_name === '' ) {
            $shipping_name = $billing_name;
        }

        $company = trim( $order->get_billing_company() );
        if ( $company === '' ) {
            $company = trim( $order->get_shipping_company() );
        }

        if ( $dry_run ) {
            WP_CLI::log( sprintf(
                'BOM %d (Order %d): Would set billing_name="%s", shipping_name="%s", company="%s"',
                $bom_id,
                $order_id,
                $billing_name,
                $shipping_name,
                $company
            ) );
            $updated++;
        } else {
            if ( function_exists( 'update_field' ) ) {
                update_field( 'billing_name', $billing_name, $bom_id );
                update_field( 'shipping_name', $shipping_name, $bom_id );
                update_field( 'company', $company, $bom_id );
                $updated++;
            } else {
                WP_CLI::error( 'ACF update_field() not available. Aborting.' );
                exit( 1 );
            }
        }
    }

    $offset += $batch_size;

    // Progress indicator
    WP_CLI::log( sprintf( 'Processed %d BOMs so far...', $offset ) );

} while ( count( $bom_ids ) === $batch_size );

WP_CLI::success( sprintf(
    'Backfill complete. Updated: %d, Skipped: %d, Errors: %d%s',
    $updated,
    $skipped,
    $errors,
    $dry_run ? ' (DRY RUN)' : ''
) );

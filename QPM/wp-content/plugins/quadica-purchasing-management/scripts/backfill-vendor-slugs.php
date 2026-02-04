<?php
/**
 * Backfill Vendor Slugs Script
 *
 * Populates vendor_slug field for existing quad_vendor posts.
 * Legacy vendors (DigiKey, Mouser, Future) get their canonical slugs.
 * Other vendors get slugs generated from their vendor_name.
 *
 * Usage:
 *   wp eval-file wp-content/plugins/quadica-purchasing-management/scripts/backfill-vendor-slugs.php
 *   DRY_RUN=1 wp eval-file wp-content/plugins/quadica-purchasing-management/scripts/backfill-vendor-slugs.php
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

// Legacy vendor mappings - these must match existing quad_vendor_sku values
$legacy_vendors = [
    'digikey' => [ 'DigiKey', 'Digikey', 'digi-key' ],
    'mouser'  => [ 'Mouser', 'mouser' ],
    'future'  => [ 'Future Electronics', 'Future', 'future-electronics' ],
];

/**
 * Generate a unique slug from a vendor name.
 *
 * @param string $name Vendor name.
 * @param array  $existing_slugs Already used slugs.
 *
 * @return string Unique slug.
 */
function generate_unique_slug( string $name, array $existing_slugs ): string {
    $base_slug = sanitize_title( $name );
    $slug = $base_slug;
    $counter = 1;

    while ( in_array( $slug, $existing_slugs, true ) ) {
        $slug = $base_slug . '-' . $counter;
        $counter++;
    }

    return $slug;
}

/**
 * Check if a vendor name matches a legacy vendor.
 *
 * @param string $name Vendor name to check.
 * @param array  $legacy_vendors Legacy vendor mappings.
 *
 * @return string|null Legacy slug if matched, null otherwise.
 */
function get_legacy_slug( string $name, array $legacy_vendors ): ?string {
    $normalized_name = strtolower( trim( $name ) );

    foreach ( $legacy_vendors as $slug => $aliases ) {
        foreach ( $aliases as $alias ) {
            if ( strtolower( $alias ) === $normalized_name ) {
                return $slug;
            }
        }
    }

    return null;
}

// Fetch all vendors
$vendors = get_posts( [
    'post_type'      => 'quad_vendor',
    'post_status'    => 'any',
    'posts_per_page' => -1,
    'orderby'        => 'ID',
    'order'          => 'ASC',
] );

if ( empty( $vendors ) ) {
    WP_CLI::warning( 'No vendors found.' );
    exit( 0 );
}

WP_CLI::log( sprintf( 'Found %d vendors to process.', count( $vendors ) ) );

$updated = 0;
$skipped = 0;
$existing_slugs = [];

// First pass: collect existing slugs to avoid duplicates
foreach ( $vendors as $vendor ) {
    $slug = get_field( 'vendor_slug', $vendor->ID );
    if ( ! empty( $slug ) ) {
        $existing_slugs[] = $slug;
    }
}

// Second pass: assign slugs
foreach ( $vendors as $vendor ) {
    $current_slug = (string) get_field( 'vendor_slug', $vendor->ID );
    $vendor_name = (string) get_field( 'vendor_name', $vendor->ID );

    // Skip if already has a slug
    if ( $current_slug !== '' ) {
        WP_CLI::log( sprintf(
            'Vendor %d (%s): Already has slug "%s", skipping.',
            $vendor->ID,
            $vendor_name,
            $current_slug
        ) );
        $skipped++;
        continue;
    }

    // Skip if no name
    if ( $vendor_name === '' ) {
        WP_CLI::warning( sprintf( 'Vendor %d: No vendor_name, skipping.', $vendor->ID ) );
        $skipped++;
        continue;
    }

    // Check for legacy vendor match
    $legacy_slug = get_legacy_slug( $vendor_name, $legacy_vendors );

    if ( $legacy_slug !== null && ! in_array( $legacy_slug, $existing_slugs, true ) ) {
        $new_slug = $legacy_slug;
    } else {
        // Generate slug from name
        $new_slug = generate_unique_slug( $vendor_name, $existing_slugs );
    }

    if ( $dry_run ) {
        WP_CLI::log( sprintf(
            'Vendor %d (%s): Would set slug "%s"%s',
            $vendor->ID,
            $vendor_name,
            $new_slug,
            $legacy_slug !== null ? ' (legacy match)' : ''
        ) );
    } else {
        if ( function_exists( 'update_field' ) ) {
            update_field( 'vendor_slug', $new_slug, $vendor->ID );
            WP_CLI::log( sprintf(
                'Vendor %d (%s): Set slug "%s"%s',
                $vendor->ID,
                $vendor_name,
                $new_slug,
                $legacy_slug !== null ? ' (legacy match)' : ''
            ) );
        } else {
            WP_CLI::error( 'ACF update_field() not available. Aborting.' );
            exit( 1 );
        }
    }

    $existing_slugs[] = $new_slug;
    $updated++;
}

WP_CLI::success( sprintf(
    'Backfill complete. Updated: %d, Skipped: %d%s',
    $updated,
    $skipped,
    $dry_run ? ' (DRY RUN)' : ''
) );

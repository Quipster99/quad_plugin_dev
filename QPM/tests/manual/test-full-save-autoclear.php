<?php
/**
 * Test full save flow with auto-clear incomplete BOM functionality.
 *
 * Simulates an admin save by triggering wp_update_post which will fire acf/save_post.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Find a BOM with components to test
$bom_ids = get_posts([
    'post_type'      => 'quad_order_bom',
    'post_status'    => 'any',
    'posts_per_page' => 1,
    'fields'         => 'ids',
    'orderby'        => 'ID',
    'order'          => 'DESC',
]);

if ( empty( $bom_ids ) ) {
    WP_CLI::error( 'No BOMs found to test.' );
}

$bom_id = $bom_ids[0];
WP_CLI::log( "=== Testing Full Save Auto-Clear on BOM $bom_id ===" );

// Check current state
$components = get_field( 'non_led_components', $bom_id );
$leds = get_field( 'leds_and_positions', $bom_id );
$component_count = is_array( $components ) ? count( $components ) : 0;
$led_count = is_array( $leds ) ? count( $leds ) : 0;

WP_CLI::log( "Components=$component_count, LEDs=$led_count" );

// Save current state for restoration
$original_is_incomplete = get_post_meta( $bom_id, 'is_incomplete', true );
$original_meta_incomplete = get_post_meta( $bom_id, '_is_incomplete', true );
WP_CLI::log( "Before: is_incomplete='$original_is_incomplete', _is_incomplete='$original_meta_incomplete'" );

// Set as incomplete
update_post_meta( $bom_id, 'is_incomplete', '1' );
update_post_meta( $bom_id, '_is_incomplete', 1 );
WP_CLI::log( "Set is_incomplete=1" );

// Verify set
$check_is_incomplete = get_post_meta( $bom_id, 'is_incomplete', true );
$check_meta_incomplete = get_post_meta( $bom_id, '_is_incomplete', true );
WP_CLI::log( "Verified: is_incomplete='$check_is_incomplete', _is_incomplete='$check_meta_incomplete'" );

// Now trigger the acf/save_post action directly to test the full hook chain
// This simulates what happens when the admin saves the BOM
WP_CLI::log( "Triggering do_action('acf/save_post', $bom_id)..." );
do_action( 'acf/save_post', $bom_id );

// Check final state
$final_is_incomplete = get_post_meta( $bom_id, 'is_incomplete', true );
$final_meta_incomplete = get_post_meta( $bom_id, '_is_incomplete', true );
WP_CLI::log( "After acf/save_post: is_incomplete='$final_is_incomplete', _is_incomplete='$final_meta_incomplete'" );

if ( $component_count > 0 || $led_count > 0 ) {
    if ( empty( $final_is_incomplete ) && $final_meta_incomplete == 0 ) {
        WP_CLI::success( "Auto-clear worked! BOM with content is now marked complete." );
    } else {
        WP_CLI::warning( "Auto-clear did not fire. is_incomplete should be empty and _is_incomplete should be 0." );
    }
} else {
    WP_CLI::log( "BOM has no components/LEDs, auto-clear should not fire." );
    if ( $final_meta_incomplete == 1 ) {
        WP_CLI::success( "Correctly stayed incomplete (no content)." );
    }
}

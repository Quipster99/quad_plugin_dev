<?php
/**
 * Test auto-clear incomplete BOM functionality.
 *
 * Usage:
 *   wp eval-file wp-content/plugins/quadica-purchasing-management/../../tests/manual/test-auto-clear-incomplete.php
 *
 * From repo root on staging:
 *   wp --path=/www/luxeonstarleds_546/public eval-file /www/luxeonstarleds_546/public/wp-content/plugins/quadica-purchasing-management/../../tests/manual/test-auto-clear-incomplete.php
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use QuadicaPurchasingManagement\Modules\BOM\Services\BOMCompletionHelper;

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
WP_CLI::log( "=== Testing BOM $bom_id ===" );

// Check current state
$components = get_field( 'non_led_components', $bom_id );
$leds = get_field( 'leds_and_positions', $bom_id );
$component_count = is_array( $components ) ? count( $components ) : 0;
$led_count = is_array( $leds ) ? count( $leds ) : 0;

WP_CLI::log( "Current: Components=$component_count, LEDs=$led_count" );

// Save current state
$original_is_incomplete = get_post_meta( $bom_id, 'is_incomplete', true );
$original_meta_incomplete = get_post_meta( $bom_id, '_is_incomplete', true );
WP_CLI::log( "Original: is_incomplete=$original_is_incomplete, _is_incomplete=$original_meta_incomplete" );

// Set as incomplete to test auto-clear
update_post_meta( $bom_id, 'is_incomplete', '1' );
update_post_meta( $bom_id, '_is_incomplete', 1 );
WP_CLI::log( "Set is_incomplete=1, _is_incomplete=1" );

// Trigger sync_completion_meta
$helper = new BOMCompletionHelper();
$result = $helper->sync_completion_meta( $bom_id );

WP_CLI::log( "sync_completion_meta result:" );
WP_CLI::log( "  changed: " . ( $result['changed'] ? 'yes' : 'no' ) );
WP_CLI::log( "  previous: " . $result['previous'] );
WP_CLI::log( "  current: " . $result['current'] );
WP_CLI::log( "  flags:" );
WP_CLI::log( "    acf_incomplete: " . ( $result['flags']['acf_incomplete'] ? 'yes' : 'no' ) );
WP_CLI::log( "    component_count: " . $result['flags']['component_count'] );
WP_CLI::log( "    led_count: " . $result['flags']['led_count'] );
WP_CLI::log( "    has_missing_parts: " . ( $result['flags']['has_missing_parts'] ? 'yes' : 'no' ) );

// Now simulate what maybe_auto_clear_incomplete would do
$flags = $result['flags'];
$should_clear = ( $flags['component_count'] > 0 || $flags['led_count'] > 0 )
    && ! $flags['has_missing_parts']
    && $flags['acf_incomplete'];

WP_CLI::log( "Should auto-clear: " . ( $should_clear ? 'YES' : 'NO' ) );

if ( $should_clear ) {
    // Simulate auto-clear
    update_post_meta( $bom_id, 'is_incomplete', '' );
    update_post_meta( $bom_id, '_is_incomplete', 0 );
    update_post_meta( $bom_id, '_previous_is_incomplete', 0 );
    WP_CLI::log( "Auto-cleared is_incomplete!" );
}

// Check final state
$final_is_incomplete = get_post_meta( $bom_id, 'is_incomplete', true );
$final_meta_incomplete = get_post_meta( $bom_id, '_is_incomplete', true );
WP_CLI::log( "Final: is_incomplete=$final_is_incomplete, _is_incomplete=$final_meta_incomplete" );

// Test description backfill
WP_CLI::log( "" );
WP_CLI::log( "=== Testing description backfill ===" );

$backfill_result = $helper->backfill_descriptions( $bom_id );
WP_CLI::log( "Components filled: " . $backfill_result['components_filled'] );
WP_CLI::log( "LEDs filled: " . $backfill_result['leds_filled'] );

WP_CLI::success( "Test complete." );

<?php
/**
 * Test DiffTracker modification logging
 *
 * This script simulates BOM edits to test if DiffTracker properly logs changes.
 *
 * Usage:
 *   wp eval-file wp-content/plugins/quadica-purchasing-management/tests/smoke/test-diff-tracking.php
 *
 * @package QuadicaPurchasingManagement
 */

if (!defined('ABSPATH') && !defined('WP_CLI')) {
    exit('Direct access not permitted.');
}

echo "\n=== DiffTracker Modification Logging Test ===\n\n";

// Find or create a test order BOM
$test_bom_id = null;

$existing_boms = get_posts([
    'post_type' => 'quad_order_bom',
    'post_status' => 'publish',
    'posts_per_page' => 1,
    'fields' => 'ids',
]);

if (!empty($existing_boms)) {
    $test_bom_id = $existing_boms[0];
    echo "Using existing BOM: {$test_bom_id}\n";
} else {
    // Create a test BOM
    $test_bom_id = wp_insert_post([
        'post_type' => 'quad_order_bom',
        'post_status' => 'publish',
        'post_title' => 'Test BOM for DiffTracker',
    ]);

    if (is_wp_error($test_bom_id)) {
        echo "ERROR: Failed to create test BOM\n";
        exit(1);
    }

    // Initialize with some data
    update_field('non_led_components', [
        ['component_sku' => 'TEST-001', 'qty' => 5, 'description' => 'Test Component 1'],
    ], $test_bom_id);

    update_field('leds_and_positions', [
        ['led_sku' => 'LED-001', 'position' => '1', 'description' => 'Test LED 1'],
    ], $test_bom_id);

    update_field('build_notes', 'Initial build notes', $test_bom_id);

    echo "Created new test BOM: {$test_bom_id}\n";
    echo "Initialized with 1 component and 1 LED\n";
}

echo "\n";

// Get current values
$current_components = get_field('non_led_components', $test_bom_id, false) ?: [];
$current_leds = get_field('leds_and_positions', $test_bom_id, false) ?: [];
$current_notes = get_field('build_notes', $test_bom_id) ?: '';

echo "Current state:\n";
echo "  Components: " . count($current_components) . "\n";
foreach ($current_components as $comp) {
    echo "    - {$comp['component_sku']} (qty: {$comp['qty']})\n";
}
echo "  LEDs: " . count($current_leds) . "\n";
foreach ($current_leds as $led) {
    echo "    - {$led['led_sku']} @ position {$led['position']}\n";
}
echo "  Build notes: " . (strlen($current_notes) > 50 ? substr($current_notes, 0, 50) . '...' : $current_notes) . "\n";

echo "\n";

// Check modification log before changes
$log_before = get_field('modification_log', $test_bom_id, false) ?: [];
echo "Modification log before changes: " . count($log_before) . " entries\n\n";

// Make some changes
echo "Making changes to BOM...\n";

// Add a component
$current_components[] = ['component_sku' => 'TEST-NEW', 'qty' => 10, 'description' => 'New Component'];
update_field('non_led_components', $current_components, $test_bom_id);
echo "  Added component: TEST-NEW (qty: 10)\n";

// Change LED
$current_leds[0]['led_sku'] = 'LED-CHANGED';
update_field('leds_and_positions', $current_leds, $test_bom_id);
echo "  Changed LED at position 1 to LED-CHANGED\n";

// Update build notes
update_field('build_notes', 'Updated build notes - ' . current_time('Y-m-d H:i:s'), $test_bom_id);
echo "  Updated build notes\n";

echo "\n";

// The ACF save should have triggered DiffTracker
// Wait a moment
sleep(1);

// Check modification log after changes
$log_after = get_field('modification_log', $test_bom_id, false) ?: [];
echo "Modification log after changes: " . count($log_after) . " entries\n";

if (count($log_after) > count($log_before)) {
    echo "✓ SUCCESS: New log entries were created!\n\n";
    echo "Latest log entry:\n";
    $latest = end($log_after);
    echo "  Date: {$latest['log_date']}\n";
    echo "  Modifications:\n";
    $mods = explode("\n", $latest['modification']);
    foreach ($mods as $mod) {
        echo "    - {$mod}\n";
    }
} else {
    echo "✗ FAIL: No new log entries created\n";
    echo "  Expected: " . (count($log_before) + 1) . " entries\n";
    echo "  Got: " . count($log_after) . " entries\n";

    // Check if _previous_ meta exists
    echo "\n";
    echo "Debugging information:\n";
    $prev_components = get_post_meta($test_bom_id, '_previous_non_led_components', true);
    $prev_leds = get_post_meta($test_bom_id, '_previous_leds', true);
    echo "  _previous_non_led_components exists: " . (is_array($prev_components) ? 'yes (' . count($prev_components) . ' items)' : 'no') . "\n";
    echo "  _previous_leds exists: " . (is_array($prev_leds) ? 'yes (' . count($prev_leds) . ' items)' : 'no') . "\n";
}

echo "\n=== Test Complete ===\n";

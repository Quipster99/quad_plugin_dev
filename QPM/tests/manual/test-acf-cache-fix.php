<?php
/**
 * Test: Full TemplateCopyStrategy test with ACF cache flush
 *
 * Run via: wp eval-file tests/manual/test-acf-cache-fix.php
 */

use QuadicaPurchasingManagement\Modules\BOM\Services\BOMRepository;
use QuadicaPurchasingManagement\Modules\BOM\Strategies\TemplateCopyStrategy;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMGenerationContext;

echo "=== Final TemplateCopyStrategy Test ===\n\n";

// Flush ACF cache before test
if (function_exists('acf_get_store')) {
    acf_get_store('values')->reset();
}

$repo = new BOMRepository();
$order = wc_get_order(281139);
$item_id = 168389;

echo "Order: #281139, Item: $item_id, SKU: SP-01-G3\n";

// Check template first
$template_id = $repo->find_template_by_sku('SP-01-G3');
echo "Template ID: $template_id\n";

$template_non_led = get_field('non_led_components', $template_id);
$template_leds = get_field('leds_and_positions', $template_id);
echo "Template has: " . (is_array($template_non_led) ? count($template_non_led) : 0) . " components, " . (is_array($template_leds) ? count($template_leds) : 0) . " LEDs\n\n";

// Generate BOM
$context = new BOMGenerationContext($order, $item_id);
$strategy = new TemplateCopyStrategy($repo);
$result = $strategy->generate($context);

$bom_id = $result->get_bom_post_id();
echo "Generated BOM ID: $bom_id\n\n";

// Check results
$is_incomplete = get_post_meta($bom_id, '_is_incomplete', true);
echo "_is_incomplete meta: " . var_export($is_incomplete, true) . "\n";

$bom_non_led = get_field('non_led_components', $bom_id);
$bom_leds = get_field('leds_and_positions', $bom_id);

echo "BOM non_led_components: " . (is_array($bom_non_led) ? count($bom_non_led) . " rows" : gettype($bom_non_led)) . "\n";
echo "BOM leds_and_positions: " . (is_array($bom_leds) ? count($bom_leds) . " rows" : gettype($bom_leds)) . "\n";

// Final verdict
$is_marked_incomplete = ($is_incomplete === '1' || $is_incomplete === 1);
$has_content = (is_array($bom_non_led) && count($bom_non_led) > 0) || (is_array($bom_leds) && count($bom_leds) > 0);

echo "\n=== VERDICT ===\n";
echo "Has content: " . ($has_content ? "YES" : "NO") . "\n";
echo "Marked incomplete: " . ($is_marked_incomplete ? "YES" : "NO") . "\n";

if ($has_content && !$is_marked_incomplete) {
    echo "\n*** SUCCESS: BOM correctly marked complete ***\n";
} elseif (!$has_content && $is_marked_incomplete) {
    echo "\n*** OK: BOM correctly marked incomplete (no content) ***\n";
} elseif ($has_content && $is_marked_incomplete) {
    echo "\n*** BUG: BOM has content but marked incomplete! ***\n";
} else {
    echo "\n*** ISSUE: BOM has no content but marked complete ***\n";
}

wp_delete_post($bom_id, true);
echo "\nTest BOM deleted\n";
exit;

echo "=== Template Copy ACF Cache Test ===\n\n";

// Get a template BOM with actual content
$template_id = 274669; // SP-01-G3

// Check template has content
$template_non_led = get_field('non_led_components', $template_id);
$template_leds = get_field('leds_and_positions', $template_id);

echo "Template ID: $template_id\n";
echo "Template non_led_components count: " . (is_array($template_non_led) ? count($template_non_led) : 0) . "\n";
echo "Template leds_and_positions count: " . (is_array($template_leds) ? count($template_leds) : 0) . "\n\n";

if (empty($template_non_led) && empty($template_leds)) {
    echo "ERROR: Template has no content to test with\n";
    exit(1);
}

// Create a test order BOM post
$test_bom_id = wp_insert_post([
    'post_type' => 'quad_order_bom',
    'post_title' => 'TEST - ACF Cache Verification',
    'post_status' => 'publish',
]);

if (!$test_bom_id) {
    echo "ERROR: Failed to create test BOM\n";
    exit(1);
}

echo "Created test BOM ID: $test_bom_id\n";

// Pre-cache: Read from target BOM BEFORE writing (simulates prior get_field calls)
// This primes ACF's cache with empty values
echo "\n--- Prime ACF cache with empty values ---\n";
$primed_non_led = get_field('non_led_components', $test_bom_id);
$primed_leds = get_field('leds_and_positions', $test_bom_id);
echo "Pre-write non_led_components: " . (is_array($primed_non_led) ? count($primed_non_led) . " rows" : var_export($primed_non_led, true)) . "\n";
echo "Pre-write leds_and_positions: " . (is_array($primed_leds) ? count($primed_leds) . " rows" : var_export($primed_leds, true)) . "\n";

// Now simulate copy_template_fields - write using FIELD KEYS (not names)
echo "\n--- Writing via field keys (simulating copy_template_fields) ---\n";
update_field('field_bom_custom_components', $template_non_led, $test_bom_id);
update_field('field_bom_custom_leds', $template_leds, $test_bom_id);
echo "Wrote to field_bom_custom_components and field_bom_custom_leds\n";

// BEFORE cache flush - read by field NAME (what build_component_payload_from_bom does)
echo "\n--- BEFORE ACF cache flush (read by field name) ---\n";
$before_non_led = get_field('non_led_components', $test_bom_id);
$before_leds = get_field('leds_and_positions', $test_bom_id);
$before_non_led_count = is_array($before_non_led) ? count($before_non_led) : 0;
$before_leds_count = is_array($before_leds) ? count($before_leds) : 0;
echo "non_led_components: $before_non_led_count rows\n";
echo "leds_and_positions: $before_leds_count rows\n";

$before_has_content = ($before_non_led_count > 0 || $before_leds_count > 0);
echo "Has content BEFORE flush: " . ($before_has_content ? "YES" : "NO (STALE CACHE!)") . "\n";

// Flush ACF cache (the fix we deployed)
if (function_exists('acf_get_store')) {
    acf_get_store('values')->reset();
    echo "\nACF cache flushed\n";
} else {
    echo "\nWARNING: acf_get_store not available\n";
}

// AFTER cache flush - read by field NAME again
echo "\n--- AFTER ACF cache flush (read by field name) ---\n";
$after_non_led = get_field('non_led_components', $test_bom_id);
$after_leds = get_field('leds_and_positions', $test_bom_id);
$after_non_led_count = is_array($after_non_led) ? count($after_non_led) : 0;
$after_leds_count = is_array($after_leds) ? count($after_leds) : 0;
echo "non_led_components: $after_non_led_count rows\n";
echo "leds_and_positions: $after_leds_count rows\n";

$after_has_content = ($after_non_led_count > 0 || $after_leds_count > 0);
echo "Has content AFTER flush: " . ($after_has_content ? "YES" : "NO") . "\n";

// Check what build_component_payload_from_bom would see
echo "\n--- Simulating build_component_payload_from_bom logic ---\n";
$components = [];

// Non-LED check (from TemplateCopyStrategy::build_component_payload_from_bom)
if (is_array($after_non_led)) {
    foreach ($after_non_led as $idx => $row) {
        $sku = isset($row['component_sku']) ? (string) $row['component_sku'] : '';
        echo "non_led row $idx: component_sku = " . var_export($sku, true) . "\n";
        if ($sku !== '') {
            $components[] = ['sku' => $sku, 'type' => 'non_led'];
        }
    }
}

// LED check
if (is_array($after_leds)) {
    foreach ($after_leds as $idx => $row) {
        $sku = isset($row['led_sku']) ? (string) $row['led_sku'] : '';
        echo "led row $idx: led_sku = " . var_export($sku, true) . "\n";
        if ($sku !== '') {
            $components[] = ['sku' => $sku, 'type' => 'led'];
        }
    }
}

echo "\nComponents found by payload builder: " . count($components) . "\n";
if (empty($components)) {
    echo "*** BUG: Would mark BOM as incomplete! ***\n";
    echo "\nDumping raw row data:\n";
    echo "non_led_components row 0: " . print_r($after_non_led[0] ?? 'empty', true) . "\n";
    echo "leds_and_positions row 0: " . print_r($after_leds[0] ?? 'empty', true) . "\n";
}

// Summary
echo "\n--- Summary ---\n";
echo "Template had: " . count($template_non_led) . " components, " . count($template_leds) . " LEDs\n";
echo "Before flush: " . ($before_has_content ? "CORRECT" : "STALE (would mark incomplete)") . "\n";
echo "After flush: " . ($after_has_content ? "CORRECT" : "STILL WRONG") . "\n";

$cache_was_stale = !$before_has_content && $after_has_content;
if ($cache_was_stale) {
    echo "\n*** CONFIRMED: Cache flush fixed stale data issue ***\n";
}

// Cleanup
wp_delete_post($test_bom_id, true);
echo "\nTest BOM deleted\n";

$test_passed = $after_has_content;
echo "\n=== TEST " . ($test_passed ? "PASSED" : "FAILED") . " ===\n";

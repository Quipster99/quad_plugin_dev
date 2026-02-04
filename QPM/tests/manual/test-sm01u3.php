<?php
/**
 * Test SM-01-H4 template copy (single template, has content)
 */

use QuadicaPurchasingManagement\Modules\BOM\Services\BOMRepository;
use QuadicaPurchasingManagement\Modules\BOM\Strategies\TemplateCopyStrategy;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMGenerationContext;

echo "=== SM-01-H4 Template Copy Test ===\n\n";

// Use known good data from find-testable-order.php
$found_order = wc_get_order(281115);
$item_id = 168383;
echo "Order: #" . $found_order->get_id() . ", Item: $item_id\n\n";

$repo = new BOMRepository();
$context = new BOMGenerationContext($found_order, $item_id);
$strategy = new TemplateCopyStrategy($repo);

$result = $strategy->generate($context);
$bom_id = $result->get_bom_post_id();

echo "Generated BOM ID: $bom_id\n\n";

// Check _is_incomplete
$is_incomplete = get_post_meta($bom_id, '_is_incomplete', true);
echo "_is_incomplete: " . var_export($is_incomplete, true) . "\n";

// Check content
$non_led = get_field('non_led_components', $bom_id);
$leds = get_field('leds_and_positions', $bom_id);
echo "non_led: " . (is_array($non_led) ? count($non_led) . " rows" : gettype($non_led)) . "\n";
echo "leds: " . (is_array($leds) ? count($leds) . " rows" : gettype($leds)) . "\n";

$has_content = (is_array($non_led) && count($non_led) > 0) || (is_array($leds) && count($leds) > 0);
$marked_incomplete = ($is_incomplete === '1' || $is_incomplete === 1);

echo "\n=== RESULT ===\n";
if ($has_content && !$marked_incomplete) {
    echo "SUCCESS: Has content, marked complete\n";
} elseif ($has_content && $marked_incomplete) {
    echo "BUG: Has content but marked incomplete!\n";
} elseif (!$has_content && $marked_incomplete) {
    echo "OK: No content, marked incomplete\n";
} else {
    echo "ISSUE: No content but marked complete\n";
}

wp_delete_post($bom_id, true);
echo "\nCleaned up\n";

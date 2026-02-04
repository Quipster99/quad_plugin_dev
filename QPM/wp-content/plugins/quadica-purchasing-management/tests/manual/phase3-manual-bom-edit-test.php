<?php
/**
 * Phase 3 Manual Test: Verify manual BOM edits trigger Required SKU updates
 *
 * This test verifies that when an admin manually edits an order BOM through
 * the WordPress admin, the quadica_bom_modified hook fires and Required SKUs
 * are updated correctly.
 *
 * TEST PROCEDURE:
 *
 * 1. Find or create a test order with status 'process'
 * 2. Verify the order has a BOM with components
 * 3. Record initial Required SKU quantities
 * 4. Manually edit the BOM (add/remove/change components)
 * 5. Verify quadica_bom_modified hook fired
 * 6. Verify Required SKU quantities updated correctly
 *
 * EXPECTED RESULTS:
 * - Manual component addition increases Required SKU
 * - Manual component removal decreases Required SKU
 * - Manual quantity change updates Required SKU delta
 * - No double-counting (automated + manual)
 *
 * @package QuadicaPurchasingManagement
 */

// This file should be executed via WP-CLI or included in a test context
if (!defined('ABSPATH')) {
    die('Direct access not permitted');
}

echo "\n=== Phase 3: Manual BOM Edit Test ===\n\n";

// Step 1: Find a test order with status 'process'
echo "Step 1: Finding test order with 'process' status...\n";

$test_orders = wc_get_orders([
    'status' => 'process',
    'limit' => 5,
    'orderby' => 'ID',
    'order' => 'DESC',
]);

if (empty($test_orders)) {
    echo "❌ No orders with 'process' status found.\n";
    echo "   Please create a test order and set its status to 'process'.\n";
    exit(1);
}

$test_order = $test_orders[0];
$order_id = $test_order->get_id();
echo "✓ Found test order: #{$order_id}\n";

// Step 2: Check if order has a BOM
echo "\nStep 2: Checking for existing BOM...\n";

$bom_query = get_posts([
    'post_type' => 'quad_order_bom',
    'post_status' => 'any',
    'posts_per_page' => 1,
    'meta_query' => [
        [
            'key' => '_qpm_order_id',
            'value' => $order_id,
            'compare' => '=',
        ],
    ],
]);

if (empty($bom_query)) {
    echo "❌ No BOM found for order #{$order_id}\n";
    echo "   Order must have generated a BOM first.\n";
    echo "   Try transitioning the order to 'process' status to trigger BOM generation.\n";
    exit(1);
}

$bom_id = $bom_query[0]->ID;
echo "✓ Found BOM: #{$bom_id}\n";

// Step 3: Check BOM has components
echo "\nStep 3: Checking BOM components...\n";

if (!function_exists('get_field')) {
    echo "❌ ACF not available\n";
    exit(1);
}

$non_led_components = get_field('non_led_components', $bom_id, false);
$leds = get_field('leds_and_positions', $bom_id, false);

$component_count = 0;
if (is_array($non_led_components)) {
    $component_count += count($non_led_components);
}
if (is_array($leds)) {
    $component_count += count($leds);
}

echo "✓ BOM has {$component_count} components\n";

// Display current components
if (is_array($non_led_components) && !empty($non_led_components)) {
    echo "\n   Non-LED Components:\n";
    foreach ($non_led_components as $idx => $comp) {
        if (!is_array($comp)) {
            continue;
        }
        $sku = $comp['component_sku'] ?? '';
        $qty = $comp['qty'] ?? 0;
        echo "   - [{$idx}] {$sku} (qty: {$qty})\n";
    }
}

if (is_array($leds) && !empty($leds)) {
    echo "\n   LEDs:\n";
    foreach ($leds as $idx => $led) {
        if (!is_array($led)) {
            continue;
        }
        $sku = $led['led_sku'] ?? '';
        $pos = $led['position'] ?? '';
        echo "   - [{$idx}] {$sku} (position: {$pos})\n";
    }
}

// Step 4: Check Required SKU state before edit
echo "\n\nStep 4: Checking Required SKU state BEFORE manual edit...\n";

$stock_monitor_state = get_option('qpm_stock_monitor_state', []);
$skus_before = $stock_monitor_state['skus'] ?? [];

echo "✓ Stock Monitor has " . count($skus_before) . " SKUs tracked\n";

// Display a few sample SKUs
$sample_skus = array_slice($skus_before, 0, 3, true);
if (!empty($sample_skus)) {
    echo "\n   Sample SKUs:\n";
    foreach ($sample_skus as $key => $sku_data) {
        $sku = $sku_data['sku'] ?? $key;
        $pending = $sku_data['pending_quantity'] ?? 0;
        $kind = $sku_data['kind'] ?? 'unknown';
        echo "   - {$sku}: {$pending} required ({$kind})\n";
    }
}

// Step 5: Instructions for manual testing
echo "\n\n=== MANUAL TEST INSTRUCTIONS ===\n\n";
echo "The implementation has been deployed. To complete testing:\n\n";
echo "1. Navigate to WordPress admin on staging site\n";
echo "2. Go to Order BOM edit screen for BOM #{$bom_id}\n";
echo "   URL: https://env-luxeonstarleds-clux.kinsta.cloud/wp-admin/post.php?post={$bom_id}&action=edit\n\n";
echo "3. Manually edit the BOM:\n";
echo "   a) Add a new component (e.g., TEST-COMP-001, qty: 5)\n";
echo "   b) OR modify an existing component quantity\n";
echo "   c) OR remove a component\n\n";
echo "4. Click 'Update' to save the BOM\n\n";
echo "5. Check the logs for:\n";
echo "   - 'Fired quadica_bom_modified hook for manual edit of BOM {$bom_id}'\n";
echo "   - 'Stock monitor ingested 1 BOM modified records'\n\n";
echo "6. Verify Required SKU CPT updated:\n";
echo "   - Go to Required SKUs admin page\n";
echo "   - Find the TEST-COMP-001 SKU (or modified SKU)\n";
echo "   - Verify quantity increased/decreased as expected\n\n";

echo "=== AUTOMATED VERIFICATION ===\n\n";
echo "To verify the hook is registered, run:\n";
echo "  wp eval 'global \$wp_filter; print_r(\$wp_filter[\"quadica_bom_modified\"] ?? \"Not registered\");'\n\n";

echo "=== TEST COMPLETE ===\n\n";
echo "Status: Code deployed and ready for manual verification\n";
echo "Next: Perform manual edit test as described above\n\n";

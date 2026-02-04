<?php
/**
 * Find orders with template SKUs for testing
 */

global $wpdb;

// Get template SKUs that have content
$templates = $wpdb->get_results("
    SELECT p.ID, pm.meta_value as sku
    FROM {$wpdb->posts} p
    JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = 'sku'
    WHERE p.post_type = 'quad_bom_template'
    AND p.post_status = 'publish'
    AND pm.meta_value != ''
");

$template_skus_with_content = [];
foreach ($templates as $t) {
    $non_led = get_field('non_led_components', $t->ID);
    $leds = get_field('leds_and_positions', $t->ID);
    if ((is_array($non_led) && count($non_led) > 0) || (is_array($leds) && count($leds) > 0)) {
        $template_skus_with_content[$t->sku] = $t->ID;
    }
}

echo "Templates with content: " . count($template_skus_with_content) . "\n\n";

// Check recent orders for matching SKUs
$orders = wc_get_orders(['limit' => 100, 'orderby' => 'date', 'order' => 'DESC']);
$found = [];

foreach ($orders as $order) {
    foreach ($order->get_items() as $item) {
        $product = $item->get_product();
        if (!$product) continue;
        $sku = $product->get_sku();
        if (isset($template_skus_with_content[$sku]) && !isset($found[$sku])) {
            $found[$sku] = [
                'order_id' => $order->get_id(),
                'item_id' => $item->get_id(),
                'template_id' => $template_skus_with_content[$sku]
            ];
        }
        if (count($found) >= 5) break 2;
    }
}

echo "Orders with template SKUs (that have content):\n";
foreach ($found as $sku => $info) {
    echo "  SKU: $sku\n";
    echo "    Order: #{$info['order_id']}, Item: #{$info['item_id']}\n";
    echo "    Template: #{$info['template_id']}\n\n";
}

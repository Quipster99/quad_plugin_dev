<?php
/**
 * Quick debug test for BOM generation
 */

// Find a BOM product
$args = [
    'post_type' => 'product',
    'post_status' => 'publish',
    'posts_per_page' => 1,
    'fields' => 'ids',
    'meta_query' => [
        [
            'key' => 'product_type',
            'value' => ['led_module', 'color_mixer', 'special_order'],
            'compare' => 'IN',
        ],
    ],
];

$products = get_posts($args);
if (empty($products)) {
    echo "No BOM products found\n";
    exit(1);
}

$product = wc_get_product($products[0]);
echo "Product: {$product->get_name()}\n";
echo "SKU: {$product->get_sku()}\n";
echo "Product Type: " . $product->get_meta('product_type') . "\n";
echo "\n";

// Create order in process status
$order = wc_create_order(['status' => 'process']);
$order->add_product($product, 1);
$order->calculate_totals();
$order->save();

echo "Created order: {$order->get_id()}\n";
echo "Order status: {$order->get_status()}\n";
echo "\n";

// Wait a moment for hooks
sleep(2);

// Check for BOMs
$bom_query = new WP_Query([
    'post_type' => 'quad_order_bom',
    'post_status' => 'any',
    'posts_per_page' => -1,
    'fields' => 'ids',
    'meta_query' => [
        [
            'key' => '_qpm_order_id',
            'value' => $order->get_id(),
            'compare' => '=',
        ],
    ],
]);

echo "BOMs found: " . count($bom_query->posts) . "\n";

if ($bom_query->posts) {
    foreach ($bom_query->posts as $bom_id) {
        echo "BOM {$bom_id}:\n";
        echo "  _qpm_order_id: " . get_post_meta($bom_id, '_qpm_order_id', true) . "\n";
        echo "  _qpm_item_id: " . get_post_meta($bom_id, '_qpm_item_id', true) . "\n";
    }
}

// Try legacy key too
$legacy_bom_query = new WP_Query([
    'post_type' => 'quad_order_bom',
    'post_status' => 'any',
    'posts_per_page' => -1,
    'fields' => 'ids',
    'meta_query' => [
        [
            'key' => '_order_id',
            'value' => $order->get_id(),
            'compare' => '=',
        ],
    ],
]);

echo "\nBOMs found with legacy key (_order_id): " . count($legacy_bom_query->posts) . "\n";

// Check action hooks
echo "\nChecking hooks:\n";
echo "woocommerce_new_order: " . (has_action('woocommerce_new_order') ? 'Registered' : 'NOT registered') . "\n";
echo "woocommerce_save_order_items: " . (has_action('woocommerce_save_order_items') ? 'Registered' : 'NOT registered') . "\n";
echo "woocommerce_order_status_changed: " . (has_action('woocommerce_order_status_changed') ? 'Registered' : 'NOT registered') . "\n";

// Cleanup
wp_delete_post($order->get_id(), true);
echo "\nTest order deleted\n";

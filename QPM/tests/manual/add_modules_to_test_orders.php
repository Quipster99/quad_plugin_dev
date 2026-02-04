<?php
/**
 * Add Module Products to Test Orders
 *
 * Find products with BOMs and add them to test orders
 * Usage: wp eval-file add_modules_to_test_orders.php
 */

echo "=== Adding Modules to Test Orders ===" . PHP_EOL . PHP_EOL;

// Find products with BOMs
echo "Finding products with BOMs..." . PHP_EOL;

$products_with_boms = [];

$all_products = get_posts([
    'post_type' => 'product',
    'posts_per_page' => 500,
    'post_status' => 'publish',
]);

foreach ($all_products as $product) {
    // Check for BOM template field (indicates this product uses BOMs)
    $bom_template = get_field('bom_template', $product->ID);

    if ($bom_template) {
        $product_obj = wc_get_product($product->ID);

        if ($product_obj && $product_obj->is_purchasable()) {
            $products_with_boms[] = [
                'id' => $product->ID,
                'name' => $product->post_title,
                'sku' => $product_obj->get_sku(),
                'price' => $product_obj->get_price(),
                'bom_template' => is_array($bom_template) ? $bom_template['post_title'] : $bom_template,
            ];
        }
    }
}

echo "Found " . count($products_with_boms) . " products with BOMs" . PHP_EOL . PHP_EOL;

if (empty($products_with_boms)) {
    echo "No products with BOMs found." . PHP_EOL;
    exit;
}

// Get test order IDs
$batch1 = range(277299, 277318);
$batch2 = range(277333, 277352);
$test_order_ids = array_merge($batch1, $batch2);

echo "Adding modules to test orders..." . PHP_EOL . PHP_EOL;

$orders_updated = 0;
$total_items_added = 0;

foreach ($test_order_ids as $order_id) {
    $order = wc_get_order($order_id);

    if (!$order) {
        continue;
    }

    // Add 1-3 random module products to each order
    $num_modules_to_add = rand(1, 3);
    $items_added = 0;

    for ($i = 0; $i < $num_modules_to_add; $i++) {
        $module = $products_with_boms[array_rand($products_with_boms)];

        // Random quantity between 5-20 to generate good Required SKU numbers
        $quantity = rand(5, 20);

        $product = wc_get_product($module['id']);
        $order->add_product($product, $quantity);

        echo "  + {$module['name']} (SKU: {$module['sku']}) x{$quantity} - BOM: {$module['bom_template']}" . PHP_EOL;

        $items_added++;
        $total_items_added++;
    }

    // Recalculate totals
    $order->calculate_totals();
    $order->add_order_note("Added {$items_added} module products with BOMs for testing");
    $order->save();

    echo "✓ Order #{$order_id} updated - added {$items_added} modules, new total: \${$order->get_total()}" . PHP_EOL . PHP_EOL;
    $orders_updated++;
}

echo "=== Summary ===" . PHP_EOL;
echo "Orders updated: $orders_updated" . PHP_EOL;
echo "Total module items added: $total_items_added" . PHP_EOL;
echo PHP_EOL . "Note: Required SKUs will be generated when orders are processed." . PHP_EOL;

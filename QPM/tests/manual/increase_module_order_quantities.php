<?php
/**
 * Increase Quantities in Module Orders
 *
 * Find test orders with modules (products with BOMs) and increase quantities
 * to generate more Required SKUs
 * Usage: wp eval-file increase_module_order_quantities.php
 */

echo "=== Increasing Module Order Quantities ===" . PHP_EOL . PHP_EOL;

// Get test order IDs
$batch1 = range(277299, 277318);
$batch2 = range(277333, 277352);
$test_order_ids = array_merge($batch1, $batch2);

echo "Checking " . count($test_order_ids) . " test orders for modules..." . PHP_EOL . PHP_EOL;

$orders_updated = 0;
$total_quantity_added = 0;

foreach ($test_order_ids as $order_id) {
    $order = wc_get_order($order_id);

    if (!$order) {
        continue;
    }

    $has_modules = false;
    $items_updated = 0;

    // Check each item in the order
    foreach ($order->get_items() as $item_id => $item) {
        $product_id = $item->get_product_id();
        $product = wc_get_product($product_id);

        if (!$product) {
            continue;
        }

        // Check if product has a BOM (is a module/assembly)
        $has_bom = get_field('bom_components', $product_id);

        if ($has_bom && is_array($has_bom) && !empty($has_bom)) {
            $has_modules = true;

            // Get current quantity
            $current_qty = $item->get_quantity();

            // Increase quantity by 5-15 units (random)
            $increase = rand(5, 15);
            $new_qty = $current_qty + $increase;

            // Update the item quantity
            $item->set_quantity($new_qty);
            $item->save();

            echo "  - {$product->get_name()} (SKU: {$product->get_sku()}): {$current_qty} → {$new_qty} (+{$increase})" . PHP_EOL;

            $items_updated++;
            $total_quantity_added += $increase;
        }
    }

    if ($has_modules && $items_updated > 0) {
        // Recalculate order totals
        $order->calculate_totals();
        $order->add_order_note("Order quantities increased for testing - added {$items_updated} module items");
        $order->save();

        echo "✓ Order #{$order_id} updated - {$items_updated} module items increased, new total: \${$order->get_total()}" . PHP_EOL . PHP_EOL;
        $orders_updated++;
    }
}

echo "=== Summary ===" . PHP_EOL;
echo "Orders with modules updated: $orders_updated" . PHP_EOL;
echo "Total quantity added: $total_quantity_added units" . PHP_EOL;

if ($orders_updated > 0) {
    echo PHP_EOL . "Note: Required SKUs will be regenerated when orders are processed." . PHP_EOL;
}

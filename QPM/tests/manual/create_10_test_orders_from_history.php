<?php
/**
 * Create 10 Test Orders from Historical Orders
 *
 * Copy real orders from the past year that contain LED modules
 * and create test versions with Process status
 * Usage: wp eval-file create_10_test_orders_from_history.php
 */

echo "=== Creating 10 Test Orders from Historical Data ===" . PHP_EOL . PHP_EOL;

// Find orders from the past year that contain products with BOM templates (LED modules)
echo "Finding historical orders with LED modules..." . PHP_EOL;

$one_year_ago = strtotime('-1 year');

$historical_orders = wc_get_orders([
    'limit' => 200,
    'date_created' => '>=' . $one_year_ago,
    'status' => ['completed', 'processing'],
    'orderby' => 'date',
    'order' => 'DESC',
]);

echo "Found " . count($historical_orders) . " orders from past year" . PHP_EOL;

// Filter orders that contain products with BOM templates
$orders_with_modules = [];

foreach ($historical_orders as $order) {
    foreach ($order->get_items() as $item) {
        $product_id = $item->get_product_id();
        $bom_template = get_field('bom_template', $product_id);

        if ($bom_template) {
            $orders_with_modules[] = $order;
            break; // Found at least one module, add this order
        }
    }

    if (count($orders_with_modules) >= 10) {
        break;
    }
}

echo "Found " . count($orders_with_modules) . " orders with LED modules" . PHP_EOL . PHP_EOL;

// If we didn't find enough orders with modules, use any orders and we'll add modules
if (count($orders_with_modules) < 10) {
    echo "Not enough orders with modules found. Will use regular orders and add LED modules." . PHP_EOL . PHP_EOL;
    $orders_with_modules = array_slice($historical_orders, 0, 10);
}

// Get available LED module products
$module_products = [];
$all_products = get_posts([
    'post_type' => 'product',
    'posts_per_page' => 100,
    'post_status' => 'publish',
]);

foreach ($all_products as $product) {
    $bom_template = get_field('bom_template', $product->ID);
    if ($bom_template) {
        $product_obj = wc_get_product($product->ID);
        if ($product_obj && $product_obj->is_purchasable()) {
            $module_products[] = [
                'id' => $product->ID,
                'name' => $product->post_title,
                'sku' => $product_obj->get_sku(),
            ];
        }
    }
}

echo "Found " . count($module_products) . " available LED module products" . PHP_EOL . PHP_EOL;

// Create test orders based on historical orders
echo "Creating test orders..." . PHP_EOL . PHP_EOL;

$created_orders = [];
$order_counter = 1;

foreach ($orders_with_modules as $source_order) {
    try {
        // Create new order
        $new_order = wc_create_order();

        // Set billing info with test prefix
        $new_order->set_billing_first_name('Test');
        $new_order->set_billing_last_name('Customer ' . $order_counter);
        $new_order->set_billing_email('test.order.' . $order_counter . '@example.com');
        $new_order->set_billing_company('Test Company ' . $order_counter);
        $new_order->set_billing_address_1($source_order->get_billing_address_1());
        $new_order->set_billing_city($source_order->get_billing_city());
        $new_order->set_billing_state($source_order->get_billing_state());
        $new_order->set_billing_postcode($source_order->get_billing_postcode());
        $new_order->set_billing_country($source_order->get_billing_country());
        $new_order->set_billing_phone('555-123-' . str_pad($order_counter, 4, '0', STR_PAD_LEFT));

        // Copy items from source order
        $item_count = 0;
        $module_count = 0;

        foreach ($source_order->get_items() as $item) {
            $product_id = $item->get_product_id();
            $product = wc_get_product($product_id);

            if (!$product) {
                continue;
            }

            $quantity = $item->get_quantity();
            $new_order->add_product($product, $quantity);

            $bom_template = get_field('bom_template', $product_id);
            if ($bom_template) {
                $module_count++;
                echo "  + {$product->get_name()} (SKU: {$product->get_sku()}) x{$quantity} [LED Module]" . PHP_EOL;
            } else {
                echo "  + {$product->get_name()} (SKU: {$product->get_sku()}) x{$quantity}" . PHP_EOL;
            }

            $item_count++;
        }

        // Add LED modules to ensure each order has them
        if ($module_count == 0 && !empty($module_products)) {
            echo "  [Adding LED modules to order...]" . PHP_EOL;

            // Add 1-2 random LED modules
            $num_to_add = rand(1, 2);
            for ($i = 0; $i < $num_to_add; $i++) {
                $module = $module_products[array_rand($module_products)];
                $quantity = rand(5, 15);

                $product = wc_get_product($module['id']);
                $new_order->add_product($product, $quantity);

                echo "  + {$module['name']} (SKU: {$module['sku']}) x{$quantity} [LED Module - Added]" . PHP_EOL;

                $module_count++;
                $item_count++;
            }
        }

        // Calculate totals
        $new_order->calculate_totals();

        // Set to Process status
        $new_order->set_status('process', 'Test order created from historical order #' . $source_order->get_id());

        // Add order note
        $new_order->add_order_note("Test order copied from historical order #{$source_order->get_id()} - Contains {$module_count} LED modules");

        // Save order
        $new_order->save();

        echo "✓ Created test order #{$new_order->get_id()} - {$item_count} items, {$module_count} modules, \${$new_order->get_total()}" . PHP_EOL;
        echo "  (Copied from order #{$source_order->get_id()})" . PHP_EOL . PHP_EOL;

        $created_orders[] = [
            'id' => $new_order->get_id(),
            'source' => $source_order->get_id(),
            'items' => $item_count,
            'modules' => $module_count,
            'total' => $new_order->get_total(),
        ];

        $order_counter++;

    } catch (Exception $e) {
        echo "✗ Failed to create order from #{$source_order->get_id()}: " . $e->getMessage() . PHP_EOL . PHP_EOL;
    }
}

echo "=== Summary ===" . PHP_EOL;
echo "Successfully created: " . count($created_orders) . " test orders" . PHP_EOL;

if (!empty($created_orders)) {
    echo PHP_EOL . "Order IDs: ";
    $ids = array_map(function($o) { return $o['id']; }, $created_orders);
    echo implode(', ', $ids) . PHP_EOL;

    $total_modules = array_sum(array_map(function($o) { return $o['modules']; }, $created_orders));
    echo "Total LED modules: $total_modules" . PHP_EOL;
}

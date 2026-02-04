<?php
/**
 * Create Test Orders with Active Products
 *
 * Creates 20 test orders with a variety of active products
 * Usage: wp eval-file create_test_orders.php
 */

echo "=== Creating Test Orders ===" . PHP_EOL . PHP_EOL;

// Find active products (not discontinued)
echo "Finding active products..." . PHP_EOL;

$active_products = get_posts([
    'post_type' => 'product',
    'posts_per_page' => 100,
    'post_status' => 'publish',
    'meta_query' => [
        'relation' => 'OR',
        [
            'key' => '_stock_status',
            'value' => 'instock',
            'compare' => '='
        ],
        [
            'key' => '_stock_status',
            'compare' => 'NOT EXISTS'
        ]
    ],
    'orderby' => 'rand',
]);

// Filter out discontinued products (those with 'discontinued' in title or meta)
$filtered_products = [];
foreach ($active_products as $product) {
    $title = strtolower($product->post_title);
    $sku = get_post_meta($product->ID, '_sku', true);

    // Skip if discontinued in title or SKU
    if (stripos($title, 'discontinued') !== false || stripos($sku, 'discontinued') !== false) {
        continue;
    }

    // Get product object
    $product_obj = wc_get_product($product->ID);
    if (!$product_obj || !$product_obj->is_purchasable()) {
        continue;
    }

    $filtered_products[] = [
        'id' => $product->ID,
        'name' => $product->post_title,
        'price' => $product_obj->get_price(),
        'sku' => $sku,
    ];

    if (count($filtered_products) >= 50) {
        break;
    }
}

echo "Found " . count($filtered_products) . " active purchasable products" . PHP_EOL . PHP_EOL;

if (count($filtered_products) < 10) {
    echo "Not enough active products found to create diverse test orders." . PHP_EOL;
    exit;
}

// Test customer data
$test_customers = [
    ['first' => 'Test', 'last' => 'Customer 1', 'email' => 'test.customer1@example.com', 'company' => 'Test Company A'],
    ['first' => 'Test', 'last' => 'Customer 2', 'email' => 'test.customer2@example.com', 'company' => 'Test Company B'],
    ['first' => 'Test', 'last' => 'Customer 3', 'email' => 'test.customer3@example.com', 'company' => 'Test Company C'],
    ['first' => 'Test', 'last' => 'Customer 4', 'email' => 'test.customer4@example.com', 'company' => 'Test Company D'],
    ['first' => 'Test', 'last' => 'Customer 5', 'email' => 'test.customer5@example.com', 'company' => 'Test Company E'],
];

echo "Creating 20 test orders..." . PHP_EOL . PHP_EOL;

$created_orders = [];
$failed = 0;

for ($i = 0; $i < 20; $i++) {
    try {
        // Create order
        $order = wc_create_order();

        // Select random customer
        $customer = $test_customers[array_rand($test_customers)];

        // Set billing info
        $order->set_billing_first_name($customer['first']);
        $order->set_billing_last_name($customer['last']);
        $order->set_billing_email($customer['email']);
        $order->set_billing_company($customer['company']);
        $order->set_billing_address_1('123 Test Street');
        $order->set_billing_city('Test City');
        $order->set_billing_state('CA');
        $order->set_billing_postcode('12345');
        $order->set_billing_country('US');
        $order->set_billing_phone('555-123-4567');

        // Add 1-5 random products to order
        $num_products = rand(1, 5);
        $total = 0;

        for ($j = 0; $j < $num_products; $j++) {
            $product = $filtered_products[array_rand($filtered_products)];
            $quantity = rand(1, 10);

            $order->add_product(wc_get_product($product['id']), $quantity);
            $total += $product['price'] * $quantity;
        }

        // Calculate totals
        $order->calculate_totals();

        // Set order status
        $statuses = ['processing', 'completed', 'on-hold'];
        $order->set_status($statuses[array_rand($statuses)]);

        // Add order note
        $order->add_order_note('Test order created for development purposes');

        // Save order
        $order->save();

        $created_orders[] = [
            'id' => $order->get_id(),
            'customer' => $customer['first'] . ' ' . $customer['last'],
            'email' => $customer['email'],
            'total' => $order->get_total(),
            'items' => $order->get_item_count(),
            'status' => $order->get_status(),
        ];

        echo "✓ Created order #{$order->get_id()} - {$customer['first']} {$customer['last']} - \${$order->get_total()} ({$order->get_item_count()} items)" . PHP_EOL;

    } catch (Exception $e) {
        echo "✗ Failed to create order: " . $e->getMessage() . PHP_EOL;
        $failed++;
    }
}

echo PHP_EOL . "=== Summary ===" . PHP_EOL;
echo "Successfully created: " . count($created_orders) . " orders" . PHP_EOL;
echo "Failed: $failed" . PHP_EOL;

if (!empty($created_orders)) {
    echo PHP_EOL . "Order IDs: ";
    $ids = array_map(function($o) { return $o['id']; }, $created_orders);
    echo implode(', ', $ids) . PHP_EOL;
}

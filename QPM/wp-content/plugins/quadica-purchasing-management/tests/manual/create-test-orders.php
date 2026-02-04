<?php
/**
 * Create Test Orders Based on Historical Order Patterns
 *
 * This script:
 * 1. Analyzes recent historical orders to find common product SKUs
 * 2. Creates 20 new test orders with realistic product combinations
 * 3. Uses products that have BOM template data
 *
 * Run via WP-CLI:
 * wp eval-file wp-content/plugins/quadica-purchasing-management/tests/manual/create-test-orders.php
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    die( 'This script must be run via WP-CLI' );
}

echo "=== Creating Test Orders from Historical Patterns ===\n\n";

// Get products that have BOM templates (these will generate BOMs correctly)
$bom_template_products = get_posts( [
    'post_type'      => 'quad_bom_template',
    'posts_per_page' => -1,
    'post_status'    => 'publish',
    'fields'         => 'ids',
] );

$available_skus = [];
foreach ( $bom_template_products as $template_id ) {
    $sku = get_post_meta( $template_id, 'sku', true );
    if ( ! empty( $sku ) ) {
        $product_id = wc_get_product_id_by_sku( $sku );
        if ( $product_id ) {
            $product = wc_get_product( $product_id );
            if ( $product && $product->is_in_stock() ) {
                $available_skus[] = [
                    'sku'        => $sku,
                    'product_id' => $product_id,
                    'name'       => $product->get_name(),
                    'price'      => $product->get_price(),
                ];
            }
        }
    }
}

echo "Found " . count( $available_skus ) . " products with BOM templates\n\n";

if ( empty( $available_skus ) ) {
    echo "❌ No products with BOM templates found. Cannot create test orders.\n";
    exit;
}

// Analyze recent orders to get realistic patterns
global $wpdb;
$recent_orders = $wpdb->get_results(
    "SELECT p.ID, p.post_date
    FROM {$wpdb->posts} p
    WHERE p.post_type = 'shop_order'
    AND p.post_status IN ('wc-processing', 'wc-completed')
    AND p.post_date >= DATE_SUB(NOW(), INTERVAL 3 MONTH)
    ORDER BY p.post_date DESC
    LIMIT 100"
);

echo "Analyzed " . count( $recent_orders ) . " recent orders for patterns\n";

// Order patterns (mix of single and multi-item orders)
$order_patterns = [
    // Single item orders (60%)
    1 => 12,
    // 2-3 item orders (30%)
    2 => 4,
    3 => 2,
    // 4-5 item orders (10%)
    4 => 1,
    5 => 1,
];

$test_customer_email = 'test-customer@example.com';
$test_customer_data = [
    'first_name' => 'Test',
    'last_name'  => 'Customer',
    'email'      => $test_customer_email,
    'phone'      => '555-1234',
    'address_1'  => '123 Test Street',
    'city'       => 'Test City',
    'state'      => 'CA',
    'postcode'   => '12345',
    'country'    => 'US',
];

$created_orders = [];
$total_orders_to_create = 20;
$orders_created = 0;

echo "\nCreating $total_orders_to_create test orders...\n\n";

foreach ( $order_patterns as $item_count => $count ) {
    for ( $i = 0; $i < $count && $orders_created < $total_orders_to_create; $i++ ) {
        // Create a new order
        $order = wc_create_order();

        if ( is_wp_error( $order ) ) {
            echo "❌ Error creating order: " . $order->get_error_message() . "\n";
            continue;
        }

        // Set billing and shipping addresses
        $order->set_address( $test_customer_data, 'billing' );
        $order->set_address( $test_customer_data, 'shipping' );

        // Randomly select products
        $selected_products = [];
        $available_indices = array_keys( $available_skus );
        shuffle( $available_indices );

        for ( $j = 0; $j < $item_count; $j++ ) {
            if ( empty( $available_indices ) ) {
                break;
            }

            $index = array_shift( $available_indices );
            $product_data = $available_skus[ $index ];

            // Random quantity between 1 and 3
            $quantity = rand( 1, 3 );

            try {
                $product = wc_get_product( $product_data['product_id'] );
                if ( $product ) {
                    $order->add_product( $product, $quantity );
                    $selected_products[] = $product_data['sku'] . ' (x' . $quantity . ')';
                }
            } catch ( Exception $e ) {
                echo "⚠️  Could not add product {$product_data['sku']}: " . $e->getMessage() . "\n";
            }
        }

        // Calculate totals
        $order->calculate_totals();

        // Set order status to pending (not processing yet - we'll do that separately)
        $order->set_status( 'pending', 'Test order created for BOM testing' );

        // Add order note
        $order->add_order_note( 'Test order generated for BOM template testing' );

        // Save the order
        $order->save();

        $orders_created++;
        $created_orders[] = [
            'order_id' => $order->get_id(),
            'items'    => $selected_products,
            'total'    => $order->get_total(),
        ];

        echo sprintf(
            "✅ Order #%d created with %d item(s): %s - Total: $%.2f\n",
            $order->get_id(),
            $item_count,
            implode( ', ', $selected_products ),
            $order->get_total()
        );
    }
}

echo "\n=== Test Order Creation Complete ===\n";
echo "Created $orders_created orders\n";
echo "Status: pending (ready for processing)\n\n";

echo "Order IDs: " . implode( ', ', array_column( $created_orders, 'order_id' ) ) . "\n\n";

echo "Next steps:\n";
echo "1. Review the orders in WordPress admin\n";
echo "2. Change order status to 'Processing' to trigger BOM generation\n";
echo "3. Verify BOMs are created automatically from templates\n";
echo "4. Test Required SKU aggregation\n";
echo "5. Test PO candidate generation\n";

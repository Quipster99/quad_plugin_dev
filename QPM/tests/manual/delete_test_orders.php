<?php
/**
 * Delete Test Orders
 *
 * Find and delete test orders created for development
 * Usage: wp eval-file delete_test_orders.php
 */

echo "=== Finding Test Orders ===" . PHP_EOL . PHP_EOL;

// Get all WooCommerce orders
$orders = wc_get_orders([
    'limit' => -1,
    'orderby' => 'date',
    'order' => 'DESC',
    'return' => 'ids',
]);

echo "Total orders found: " . count($orders) . PHP_EOL . PHP_EOL;

// Look for test orders (typically have test in customer name, email, or are recent with specific patterns)
$test_orders = [];

foreach ($orders as $order_id) {
    $order = wc_get_order($order_id);
    if (!$order) {
        continue;
    }

    // Skip refunds
    if ($order->get_type() === 'shop_order_refund') {
        continue;
    }

    // Check for test indicators
    $billing_email = $order->get_billing_email();
    $billing_first_name = $order->get_billing_first_name();
    $billing_last_name = $order->get_billing_last_name();
    $order_key = $order->get_order_key();

    $is_test = false;

    // Check for "test" in email or name
    if (stripos($billing_email, 'test') !== false ||
        stripos($billing_first_name, 'test') !== false ||
        stripos($billing_last_name, 'test') !== false) {
        $is_test = true;
    }

    // Check for example.com or similar test domains
    if (stripos($billing_email, 'example.com') !== false ||
        stripos($billing_email, 'example.org') !== false) {
        $is_test = true;
    }

    if ($is_test) {
        $test_orders[] = [
            'id' => $order_id,
            'date' => $order->get_date_created()->date('Y-m-d H:i:s'),
            'email' => $billing_email,
            'name' => $billing_first_name . ' ' . $billing_last_name,
            'total' => $order->get_total(),
        ];
    }
}

echo "Found " . count($test_orders) . " test orders:" . PHP_EOL . PHP_EOL;

if (empty($test_orders)) {
    echo "No test orders found." . PHP_EOL;
    exit;
}

// Display what we found
foreach ($test_orders as $order) {
    echo "Order #{$order['id']}" . PHP_EOL;
    echo "  Date: {$order['date']}" . PHP_EOL;
    echo "  Customer: {$order['name']} ({$order['email']})" . PHP_EOL;
    echo "  Total: \${$order['total']}" . PHP_EOL;
    echo PHP_EOL;
}

// Limit to 20 most recent if more found
if (count($test_orders) > 20) {
    echo "Limiting deletion to 20 most recent test orders..." . PHP_EOL . PHP_EOL;
    $test_orders = array_slice($test_orders, 0, 20);
}

// Confirm deletion
echo "Deleting " . count($test_orders) . " test orders..." . PHP_EOL;

$deleted = 0;
$failed = 0;

foreach ($test_orders as $order) {
    $order_obj = wc_get_order($order['id']);
    if ($order_obj) {
        // Force delete (bypass trash)
        $result = $order_obj->delete(true);
        if ($result) {
            echo "✓ Deleted order #{$order['id']}" . PHP_EOL;
            $deleted++;
        } else {
            echo "✗ Failed to delete order #{$order['id']}" . PHP_EOL;
            $failed++;
        }
    }
}

echo PHP_EOL . "=== Summary ===" . PHP_EOL;
echo "Deleted: $deleted" . PHP_EOL;
echo "Failed: $failed" . PHP_EOL;

<?php
/**
 * Delete 40 Test Orders
 *
 * Deletes the specific test orders we created
 * Usage: wp eval-file delete_40_test_orders.php
 */

echo "=== Deleting 40 Test Orders ===" . PHP_EOL . PHP_EOL;

// Get test order IDs
$batch1 = range(277299, 277318);
$batch2 = range(277333, 277352);
$test_order_ids = array_merge($batch1, $batch2);

echo "Deleting " . count($test_order_ids) . " test orders..." . PHP_EOL . PHP_EOL;

$deleted = 0;
$failed = 0;
$not_found = 0;

foreach ($test_order_ids as $order_id) {
    $order = wc_get_order($order_id);

    if (!$order) {
        echo "✗ Order #{$order_id} not found" . PHP_EOL;
        $not_found++;
        continue;
    }

    // Force delete (bypass trash)
    $result = $order->delete(true);

    if ($result) {
        echo "✓ Deleted order #{$order_id}" . PHP_EOL;
        $deleted++;
    } else {
        echo "✗ Failed to delete order #{$order_id}" . PHP_EOL;
        $failed++;
    }
}

echo PHP_EOL . "=== Summary ===" . PHP_EOL;
echo "Deleted: $deleted" . PHP_EOL;
echo "Failed: $failed" . PHP_EOL;
echo "Not found: $not_found" . PHP_EOL;
echo "Total: " . count($test_order_ids) . PHP_EOL;

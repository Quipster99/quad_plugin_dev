<?php
/**
 * Set Test Orders to Processing Status
 *
 * Sets all recent test orders to "processing" status
 * Usage: wp eval-file set_test_orders_processing.php
 */

echo "=== Setting Test Orders to Process ===" . PHP_EOL . PHP_EOL;

// Get test order IDs (from the two batches we created)
$batch1 = range(277299, 277318); // First 20 orders
$batch2 = range(277333, 277352); // Second 20 orders
$test_order_ids = array_merge($batch1, $batch2);

echo "Updating " . count($test_order_ids) . " test orders" . PHP_EOL . PHP_EOL;

$updated = 0;
$skipped = 0;

foreach ($test_order_ids as $order_id) {
    $order = wc_get_order($order_id);

    if (!$order) {
        continue;
    }

    $current_status = $order->get_status();

    if ($current_status === 'process') {
        echo "- Order #{$order_id} already in Process status" . PHP_EOL;
        $skipped++;
        continue;
    }

    // Update to process
    $order->set_status('process', 'Status updated to Process for testing');
    $order->save();

    echo "✓ Order #{$order_id} updated: {$current_status} → process" . PHP_EOL;
    $updated++;
}

echo PHP_EOL . "=== Summary ===" . PHP_EOL;
echo "Updated: $updated" . PHP_EOL;
echo "Already in Process: $skipped" . PHP_EOL;
echo "Total: " . count($test_order_ids) . PHP_EOL;

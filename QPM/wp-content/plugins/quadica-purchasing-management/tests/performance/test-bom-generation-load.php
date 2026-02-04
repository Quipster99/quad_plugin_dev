<?php
require_once dirname(__DIR__, 2) . '/includes/autoloader.php';

use QuadicaPurchasingManagement\Core\Plugin;

Plugin::get_instance()->init();

$sku = 'PERF-BOM-TEST';
$product_id = wc_get_product_id_by_sku($sku);
if (!$product_id) {
    $product = new WC_Product_Simple();
    $product->set_name('Performance BOM Test Product');
    $product->set_sku($sku);
    $product->set_status('publish');
    $product->set_catalog_visibility('hidden');
    $product_id = $product->save();
}
update_post_meta($product_id, 'product_type', 'special_order');

$order_count = 100;
$start = microtime(true);

for ($i = 0; $i < $order_count; $i++) {
    $order = wc_create_order();
    $order->add_product(wc_get_product($product_id), 1);
    $order->calculate_totals();
    $order->save();
    $order->update_status('process');
}

$duration = microtime(true) - $start;

printf("Generated %d orders in %.2f seconds (%.2f seconds/order)\n", $order_count, $duration, $duration / $order_count);

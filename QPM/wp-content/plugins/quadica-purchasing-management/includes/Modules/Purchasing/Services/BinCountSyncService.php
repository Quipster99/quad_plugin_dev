<?php
/**
 * Keeps _qpm_bin_count synchronized with physical stock movements.
 *
 * The bin count represents actual physical inventory, separate from WooCommerce's
 * stock which may be reduced for order allocations before items physically ship.
 *
 * Bin count increases: When stock is received (PO receiving)
 * Bin count decreases: When production is complete (order transitions to Ready To Ship)
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use WC_Order;
use WC_Order_Item_Product;

class BinCountSyncService {
    /**
     * Register WordPress hooks.
     */
    public function register_hooks(): void {
        // Reduce bin count when orders transition to Ready To Ship (processing)
        // This is when production is complete and items physically leave the bin
        add_action('woocommerce_order_status_processing', [$this, 'reduce_bin_count_on_production_complete'], 20);
    }

    /**
     * Reduce bin count when order transitions to Ready To Ship (processing).
     *
     * This represents physical stock leaving the bin after production is complete.
     *
     * @param int $order_id WooCommerce order ID.
     */
    public function reduce_bin_count_on_production_complete(int $order_id): void {
        $order = wc_get_order($order_id);
        if (!$order instanceof WC_Order) {
            return;
        }

        // Skip if already processed to prevent double-counting
        // Orders may transition through processing multiple times
        $processed = $order->get_meta('_qpm_bin_count_reduced');
        if ($processed === 'yes') {
            return;
        }

        foreach ($order->get_items() as $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }

            $product = $item->get_product();
            if (!$product) {
                continue;
            }

            $product_id = $product->get_id();
            $quantity = $item->get_quantity();

            $this->reduce_bin_count($product_id, $quantity);
        }

        // Mark as processed
        $order->update_meta_data('_qpm_bin_count_reduced', 'yes');
        $order->save();

        error_log(sprintf(
            '[QPM Bin Count] Reduced bin counts for order #%d (production complete / ready to ship)',
            $order_id
        ));
    }

    /**
     * Reduce bin count for a product.
     *
     * @param int $product_id WooCommerce product ID.
     * @param int $quantity   Quantity to reduce.
     */
    private function reduce_bin_count(int $product_id, int $quantity): void {
        $current = get_post_meta($product_id, '_qpm_bin_count', true);

        // If bin count not set, initialize from _old_stock or WC stock
        if ($current === '' || $current === null) {
            $current = get_post_meta($product_id, '_old_stock', true);
            if ($current === '' || $current === null) {
                $product = wc_get_product($product_id);
                $current = $product ? $product->get_stock_quantity() : 0;
            }
        }

        $current = is_numeric($current) ? (int) $current : 0;
        $new_count = max(0, $current - $quantity);

        update_post_meta($product_id, '_qpm_bin_count', $new_count);

        // Keep legacy field in sync
        update_post_meta($product_id, '_old_stock', $new_count);

        error_log(sprintf(
            '[QPM Bin Count] Reduced product %d bin count: %d -> %d (qty: %d)',
            $product_id,
            $current,
            $new_count,
            $quantity
        ));
    }

    /**
     * Manually sync bin count to match WooCommerce stock.
     *
     * Use this to reset bin count if it has drifted.
     *
     * @param int $product_id WooCommerce product ID.
     */
    public function sync_bin_count_to_wc_stock(int $product_id): void {
        $product = wc_get_product($product_id);
        if (!$product) {
            return;
        }

        $wc_stock = $product->get_stock_quantity();
        $wc_stock = is_numeric($wc_stock) ? (int) $wc_stock : 0;

        update_post_meta($product_id, '_qpm_bin_count', $wc_stock);
        update_post_meta($product_id, '_old_stock', $wc_stock);

        error_log(sprintf(
            '[QPM Bin Count] Synced product %d bin count to WC stock: %d',
            $product_id,
            $wc_stock
        ));
    }

    /**
     * Set bin count to a specific value.
     *
     * Use for manual corrections or initial setup.
     *
     * @param int $product_id WooCommerce product ID.
     * @param int $count      New bin count value.
     */
    public function set_bin_count(int $product_id, int $count): void {
        $count = max(0, $count);

        update_post_meta($product_id, '_qpm_bin_count', $count);
        update_post_meta($product_id, '_old_stock', $count);

        error_log(sprintf(
            '[QPM Bin Count] Set product %d bin count to: %d',
            $product_id,
            $count
        ));
    }
}

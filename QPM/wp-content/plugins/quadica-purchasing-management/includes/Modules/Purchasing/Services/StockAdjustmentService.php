<?php
/**
 * Handles WooCommerce stock adjustments when SKUs are received.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Services\LoggingService;

class StockAdjustmentService {
    private LoggingService $logger;

    public function __construct(LoggingService $logger) {
        $this->logger = $logger;
    }

    public function register_hooks(): void {
        add_action('quadica_purchasing_sku_received', [$this, 'handle_sku_received'], 10, 2);
    }

    /**
     * Handle SKU received event and adjust WooCommerce stock.
     *
     * @param array $data Log data containing po_id, sku, qty_received, qty_change, notes.
     * @param int $log_id ID of the log entry.
     */
    public function handle_sku_received(array $data, int $log_id = 0): void {
        error_log('[QPM Stock Adjustment] Stock adjustment triggered');

        if (empty($data['po_id']) || empty($data['sku']) || !isset($data['qty_change'])) {
            error_log('[QPM Stock Adjustment] Missing required data for stock adjustment');
            return;
        }

        $po_id = intval($data['po_id']);
        $sku = $data['sku'];
        $delta = intval($data['qty_change']);

        if ($delta === 0) {
            error_log(sprintf('[QPM Stock Adjustment] No stock adjustment needed (delta is 0) for SKU: %s', $sku));
            return;
        }

        $this->adjust_product_stock($sku, $delta, $po_id);
    }

    /**
     * Adjust product stock by delta amount.
     *
     * @param string $sku Product SKU.
     * @param int $delta Amount to adjust (positive or negative).
     * @param int $po_id PO ID for logging.
     */
    private function adjust_product_stock(string $sku, int $delta, int $po_id): void {
        $product_id = wc_get_product_id_by_sku($sku);
        if (!$product_id) {
            error_log(sprintf('[QPM Stock Adjustment] No product found for SKU: %s', $sku));
            return;
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            error_log(sprintf('[QPM Stock Adjustment] Unable to load product %d for SKU: %s', $product_id, $sku));
            return;
        }

        $current_stock = $product->get_stock_quantity();
        $current_stock = is_numeric($current_stock) ? (int) $current_stock : 0;

        $new_stock = $current_stock + $delta;

        // Update stock using WooCommerce methods
        $product->set_stock_quantity($new_stock);
        $product->save();

        // Update physical bin count for reorder calculations
        // This represents actual stock in the bin, separate from WooCommerce's
        // stock which may be reduced for order allocations
        update_post_meta($product_id, '_qpm_bin_count', $new_stock);

        // Keep legacy field in sync for backwards compatibility
        update_post_meta($product_id, '_old_stock', $new_stock);

        error_log(sprintf(
            '[QPM Stock Adjustment] Stock adjusted - SKU: %s, PO: %d, Delta: %d, Old: %d, New: %d',
            $sku,
            $po_id,
            $delta,
            $current_stock,
            $new_stock
        ));
    }
}

<?php
/**
 * Handles quad_order_bom deletions so dependent systems can sync state.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Services;

use QuadicaPurchasingManagement\Services\LoggingService;
use WC_Order;
use WC_Order_Item_Product;

class BOMDeletionService {
    /**
     * Track BOM IDs deleted by automation so manual hook does not double fire.
     *
     * @var array<int,bool>
     */
    private static array $automation_guard = [];

    private ?LoggingService $logger;

    public function __construct(?LoggingService $logger = null) {
        $this->logger = $logger;
    }

    /**
     * Register WordPress hooks to observe BOM deletions.
     */
    public function register_hooks(): void {
        add_action('before_delete_post', [$this, 'handle_before_delete_post'], 10, 1);
    }

    /**
     * Mark a BOM deletion as automation-driven (prevents duplicate cleanup).
     */
    public static function guard_automation_deletion(int $bom_id): void {
        if ($bom_id > 0) {
            self::$automation_guard[$bom_id] = true;
        }
    }

    /**
     * Intercept BOM deletion and dispatch quadica_boms_removed when manual.
     */
    public function handle_before_delete_post(int $post_id): void {
        if (get_post_type($post_id) !== 'quad_order_bom') {
            return;
        }

        if (isset(self::$automation_guard[$post_id])) {
            unset(self::$automation_guard[$post_id]);
            return;
        }

        $order_id = (int) get_post_meta($post_id, '_qpm_order_id', true);
        $order_item_id = (int) get_post_meta($post_id, '_qpm_item_id', true);

        if ($order_id <= 0 || $order_item_id <= 0) {
            $this->log(sprintf(
                'Skipping manual BOM deletion hook for BOM %d due to missing order metadata.',
                $post_id
            ));
            return;
        }

        $order = wc_get_order($order_id);
        $removed_bom = [
            'bom_id'        => $post_id,
            'order_id'      => $order_id,
            'order_number'  => $order instanceof WC_Order ? $order->get_order_number() : '',
            'order_item_id' => $order_item_id,
            'sku'           => '',
            'quantity'      => 0,
        ];

        if ($order instanceof WC_Order) {
            $item = $order->get_item($order_item_id);
            if ($item instanceof WC_Order_Item_Product) {
                $removed_bom['quantity'] = (int) $item->get_quantity();
                $product = $item->get_product();
                $removed_bom['sku'] = $product ? (string) $product->get_sku() : '';
            }
        }

        do_action('quadica_boms_removed', [$removed_bom], $order);

        $this->log(sprintf(
            'Dispatched quadica_boms_removed for manual deletion of BOM %d (order %d item %d).',
            $post_id,
            $order_id,
            $order_item_id
        ));
    }

    private function log(string $message): void {
        if ($this->logger instanceof LoggingService) {
            $this->logger->info('[BOMDeletionService] ' . $message);
        }
    }
}


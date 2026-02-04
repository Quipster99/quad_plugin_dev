<?php
/**
 * Context object passed to BOM generation strategies.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Services;

use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;
use WC_Product;

class BOMGenerationContext {
    private WC_Order $order;

    private int $order_item_id;

    /**
     * Cached order item data extracted before strategies run.
     *
     * @var array<string, mixed>
     */
    private array $order_item_data;

    private ?int $existing_bom_id;

    private bool $force_regeneration;

    /**
     * @param WC_Order               $order              Full WooCommerce order instance.
     * @param int                    $order_item_id      Target line item identifier.
     * @param array<string, mixed>   $order_item_data    Normalised item data (sku, quantity, custom meta, etc.).
     * @param int|null               $existing_bom_id    An existing BOM post ID if one was already generated.
     * @param bool                   $force_regeneration Whether regeneration was explicitly requested.
     */
    public function __construct(
        WC_Order $order,
        int $order_item_id,
        array $order_item_data = [],
        ?int $existing_bom_id = null,
        bool $force_regeneration = false
    ) {
        $this->order = $order;
        $this->order_item_id = $order_item_id;
        $this->order_item_data = $order_item_data;
        $this->existing_bom_id = $existing_bom_id;
        $this->force_regeneration = $force_regeneration;
    }

    public function get_order(): WC_Order {
        return $this->order;
    }

    public function get_order_item_id(): int {
        return $this->order_item_id;
    }

    /**
     * @return array<string, mixed>
     */
    public function get_order_item_data(): array {
        return $this->order_item_data;
    }

    public function get_existing_bom_id(): ?int {
        return $this->existing_bom_id;
    }

    public function should_force_regeneration(): bool {
        return $this->force_regeneration;
    }

    public function get_order_item(): ?WC_Order_Item {
        return $this->order->get_item($this->order_item_id);
    }

    public function get_order_item_product(): ?WC_Product {
        $item = $this->get_order_item();
        if ($item instanceof WC_Order_Item_Product) {
            return $item->get_product();
        }

        return null;
    }

    public function get_order_item_sku(): string {
        $order_item_data = $this->get_order_item_data();
        if (!empty($order_item_data['sku'])) {
            return (string) $order_item_data['sku'];
        }

        $product = $this->get_order_item_product();

        return $product ? (string) $product->get_sku() : '';
    }

    public function get_order_item_quantity(): int {
        $item = $this->get_order_item();
        if ($item instanceof WC_Order_Item_Product) {
            return (int) $item->get_quantity();
        }

        $order_item_data = $this->get_order_item_data();

        return isset($order_item_data['quantity']) ? (int) $order_item_data['quantity'] : 0;
    }
}

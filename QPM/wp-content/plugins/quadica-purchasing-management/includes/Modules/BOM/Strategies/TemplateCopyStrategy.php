<?php
/**
 * Strategy to duplicate an existing BOM template for an order.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Strategies;

use QuadicaPurchasingManagement\Modules\BOM\Services\BOMGenerationContext;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMGenerationResult;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMRepository;
use WC_Order_Item_Product;
use WC_Product;

class TemplateCopyStrategy implements BOMGenerationStrategyInterface {
    private BOMRepository $repository;

    public function __construct(BOMRepository $repository) {
        $this->repository = $repository;
    }

    public function supports(BOMGenerationContext $context): bool {
        $item = $context->get_order_item();
        if (!$item instanceof WC_Order_Item_Product) {
            return false;
        }

        $product = $context->get_order_item_product();
        if ($this->is_color_mixer_product($product)) {
            // Color mixers stay manual; always fall back to placeholder generation.
            return false;
        }

        $sku = $context->get_order_item_sku();
        if ($sku === '') {
            return false;
        }

        return (bool) $this->repository->find_template_by_sku($sku);
    }

    public function generate(BOMGenerationContext $context): BOMGenerationResult {
        $item = $context->get_order_item();
        if (!$item instanceof WC_Order_Item_Product) {
            return new BOMGenerationResult(null, false, true, ['Order item is not a product line item.']);
        }

        $order = $context->get_order();
        $sku = $context->get_order_item_sku();
        $template_id = $this->repository->find_template_by_sku($sku);

        if (!$template_id) {
            return new BOMGenerationResult(null, false, true, [sprintf('No BOM template found for SKU %s.', $sku)]);
        }

        $post_title = $this->build_order_bom_title($order->get_order_number(), $item->get_id(), $sku);
        [$bom_id, $is_new] = $this->repository->ensure_order_bom($order, $item, [
            'post_title'    => $post_title,
            'is_incomplete' => false,
        ]);

        if (!$bom_id) {
            return new BOMGenerationResult(null, false, true, ['Failed to create order BOM post.']);
        }

        $this->repository->sync_order_context($bom_id, $order, $item);
        $this->repository->copy_template_fields($template_id, $bom_id);

        // Flush ACF's store cache so get_field() reads the freshly copied data
        // instead of returning stale/empty values from the cache.
        if (function_exists('acf_get_store')) {
            acf_get_store('values')->reset();
        }

        $this->sync_previous_component_snapshots($bom_id);

        $components = $this->build_component_payload_from_bom($bom_id);

        // Mark BOM as incomplete if it has no components or LEDs
        $is_incomplete = empty($components);
        $this->repository->update_completion_meta($bom_id, $is_incomplete);

        return new BOMGenerationResult($bom_id, $is_new, false, [], [
            'template_id'  => $template_id,
            'strategy'     => 'template_copy',
            'order_id'     => $order->get_id(),
            'order_item'   => $item->get_id(),
            'components'   => $components,
            'is_module'    => true,
        ]);
    }

    public function get_name(): string {
        return 'template_copy';
    }

    private function is_color_mixer_product(?WC_Product $product): bool {
        if (!$product instanceof WC_Product) {
            return false;
        }

        $raw_type = (string) $product->get_meta('product_type', true);
        $type = $this->normalise_product_type($raw_type);
        if (in_array($type, ['color mixer', 'colour mixer'], true)) {
            return true;
        }

        if (function_exists('wp_get_post_terms')) {
            $tags = wp_get_post_terms($product->get_id(), 'product_tag', ['fields' => 'slugs']);
            if (is_array($tags)) {
                foreach ($tags as $slug) {
                    if (in_array($this->normalise_product_type((string) $slug), ['color mixer', 'colour mixer'], true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function normalise_product_type(string $value): string {
        $value = strtolower(trim($value));
        if ($value === '') {
            return '';
        }

        $value = str_replace(['_', '-'], ' ', $value);
        $value = preg_replace('/\s+/', ' ', $value);

        return $value;
    }

    private function build_order_bom_title(string $order_number, int $item_id, string $sku): string {
        $title = sprintf('Order #%s – Item #%s BOM', $order_number, $item_id);
        if ($sku !== '') {
            $title .= sprintf(' (%s)', $sku);
        }

        return $title;
    }

    private function sync_previous_component_snapshots(int $bom_id): void {
        if (!function_exists('get_field')) {
            return;
        }

        // Sync ALL BOM fields to _previous_* meta keys to prevent spurious diff logs
        // on first manual edit after template copy
        $non_led = \get_field('non_led_components', $bom_id);
        if (!is_array($non_led)) {
            $non_led = [];
        }
        $leds = \get_field('leds_and_positions', $bom_id);
        if (!is_array($leds)) {
            $leds = [];
        }
        $notes = (string) \get_field('build_notes', $bom_id);
        $is_incomplete = (int) \get_post_meta($bom_id, 'is_incomplete', true);

        \update_post_meta($bom_id, '_previous_non_led_components', $non_led);
        \update_post_meta($bom_id, '_previous_leds', $leds);
        \update_post_meta($bom_id, '_previous_build_notes', $notes);
        \update_post_meta($bom_id, '_qpm_bom_incomplete_prev', $is_incomplete);
    }

    /**
     * Build component payload from the BOM fields when the resolver returns nothing.
     *
     * @return array<int, array<string, mixed>>
     */
    private function build_component_payload_from_bom(int $bom_id): array {
        if (!function_exists('get_field')) {
            return [];
        }

        $components = [];

        $non_led = \get_field('non_led_components', $bom_id);
        if (is_array($non_led)) {
            foreach ($non_led as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $sku = isset($row['component_sku']) ? (string) $row['component_sku'] : '';
                if ($sku === '') {
                    continue;
                }

                $quantity = $this->normalise_component_quantity($row['qty'] ?? 1);
                if ($quantity <= 0) {
                    continue;
                }

                $components[] = [
                    'sku'         => $sku,
                    'quantity'    => $quantity,
                    'type'        => 'non_led',
                    'description' => isset($row['description']) ? (string) $row['description'] : '',
                ];
            }
        }

        $led_rows = \get_field('leds_and_positions', $bom_id);
        if (is_array($led_rows)) {
            foreach ($led_rows as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $sku = isset($row['led_sku']) ? (string) $row['led_sku'] : '';
                if ($sku === '') {
                    continue;
                }

                $quantity = $this->normalise_component_quantity($row['quantity'] ?? 1);
                if ($quantity <= 0) {
                    continue;
                }

                $entry = [
                    'sku'         => $sku,
                    'quantity'    => $quantity,
                    'type'        => 'led',
                    'description' => isset($row['description']) ? (string) $row['description'] : '',
                ];

                if (isset($row['position']) && $row['position'] !== '') {
                    $entry['position'] = (string) $row['position'];
                }

                $components[] = $entry;
            }
        }

        return $components;
    }

    /**
     * Ensure component quantities are positive floats.
     */
    private function normalise_component_quantity($value): float {
        if (!is_numeric($value)) {
            return 0.0;
        }

        $quantity = (float) $value;

        return $quantity > 0 ? $quantity : 0.0;
    }
}

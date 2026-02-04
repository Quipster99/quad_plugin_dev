<?php
/**
 * Strategy to create a review-required placeholder BOM when automation cannot resolve components.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\BOM\Strategies;

use QuadicaPurchasingManagement\Modules\BOM\Services\BOMGenerationContext;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMGenerationResult;
use QuadicaPurchasingManagement\Modules\BOM\Services\BOMRepository;
use WC_Order_Item_Product;
use WC_Product;

class PlaceholderStrategy implements BOMGenerationStrategyInterface {
    private BOMRepository $repository;

    public function __construct(BOMRepository $repository) {
        $this->repository = $repository;
    }

    public function supports(BOMGenerationContext $context): bool {
        return true;
    }

    public function generate(BOMGenerationContext $context): BOMGenerationResult {
        $item = $context->get_order_item();
        if (!$item instanceof WC_Order_Item_Product) {
            return new BOMGenerationResult(null, false, true, ['Order item is not a product line item.']);
        }

        $order = $context->get_order();
        $product = $context->get_order_item_product();
        $custom_sku = $this->get_custom_sku($context);
        $sku_override = '';

        // For color mixer modules, prefer the custom SKU so placeholder BOMs are unique per mix.
        $sku = $context->get_order_item_sku();
        if ($this->is_color_mixer_product($product) && $custom_sku !== '') {
            $sku = $custom_sku;
            $sku_override = $custom_sku;
        }

        $title = sprintf('Order #%s – Item #%s BOM Placeholder', $order->get_order_number(), $item->get_id());
        [$bom_id, $is_new] = $this->repository->ensure_order_bom($order, $item, [
            'post_title'    => $title,
            'is_incomplete' => true,
        ]);

        if (!$bom_id) {
            return new BOMGenerationResult(null, false, true, ['Failed to create placeholder BOM.']);
        }

        $this->repository->sync_order_context($bom_id, $order, $item, [
            'sku_override' => $sku_override,
        ]);
        $this->repository->update_completion_meta($bom_id, true, $context->get_order_item_data()['missing_components'] ?? []);

        // Build notes are left empty - no placeholder text needed
        if (function_exists('update_field')) {
            \update_field('non_led_components', [], $bom_id);
            \update_field('leds_and_positions', [], $bom_id);
            \update_field('build_notes', '', $bom_id);
        }

        // Sync ALL fields to _previous_* meta keys to prevent spurious diff logs
        // on first manual edit after placeholder creation
        \update_post_meta($bom_id, '_previous_non_led_components', []);
        \update_post_meta($bom_id, '_previous_leds', []);
        \update_post_meta($bom_id, '_previous_build_notes', '');
        \update_post_meta($bom_id, '_qpm_bom_incomplete_prev', 1);

        $warnings = ['Placeholder BOM requires manual completion.'];

        return new BOMGenerationResult($bom_id, $is_new, true, $warnings, [
            'strategy'    => 'placeholder',
            'order_id'    => $order->get_id(),
            'order_item'  => $item->get_id(),
            'components'  => [],
            'is_module'   => true,
        ]);
    }

    public function get_name(): string {
        return 'placeholder';
    }

    private function get_custom_sku(BOMGenerationContext $context): string {
        $data = $context->get_order_item_data();
        $custom = isset($data['custom_sku']) ? (string) $data['custom_sku'] : '';

        return trim($custom);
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
}

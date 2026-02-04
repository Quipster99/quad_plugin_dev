<?php
/**
 * Evaluates required SKU backlog entries to determine reorder suitability.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

use QuadicaPurchasingManagement\Modules\BOM\Automation\OrderAutomation;
use WC_Product;

class ReorderAssessmentService {
    /**
     * Optional service for translating internal SKUs to vendor-specific part numbers.
     */
    private ?VendorSkuMappingService $mapping_service;

    /**
     * Constructor with optional vendor SKU mapping service.
     *
     * @param VendorSkuMappingService|null $mapping_service Service for translating SKUs to vendor-specific part numbers.
     */
    public function __construct(?VendorSkuMappingService $mapping_service = null) {
        $this->mapping_service = $mapping_service;
    }

    /**
     * Evaluate the provided backlog record and return a reorder assessment.
     *
     * @param array<string, mixed> $record
     */
    public function assess(array $record): ReorderAssessment {
        $sku = $this->normalise_sku($record['sku'] ?? '');
        $required_quantity = max(0, (int) ($record['required_quantity'] ?? 0));

        $metrics = [
            'ls' => 0,
            'pl' => 0,
            'in' => 1,
            'ss' => 0,
            'co' => 0,
            'os' => $required_quantity,
        ];

        $conditions = [
            'condition1' => false,
            'condition2' => false,
        ];

        $context = [
            'sku' => $sku,
            'required_quantity' => $required_quantity,
            'product_id' => null,
            'product_description' => '',
            'vendor' => '',
            'vendor_sku' => '',
            'include_on_po' => false,
            'missing_meta' => [],
        ];

        $notes = [];

        if ($sku === '') {
            $notes[] = 'missing_sku';

            return new ReorderAssessment(false, 0, $metrics, $conditions, $context, $notes);
        }

        $product_id = function_exists('wc_get_product_id_by_sku') ? (int) wc_get_product_id_by_sku($sku) : 0;
        if ($product_id <= 0) {
            $notes[] = 'product_not_found';

            return new ReorderAssessment(false, 0, $metrics, $conditions, $context, $notes);
        }

        $product = function_exists('wc_get_product') ? wc_get_product($product_id) : null;
        if (!$product instanceof WC_Product) {
            $notes[] = 'product_not_found';

            return new ReorderAssessment(false, 0, $metrics, $conditions, $context, $notes);
        }

        $context['product_id'] = $product_id;
        $context['product_description'] = $this->resolve_product_description($product);
        $context['wc_stock_quantity'] = $this->normalise_integer($product->get_stock_quantity());
        if (method_exists($product, 'get_stock_status')) {
            $context['stock_status'] = sanitize_text_field((string) $product->get_stock_status());
        }

        // Skip discontinued products - they should never be reordered
        if ($this->is_discontinued_product($product_id)) {
            $notes[] = 'discontinued_product';

            return new ReorderAssessment(false, 0, $metrics, $conditions, $context, $notes);
        }

        // Skip products that need BOMs (modules) - they are assembled, not purchased
        if (OrderAutomation::product_type_needs_bom($product)) {
            $notes[] = 'assembled_product';

            return new ReorderAssessment(false, 0, $metrics, $conditions, $context, $notes);
        }

        // Skip laser cut products - they are handled separately
        $product_type = strtolower(trim((string) $product->get_meta('product_type', true)));
        if ($product_type === 'laser_cut') {
            $notes[] = 'laser_cut_product';

            return new ReorderAssessment(false, 0, $metrics, $conditions, $context, $notes);
        }

        $metrics['ls'] = $this->read_product_int_meta($product_id, 'stock_alert', $context);
        $metrics['pl'] = $this->read_product_int_meta($product_id, 'preferred_stock', $context);
        $metrics['in'] = max(1, $this->read_product_int_meta($product_id, 'order_increment', $context, 1));
        $metrics['ss'] = $this->get_physical_bin_count($product_id, $product);
        $metrics['os'] = $required_quantity;
        $coAggregation = $this->calculate_currently_on_order($sku);
        $metrics['co'] = $coAggregation['outstanding'];

        $context['vendor'] = sanitize_text_field((string) get_post_meta($product_id, 'vendor', true));
        $context['vendor_sku'] = sanitize_text_field((string) get_post_meta($product_id, 'vendor_part_no', true));

        // Apply vendor SKU mapping if service is available and vendor is set
        if ($this->mapping_service instanceof VendorSkuMappingService && $context['vendor'] !== '') {
            $mapped_sku = $this->mapping_service->translate_sku($sku, $context['vendor']);
            if ($mapped_sku !== $sku) {
                $context['vendor_sku'] = $mapped_sku;
            }
        }

        $context['last_po_qty'] = $coAggregation['last_po_qty'];
        $context['last_po_date'] = $coAggregation['last_po_date'];
        $context['vendor_price'] = $this->read_product_float_meta($product_id, 'cost', $context);

        $condition1 = ($metrics['ss'] + $metrics['co'] - $metrics['os']) <= $metrics['ls'];
        $condition2 = ($metrics['ss'] <= $metrics['ls']) || ($metrics['os'] > 0);

        $conditions['condition1'] = $condition1;
        $conditions['condition2'] = $condition2;

        $recommended_quantity = 0;
        $needs_reorder = false;

        if ($condition1 && $condition2) {
            $reorder_raw = max(0, $metrics['pl'] - ($metrics['ss'] + $metrics['co']) + $metrics['os']);
            $recommended_quantity = $this->round_to_increment($reorder_raw, $metrics['in']);
            if ($recommended_quantity > 0) {
                $needs_reorder = true;
            }
        }

        if (!$needs_reorder && $recommended_quantity <= 0) {
            $notes[] = 'conditions_not_met';
        }

        return new ReorderAssessment($needs_reorder, $recommended_quantity, $metrics, $conditions, $context, $notes);
    }

    private function normalise_sku(string $sku): string {
        $sku = trim($sku);
        if ($sku === '') {
            return '';
        }

        return sanitize_text_field($sku);
    }

    private function normalise_integer($value): int {
        if (!is_numeric($value)) {
            return 0;
        }

        return (int) round((float) $value);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function read_product_int_meta(int $product_id, string $key, array &$context, int $default = 0): int {
        $raw = get_post_meta($product_id, $key, true);
        if ($raw === '' || $raw === null) {
            $context['missing_meta'][] = $key;
            return $default;
        }

        return $this->normalise_integer($raw);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function read_product_float_meta(int $product_id, string $key, array &$context): ?float {
        $raw = get_post_meta($product_id, $key, true);
        if ($raw === '' || $raw === null) {
            $context['missing_meta'][] = $key;
            return null;
        }

        if (!is_numeric($raw)) {
            $context['missing_meta'][] = $key;
            return null;
        }

        return (float) $raw;
    }

    private function round_to_increment(int $quantity, int $increment): int {
        if ($increment <= 1) {
            return $quantity;
        }

        if ($quantity === 0) {
            return 0;
        }

        return (int) ceil($quantity / $increment) * $increment;
    }

    private function resolve_product_description(WC_Product $product): string {
        if (method_exists($product, 'get_name')) {
            $name = $product->get_name();
            if ($name !== '') {
                return $name;
            }
        }

        $post = get_post($product->get_id());
        if ($post && isset($post->post_title)) {
            return (string) $post->post_title;
        }

        return $product->get_sku();
    }

    /**
     * Get currently on order quantity and last PO info for a SKU.
     *
     * Uses the shared ActivePOQuantityCache for efficiency when running
     * multiple assessments in sequence (e.g., during candidate rebuild).
     *
     * @return array{outstanding:int,last_po_qty:int|null,last_po_date:string|null}
     */
    private function calculate_currently_on_order(string $sku): array {
        $outstanding = ActivePOQuantityCache::get_quantity_for_sku($sku);
        $last_po = ActivePOQuantityCache::get_last_po_for_sku($sku);

        return [
            'outstanding' => $outstanding,
            'last_po_qty' => $last_po['qty'],
            'last_po_date' => $last_po['date'],
        ];
    }

    /**
     * Check if a product is in the discontinued products category.
     *
     * @param int $product_id WooCommerce product ID.
     *
     * @return bool True if product is discontinued.
     */
    private function is_discontinued_product(int $product_id): bool {
        if (!function_exists('has_term')) {
            return false;
        }

        return has_term('discontinued-products', 'product_cat', $product_id);
    }

    /**
     * Get the physical bin count for a product.
     *
     * Matches legacy OM system formula from get_invrep_data.php:
     * bin_count = current_stock + allocated_to_order + in_inactive_orders + allocated_to_production
     *
     * WC stock already has allocations subtracted, so we add them back to get true physical count.
     *
     * Uses OrderAllocationCache for efficient lookups - all allocations are computed once
     * per request, then individual SKU lookups are O(1).
     *
     * @param int        $product_id WooCommerce product ID.
     * @param WC_Product $product    WooCommerce product object.
     *
     * @return int Physical bin count.
     */
    private function get_physical_bin_count(int $product_id, WC_Product $product): int {
        $sku = $product->get_sku();
        if (empty($sku)) {
            return $this->normalise_integer($product->get_stock_quantity());
        }

        // Start with WC current stock
        $wc_stock = $this->normalise_integer($product->get_stock_quantity());

        // Add back allocations to get true physical bin count (matches OM formula)
        // Uses cached values - computed once per request for all SKUs
        $total_allocation = OrderAllocationCache::get_total_allocation($sku);

        $bin_count = $wc_stock + $total_allocation;

        // Bin count should never be negative
        return max(0, $bin_count);
    }
}

<?php
/**
 * Caches order and production allocation quantities to avoid repeated queries.
 *
 * @package QuadicaPurchasingManagement
 */

namespace QuadicaPurchasingManagement\Modules\Purchasing\Services;

/**
 * Provides cached access to order and production allocations by SKU.
 *
 * This service calculates allocations across all orders and production batches once,
 * then returns cached results for subsequent calls within the same request.
 * Significantly reduces database queries during candidate rebuilds and assessments.
 *
 * Matches the OM system formula from get_invrep_data.php:
 * bin_count = current_stock + allocated_to_order + in_inactive_orders + allocated_to_production
 */
class OrderAllocationCache {
    /**
     * Order statuses considered "active" for allocation calculation.
     * Matches OM system: wc-process, wc-processing, wc-hold, wc-declined, wc-failed, wc-in-production
     */
    private const ACTIVE_ORDER_STATUSES = [
        'wc-process',
        'wc-processing',
        'wc-hold',
        'wc-declined',
        'wc-failed',
        'wc-in-production',
    ];

    /**
     * Order statuses considered "inactive" for allocation calculation.
     * Matches OM system: wc-on-hold, wc-delayed, wc-ywraq-* (quotes)
     */
    private const INACTIVE_ORDER_STATUSES = [
        'wc-on-hold',
        'wc-delayed',
        'wc-ywraq-new',
        'wc-ywraq-pending',
        'wc-ywraq-expired',
        'wc-ywraq-accepted',
        'wc-ywraq-rejected',
    ];

    /**
     * Cached map of SKU => active order allocation quantity.
     *
     * @var array<string, int>|null
     */
    private static ?array $active_order_cache = null;

    /**
     * Cached map of SKU => inactive order allocation quantity.
     *
     * @var array<string, int>|null
     */
    private static ?array $inactive_order_cache = null;

    /**
     * Cached map of SKU => production allocation quantity.
     *
     * @var array<string, int>|null
     */
    private static ?array $production_cache = null;

    /**
     * Get active order allocation for a specific SKU.
     *
     * @param string $sku SKU to look up.
     *
     * @return int Quantity allocated to active orders.
     */
    public static function get_active_order_allocation(string $sku): int {
        if (self::$active_order_cache === null) {
            self::build_order_cache();
        }

        $sku_lower = strtolower(trim($sku));
        return self::$active_order_cache[$sku_lower] ?? 0;
    }

    /**
     * Get inactive order allocation for a specific SKU.
     *
     * @param string $sku SKU to look up.
     *
     * @return int Quantity allocated to inactive orders.
     */
    public static function get_inactive_order_allocation(string $sku): int {
        if (self::$inactive_order_cache === null) {
            self::build_order_cache();
        }

        $sku_lower = strtolower(trim($sku));
        return self::$inactive_order_cache[$sku_lower] ?? 0;
    }

    /**
     * Get production allocation for a specific SKU.
     *
     * @param string $sku SKU to look up.
     *
     * @return int Quantity allocated to production batches.
     */
    public static function get_production_allocation(string $sku): int {
        if (self::$production_cache === null) {
            self::build_production_cache();
        }

        $sku_lower = strtolower(trim($sku));
        return self::$production_cache[$sku_lower] ?? 0;
    }

    /**
     * Get total allocation for bin count calculation.
     *
     * Returns: active_orders + inactive_orders + production
     *
     * @param string $sku SKU to look up.
     *
     * @return int Total quantity allocated.
     */
    public static function get_total_allocation(string $sku): int {
        return self::get_active_order_allocation($sku)
             + self::get_inactive_order_allocation($sku)
             + self::get_production_allocation($sku);
    }

    /**
     * Clear all caches. Call this if orders or production batches change mid-request.
     */
    public static function clear(): void {
        self::$active_order_cache = null;
        self::$inactive_order_cache = null;
        self::$production_cache = null;
    }

    /**
     * Build the order allocation caches for all SKUs at once.
     *
     * Queries all orders with relevant statuses and aggregates quantities by SKU.
     */
    private static function build_order_cache(): void {
        self::$active_order_cache = [];
        self::$inactive_order_cache = [];

        global $wpdb;

        // Get all order items from orders with active OR inactive statuses in one query
        // Using direct SQL for performance - avoids loading full order objects
        $all_statuses = array_merge(self::ACTIVE_ORDER_STATUSES, self::INACTIVE_ORDER_STATUSES);
        $placeholders = implode(',', array_fill(0, count($all_statuses), '%s'));

        $query = $wpdb->prepare(
            "SELECT
                p.post_status,
                oi.order_item_id,
                oim_sku.meta_value as sku,
                oim_qty.meta_value as quantity
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->prefix}woocommerce_order_items oi
                ON p.ID = oi.order_id AND oi.order_item_type = 'line_item'
            LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim_sku
                ON oi.order_item_id = oim_sku.order_item_id AND oim_sku.meta_key = '_sku'
            LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta oim_qty
                ON oi.order_item_id = oim_qty.order_item_id AND oim_qty.meta_key = '_qty'
            WHERE p.post_type = 'shop_order'
            AND p.post_status IN ($placeholders)
            AND oim_sku.meta_value IS NOT NULL
            AND oim_sku.meta_value != ''",
            ...$all_statuses
        );

        $results = $wpdb->get_results($query);

        if (!$results) {
            return;
        }

        $active_statuses_map = array_flip(self::ACTIVE_ORDER_STATUSES);
        $inactive_statuses_map = array_flip(self::INACTIVE_ORDER_STATUSES);

        foreach ($results as $row) {
            $sku = strtolower(trim($row->sku));
            if ($sku === '') {
                continue;
            }

            $quantity = (int) $row->quantity;
            if ($quantity <= 0) {
                continue;
            }

            $status = $row->post_status;

            if (isset($active_statuses_map[$status])) {
                self::$active_order_cache[$sku] = (self::$active_order_cache[$sku] ?? 0) + $quantity;
            } elseif (isset($inactive_statuses_map[$status])) {
                self::$inactive_order_cache[$sku] = (self::$inactive_order_cache[$sku] ?? 0) + $quantity;
            }
        }
    }

    /**
     * Build the production allocation cache for all SKUs at once.
     *
     * Queries oms_batch_items and oms_assemblies to calculate production allocations.
     */
    private static function build_production_cache(): void {
        self::$production_cache = [];

        global $wpdb;

        // Check if oms tables exist
        $batch_items_exists = $wpdb->get_var(
            "SHOW TABLES LIKE 'oms_batch_items'"
        );

        if (!$batch_items_exists) {
            return;
        }

        // Part 1: SKUs that are assemblies in production batches
        // Sum of (build_qty - qty_received) for each assembly_sku
        $assembly_query = "
            SELECT assembly_sku as sku, SUM(build_qty - qty_received) as allocated
            FROM oms_batch_items
            WHERE build_qty > qty_received
            GROUP BY assembly_sku
        ";

        $assembly_results = $wpdb->get_results($assembly_query);

        if ($assembly_results) {
            foreach ($assembly_results as $row) {
                $sku = strtolower(trim($row->sku));
                if ($sku === '' || (int) $row->allocated <= 0) {
                    continue;
                }
                self::$production_cache[$sku] = (self::$production_cache[$sku] ?? 0) + (int) $row->allocated;
            }
        }

        // Part 2: SKUs that are components used in assemblies that are in production
        // For each component, sum of (in_production * component_quantity)
        $assemblies_exists = $wpdb->get_var(
            "SHOW TABLES LIKE 'oms_assemblies'"
        );

        if (!$assemblies_exists) {
            return;
        }

        $component_query = "
            SELECT
                a.component_sku as sku,
                SUM((bi.build_qty - bi.qty_received) * a.component_quantity) as allocated
            FROM oms_assemblies a
            INNER JOIN oms_batch_items bi
                ON a.assembly_sku = bi.assembly_sku
                AND bi.build_qty > bi.qty_received
            GROUP BY a.component_sku
        ";

        $component_results = $wpdb->get_results($component_query);

        if ($component_results) {
            foreach ($component_results as $row) {
                $sku = strtolower(trim($row->sku));
                if ($sku === '' || (int) $row->allocated <= 0) {
                    continue;
                }
                self::$production_cache[$sku] = (self::$production_cache[$sku] ?? 0) + (int) $row->allocated;
            }
        }
    }
}
